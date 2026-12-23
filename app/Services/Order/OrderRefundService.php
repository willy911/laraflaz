<?php

namespace App\Services\Order;

use App\Models\LogBalanceUsage;
use App\Models\OrderList;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Refund satu order Error/Partial ke saldo user — port cronjob/Order.php::refund().
 *
 * Logika per order dalam satu transaksi:
 *  1. Baca ulang order dengan lockForUpdate; tolak bila tidak ada,
 *     is_refund != 0, atau status terkunci bukan Error/Partial.
 *  2. Klaim atomik: UPDATE is_refund=1 WHERE id=? AND is_refund=0
 *     AND status IN ('Error','Partial'); affected != 1 => return false.
 *     Seluruh angka (price/profit/quantity/remains/total_refund) dihitung
 *     dari baris terkunci, bukan model pemanggil yang bisa basi.
 *  3. Hitung nominal refund. Partial + quantity > 0:
 *     remains di-clamp ke [0, quantity], price/profit proporsional terhadap
 *     remains/quantity (price tidak boleh negatif); selain itu full refund
 *     dengan price minimal 0.
 *  4. Kurangi order.price & order.profit sebesar nominal tsb, dan tambahkan
 *     nominal price ke order.total_refund.
 *  5. Kredit saldo user + log_balance_usage kategori 'refund order'
 *     (type plus, deskripsi 'Pengembalian dana pesanan #<id>.'; bila
 *     dipicu admin manual, deskripsi memuat ID admin pelaku).
 *
 * Bila user pemilik tidak ditemukan, order tetap ditandai/terupdate dan
 * method return true tanpa kredit (perilaku legacy R-04/R-05 dipertahankan).
 * Hanya order berstatus Error/Partial yang boleh direfund; status lain
 * ditolak tanpa menyentuh data. Aman diulang: flag is_refund mencegah
 * refund ganda.
 */
class OrderRefundService
{
    /**
     * Refund order bila berstatus Error/Partial dan belum pernah direfund.
     *
     * @param  int|null  $adminId  ID admin pemicu refund manual; null untuk cron otomatis.
     * @return bool true bila refund berhasil, false bila order sudah direfund
     *              atau statusnya bukan Error/Partial.
     */
    public function refundOrder(OrderList $value, ?int $adminId = null): bool
    {
        $now = now()->format('Y-m-d H:i:s');

        return DB::transaction(function () use ($value, $now, $adminId): bool {
            $locked = OrderList::query()
                ->whereKey($value->id)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                return false;
            }

            if ((int) $locked->is_refund !== 0) {
                return false;
            }

            $status = (string) $locked->status;

            if (! in_array($status, ['Error', 'Partial'], true)) {
                return false;
            }

            $description = $adminId !== null
                ? 'Pengembalian dana pesanan #'.$locked->id.' (refund manual admin #'.$adminId.').'
                : 'Pengembalian dana pesanan #'.$locked->id.'.';

            // Klaim atomik ala CI: hanya proses yang berhasil "mengambil"
            // flag is_refund 0->1 pada order Error/Partial yang boleh lanjut.
            $affected = OrderList::query()
                ->whereKey($locked->id)
                ->where('is_refund', 0)
                ->whereIn('status', ['Error', 'Partial'])
                ->update([
                    'is_refund' => 1,
                    'updated_at' => $now,
                ]);

            if ($affected !== 1) {
                return false;
            }

            $price = (float) $locked->price;
            $profit = (float) $locked->profit;

            $quantity = max(0, (int) $locked->quantity);
            $rawRemains = $locked->remains === null ? 0 : (int) $locked->remains;
            $remains = max(0, min($rawRemains, $quantity));

            if ($status === 'Partial' && $quantity > 0) {
                $price = max(0, $remains * ((float) $locked->price / $quantity));
                $profit = $remains * ((float) $locked->profit / $quantity);
            } else {
                $price = max(0, $price);
            }

            $totalRefund = max(0, (float) ($locked->total_refund ?? 0)) + $price;

            OrderList::query()->whereKey($locked->id)->update([
                'price' => (float) $locked->price - $price,
                'profit' => (float) $locked->profit - $profit,
                'total_refund' => $totalRefund,
                'updated_at' => $now,
            ]);

            $user = User::query()->whereKey($locked->user_id)->lockForUpdate()->first();

            if ($user) {
                $beginningBalance = (float) $user->balance;
                $lastBalance = $beginningBalance + $price;

                $user->forceFill(['balance' => $lastBalance])->save();

                LogBalanceUsage::query()->create([
                    'user_id' => $locked->user_id,
                    'type' => 'plus',
                    'category' => 'refund order',
                    'amount' => $price,
                    'beginning_balance' => $beginningBalance,
                    'last_balance' => $lastBalance,
                    'description' => $description,
                    'created_at' => $now,
                ]);
            }

            return true;
        });
    }
}
