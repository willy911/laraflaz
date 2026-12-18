<?php

namespace App\Console\Commands\Cron;

use App\Models\LogBalanceUsage;
use App\Models\OrderList;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Port cronjob/Order.php::refund() — transformasi DB lokal murni,
 * tanpa HTTP dan tanpa gerbang config (sama seperti CI).
 *
 * Ambil maks. 20 order is_refund=0 berstatus Error/Partial
 * (ORDER BY RAND()), lalu per order dalam satu transaksi:
 *  1. Kunci idempoten: UPDATE is_refund=1 WHERE id=? AND is_refund=0;
 *     affected 0 => order sudah direfund proses lain, skip.
 *  2. Hitung nominal refund. Partial + remains <= quantity:
 *     price/profit proporsional terhadap remains/quantity.
 *  3. Kurangi order.price & order.profit sebesar nominal tsb.
 *  4. Kredit saldo user + log_balance_usage kategori 'refund order'
 *     (type plus, deskripsi 'Pengembalian dana pesanan #<id>.').
 *
 * Aman diulang: flag is_refund mencegah refund ganda; kegagalan satu
 * order dilog lalu lanjut tanpa menghentikan batch.
 */
class CronRefundOrdersCommand extends Command
{
    protected $signature = 'flaz:cron-refund-orders';

    protected $description = 'Refund otomatis order Error/Partial ke saldo user (port cronjob/Order::refund)';

    public function handle(): int
    {
        $orderList = OrderList::query()
            ->where('is_refund', 0)
            ->whereIn('status', ['Error', 'Partial'])
            ->inRandomOrder()
            ->limit(20)
            ->get();

        foreach ($orderList as $value) {
            try {
                $this->refundOne($value);
            } catch (Throwable $e) {
                // Transaksi per order sudah rollback oleh DB::transaction.
                $this->error('Order #'.$value->id.' gagal direfund: '.$e->getMessage());

                continue;
            }
        }

        return self::SUCCESS;
    }

    private function refundOne(OrderList $value): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $refunded = DB::transaction(function () use ($value, $now): bool {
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

            $quantity = (int) $value->quantity;
            $remains = $value->remains === null ? 0 : (int) $value->remains;

            if ($value->status === 'Partial' && $remains <= $quantity && $quantity > 0) {
                $price = $remains * ((float) $value->price / $quantity);
                $profit = $remains * ((float) $value->profit / $quantity);
            }

            OrderList::query()->whereKey($value->id)->update([
                'price' => (float) $value->price - $price,
                'profit' => (float) $value->profit - $profit,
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
                    'description' => 'Pengembalian dana pesanan #'.$value->id.'.',
                    'created_at' => $now,
                ]);
            }

            return true;
        });

        if ($refunded) {
            $this->info('SUKSES REFUND ORDER ID: '.$value->id);
        }
    }
}
