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
 *  1. Kunci idempoten: UPDATE is_refund=1 WHERE id=? AND is_refund=0;
 *     affected 0 => order sudah direfund proses lain, return false.
 *  2. Hitung nominal refund. Partial + quantity > 0:
 *     remains di-clamp ke [0, quantity], price/profit proporsional terhadap
 *     remains/quantity (price tidak boleh negatif); selain itu full refund
 *     dengan price minimal 0.
 *  3. Kurangi order.price & order.profit sebesar nominal tsb, dan tambahkan
 *     nominal price ke order.total_refund.
 *  4. Kredit saldo user + log_balance_usage kategori 'refund order'
 *     (type plus, deskripsi 'Pengembalian dana pesanan #<id>.'; bila
 *     dipicu admin manual, deskripsi memuat ID admin pelaku).
 *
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
        if (! in_array((string) $value->status, ['Error', 'Partial'], true)) {
            return false;
        }

        $now = now()->format('Y-m-d H:i:s');
        $description = $adminId !== null
            ? 'Pengembalian dana pesanan #'.$value->id.' (refund manual admin #'.$adminId.').'
            : 'Pengembalian dana pesanan #'.$value->id.'.';

        return DB::transaction(function () use ($value, $now, $description): bool {
            // Lock ala CI: hanya proses yang berhasil "mengambil" flag
            // is_refund 0->1 yang boleh melanjutkan.
            $affected = OrderList::query()
                ->whereKey($value->id)
                ->where('is_refund', 0)
                ->update([
                    'is_refund' => 1,
                    'updated_at' => $now,
                ]);

            if ($affected === 0) {
                return false;
            }

            $price = (float) $value->price;
            $profit = (float) $value->profit;

            $quantity = max(0, (int) $value->quantity);
            $rawRemains = $value->remains === null ? 0 : (int) $value->remains;
            $remains = max(0, min($rawRemains, $quantity));

            if ($value->status === 'Partial' && $quantity > 0) {
                $price = max(0, $remains * ((float) $value->price / $quantity));
                $profit = $remains * ((float) $value->profit / $quantity);
            } else {
                $price = max(0, $price);
            }

            $totalRefund = max(0, (float) ($value->total_refund ?? 0)) + $price;

            OrderList::query()->whereKey($value->id)->update([
                'price' => (float) $value->price - $price,
                'profit' => (float) $value->profit - $profit,
                'total_refund' => $totalRefund,
                'updated_at' => $now,
            ]);

            $user = User::query()->whereKey($value->user_id)->lockForUpdate()->first();

            if ($user) {
                $beginningBalance = (float) $user->balance;
                $lastBalance = $beginningBalance + $price;

                $user->forceFill(['balance' => $lastBalance])->save();

                LogBalanceUsage::query()->create([
                    'user_id' => $value->user_id,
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
