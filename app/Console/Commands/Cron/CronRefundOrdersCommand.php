<?php

namespace App\Console\Commands\Cron;

use App\Models\OrderList;
use App\Services\Order\OrderRefundService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Port cronjob/Order.php::refund() — transformasi DB lokal murni,
 * tanpa HTTP dan tanpa gerbang config (sama seperti CI).
 *
 * Ambil maks. 20 order is_refund=0 berstatus Error/Partial
 * (ORDER BY RAND()), lalu per order serahkan refund ke
 * OrderRefundService::refundOrder() yang menjalankan transaksi kunci
 * idempoten, perhitungan nominal (Partial proporsional), update
 * price/profit, kredit saldo user, dan log_balance_usage kategori
 * 'refund order'.
 *
 * Aman diulang: flag is_refund mencegah refund ganda; kegagalan satu
 * order dilog lalu lanjut tanpa menghentikan batch.
 */
class CronRefundOrdersCommand extends Command
{
    protected $signature = 'flaz:cron-refund-orders';

    protected $description = 'Refund otomatis order Error/Partial ke saldo user (port cronjob/Order::refund)';

    public function handle(OrderRefundService $refundService): int
    {
        $orderList = OrderList::query()
            ->where('is_refund', 0)
            ->whereIn('status', ['Error', 'Partial'])
            ->inRandomOrder()
            ->limit(20)
            ->get();

        foreach ($orderList as $value) {
            try {
                $refunded = $refundService->refundOrder($value);
            } catch (Throwable $e) {
                // Transaksi per order sudah rollback oleh DB::transaction.
                $this->error('Order #'.$value->id.' gagal direfund: '.$e->getMessage());

                continue;
            }

            if ($refunded) {
                $this->info('SUKSES REFUND ORDER ID: '.$value->id);
            }
        }

        return self::SUCCESS;
    }
}
