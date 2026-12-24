<?php

namespace App\Console\Commands\Cron;

use App\Models\ApiRefillStatus;
use App\Models\OrderList;
use App\Models\RefillList;
use App\Services\Cron\ProviderParamBuilder;
use App\Services\Order\OrderPlacementService;
use App\Services\Provider\ProviderResponseLogger;
use App\Support\SafeOutboundUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Port cronjob/Order.php::status_refill().
 *
 * Ambil maks. 20 refill berstatus di luar
 * (Rejected,Error,Completed,Canceled,Partial,Success) urut id DESC.
 * Baris ber-api_refill_id 0 dilewati (belum valid). Sisanya memanggil
 * api_refill_status endpoint (param api_type='status_refill':
 * custom literal, 'order_id' => api_refill_id), membaca status lewat
 * search_key pada refill_id_key (memakai ulang
 * OrderPlacementService::searchKey), lalu memetakan:
 * COMPLETED/COMPLETE/SUCCESS -> Success; grup INPROGRESS/PROCESSING/
 * PROGRESS -> Processing; PENDING -> Pending; grup PARTIAL- ->
 * Partial; grup CANCEL/ERROR/REJECTED -> Error. Setiap cabang juga
 * memajukan order.next_refill = now + 1 hari, persis CI.
 *
 * Memanggil API provider secara normal (perilaku CI); item gagal
 * dilog & dilewati, exit SUCCESS.
 */
class CronSyncRefillStatusCommand extends Command
{
    protected $signature = 'flaz:cron-sync-refill-status';

    protected $description = 'Sinkron status refill dari provider (port cronjob/Order::status_refill)';

    public function handle(OrderPlacementService $orderPlacement, ProviderParamBuilder $paramBuilder): int
    {
        $refillList = RefillList::query()
            ->whereNotIn('status', ['Rejected', 'Error', 'Completed', 'Canceled', 'Partial', 'Success'])
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        foreach ($refillList as $value) {
            try {
                $this->processOne($value, $orderPlacement, $paramBuilder);
            } catch (Throwable $e) {
                $this->error('Refill #'.$value->id.' gagal cek status refill: '.$e->getMessage());

                continue;
            }
        }

        return self::SUCCESS;
    }

    private function processOne(RefillList $value, OrderPlacementService $orderPlacement, ProviderParamBuilder $paramBuilder): void
    {
        if ($value->api_refill_id == 0 || $value->api_refill_id === null || $value->api_refill_id === '') {
            $this->info('ID ORDER '.$value->id.' TRANSAKSI BELUM VALID');

            return;
        }

        $apiStatus = ApiRefillStatus::query()->where('api_id', $value->api_id)->first();

        if (! $apiStatus) {
            $this->error('Refill #'.$value->id.' konfigurasi api_refill_status untuk API #'.$value->api_id.' tidak ditemukan');

            return;
        }

        if (! $paramBuilder->hasParams((int) $value->api_id, 'status_refill')) {
            return;
        }

        $params = $paramBuilder->forRefillStatus((int) $value->api_id, $value->api_refill_id);

        $logContext = [
            'user_id' => $value->user_id,
            'order_id' => $value->order_id,
            'order_refill_id' => $value->id,
            'service_id' => $value->order_id
                ? OrderList::query()->whereKey($value->order_id)->value('service_id')
                : null,
            'service_provider_id' => $value->api_id,
        ];

        try {
            $safe = SafeOutboundUrl::assertSafeResolved((string) $apiStatus->end_point);
            $endPoint = $safe['url'];
            $response = Http::withOptions($safe['options'])
                ->timeout(30)
                ->withoutRedirecting()
                ->withHeaders(['Accept' => 'application/json'])
                ->asForm()
                ->post($endPoint, $params);
        } catch (Throwable $e) {
            app(ProviderResponseLogger::class)->record(
                ProviderResponseLogger::TYPE_ORDER_REFILL_STATUS,
                false,
                ['exception' => get_class($e), 'message' => $e->getMessage()],
                $logContext
            );

            $this->error('Refill #'.$value->id.' gagal memanggil provider status refill: '.$e->getMessage());

            return;
        }

        $body = $response->body();
        $json = json_decode($body, true);
        $responseLogs = is_array($json) ? $json : [
            'http_status' => $response->status(),
            'body' => mb_substr($body, 0, 60000),
        ];

        if ($response->status() !== 200) {
            app(ProviderResponseLogger::class)->record(
                ProviderResponseLogger::TYPE_ORDER_REFILL_STATUS,
                false,
                $responseLogs,
                $logContext
            );

            $this->warn('Refill #'.$value->id.' HTTP '.$response->status().' saat cek status refill');

            return;
        }

        $jsonResult = $response->json();

        if (! is_array($jsonResult)) {
            app(ProviderResponseLogger::class)->record(
                ProviderResponseLogger::TYPE_ORDER_REFILL_STATUS,
                false,
                $responseLogs,
                $logContext
            );

            $this->warn('Refill #'.$value->id.' respons status refill provider bukan JSON valid');

            return;
        }

        $status = $orderPlacement->searchKey($jsonResult, (string) $apiStatus->refill_id_key);

        if ($status === true || $status === false) {
            unset($jsonResult[$apiStatus->refill_id_key]);
        }

        $status = $orderPlacement->searchKey($jsonResult, (string) $apiStatus->refill_id_key);

        $statusExtracted = is_scalar($status)
            && ! is_bool($status)
            && trim((string) $status) !== '';

        app(ProviderResponseLogger::class)->record(
            ProviderResponseLogger::TYPE_ORDER_REFILL_STATUS,
            $response->status() === 200 && is_array($json) && $statusExtracted,
            $responseLogs,
            $logContext
        );

        if (! $status || ! is_string($status)) {
            $this->info('ID: '.$value->id.' - status refill provider tidak terbaca');

            return;
        }

        $normalized = strtoupper(trim($status));
        $now = now()->format('Y-m-d H:i:s');
        $nextRefill = now()->addDay()->format('Y-m-d H:i:s');

        $refillStatus = null;

        if (in_array($normalized, ['COMPLETED', 'COMPLETE', 'SUCCESS'], true)) {
            $refillStatus = 'Success';
        } elseif (in_array($normalized, ['INPROGRESS', 'IN_PROGRESS', 'IN-PROGRESS', 'IN PROGRESS', 'PROCESSING', 'PROGRESS'], true)) {
            $refillStatus = 'Processing';
        } elseif ($normalized === 'PENDING') {
            $refillStatus = 'Pending';
        } elseif (in_array($normalized, ['PARTIAL', 'PARTIALLY', 'PARTIALLY COMPLETED', 'PARTIAL COMPLETE'], true)) {
            $refillStatus = 'Partial';
        } elseif (in_array($normalized, ['CANCEL', 'CANCELLED', 'CANCELED', 'ERROR', 'REJECTED'], true)) {
            $refillStatus = 'Error';
        }

        if ($refillStatus !== null) {
            RefillList::query()->whereKey($value->id)->update([
                'status' => $refillStatus,
                'updated_at' => $now,
            ]);

            OrderList::query()->whereKey($value->order_id)->update([
                'next_refill' => $nextRefill,
            ]);
        }

        $this->info('ID REFILL: '.$value->id.' - STATUS REFILL: '.$status);
    }
}
