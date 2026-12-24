<?php

namespace App\Console\Commands\Cron;

use App\Models\ApiStatus;
use App\Models\OrderList;
use App\Services\Cron\ProviderParamBuilder;
use App\Services\Order\OrderPlacementService;
use App\Services\Order\OrderRefundService;
use App\Services\Provider\ProviderResponseLogger;
use App\Support\SafeOutboundUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Port cronjob/Order.php::status().
 *
 * Menganalisis maks. 100 order berstatus Pending/Processing/
 * In progress (ORDER BY RAND() ala CI), memanggil api_status
 * endpoint tiap order (param api_type='status': custom literal +
 * 'id' => api_order_id), membaca status/start_count/remains lewat
 * search_key (memakai ulang OrderPlacementService::searchKey, tidak
 * diduplikasi), lalu memetakan status provider ke kolom order_list
 * sama persis dengan cabang CI (Success/In progress/Processing/
 * Pending/Partial/Error beserta next_refill/next_cancel).
 *
 * Catatan port dari CI:
 *  - Pemanggilan $this->api_model->get_by_id di CI tidak dipakai
 *    (hasilnya tak pernah dibaca), jadi dilewati.
 *  - Dua pemanggilan search_key pertama CI (unset bila boolean)
 *    dipertahankan secara semantik: bila nilai status berupa bool,
 *    pencarian diulang — hasil akhirnya sama.
 *  - Nilai start_count/remains dinormalisasi ke int atau null lewat
 *    nullableInt() sebelum update agar string kosong dari provider
 *    tidak ditolak kolom int MySQL strict.
 *  - Berbeda dari CI yang mengupdate per api_order_id, update di sini
 *    SELALU memakai kunci order lokal (whereKey($value->id)) untuk semua
 *    status. api_order_id dari provider bisa bentrok/predictable sehingga
 *    tidak aman dijadikan kunci update.
 *  - Setelah status berhasil diubah menjadi Error/Partial, order langsung
 *    direfund lewat OrderRefundService (pola CI: status + refund dalam satu
 *    cron). Refund tetap idempoten lewat flag is_refund; kegagalan refund
 *    dilog tanpa melempar ulang agar status yang sudah terupdate tidak
 *    hilang. CronRefundOrdersCommand tetap dipertahankan sebagai sweeper
 *    untuk order Error/Partial yang belum ter-refund.
 *
 * Memanggil API provider secara normal (perilaku CI). Bila
 * api_status/endpoint/param hilang atau HTTP gagal: item dilog &
 * dilewati, exit SUCCESS.
 */
class CronSyncOrderStatusCommand extends Command
{
    protected $signature = 'flaz:cron-sync-order-status';

    protected $description = 'Sinkron status order dari provider (port cronjob/Order::status)';

    public function handle(OrderPlacementService $orderPlacement, ProviderParamBuilder $paramBuilder, OrderRefundService $refundService): int
    {
        $this->info('CHECKING ORDER');

        $orderList = OrderList::query()
            ->whereIn('status', ['Pending', 'Processing', 'In progress'])
            ->inRandomOrder()
            ->limit(100)
            ->get();

        if ($orderList->isEmpty()) {
            $this->info('Tidak ada pesanan pending');

            return self::SUCCESS;
        }

        $statusCache = [];

        foreach ($orderList as $value) {
            try {
                $this->processOne($value, $orderPlacement, $paramBuilder, $statusCache, $refundService);
            } catch (Throwable $e) {
                $this->error('Order #'.$value->id.' gagal cek status: '.$e->getMessage());

                continue;
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, ApiStatus|null>  $statusCache  cache api_status per api_id
     */
    private function processOne(OrderList $value, OrderPlacementService $orderPlacement, ProviderParamBuilder $paramBuilder, array &$statusCache, ?OrderRefundService $refundService = null): void
    {
        $apiId = (int) $value->api_id;

        if (! array_key_exists($apiId, $statusCache)) {
            $statusCache[$apiId] = ApiStatus::query()->where('api_id', $apiId)->first();
        }

        $apiStatus = $statusCache[$apiId];

        if (! $apiStatus) {
            return;
        }

        if (! $paramBuilder->hasParams($apiId, 'status')) {
            return;
        }

        $params = $paramBuilder->forOrderStatus($apiId, $value->api_order_id);

        $logContext = [
            'user_id' => $value->user_id,
            'order_id' => $value->id,
            'service_id' => $value->service_id,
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
                ProviderResponseLogger::TYPE_ORDER_STATUS,
                false,
                ['exception' => get_class($e), 'message' => $e->getMessage()],
                $logContext
            );

            $this->error('Order #'.$value->id.' gagal memanggil provider status: '.$e->getMessage());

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
                ProviderResponseLogger::TYPE_ORDER_STATUS,
                false,
                $responseLogs,
                $logContext
            );

            $this->warn('Order #'.$value->id.' HTTP '.$response->status().' saat cek status');

            return;
        }

        $jsonResult = $response->json();

        if (! is_array($jsonResult)) {
            app(ProviderResponseLogger::class)->record(
                ProviderResponseLogger::TYPE_ORDER_STATUS,
                false,
                $responseLogs,
                $logContext
            );

            $this->warn('Order #'.$value->id.' respons status provider bukan JSON valid');

            return;
        }

        $status = $orderPlacement->searchKey($jsonResult, (string) $apiStatus->status_key);

        if ($status === true || $status === false) {
            unset($jsonResult[$apiStatus->status_key]);
        }

        $status = $orderPlacement->searchKey($jsonResult, (string) $apiStatus->status_key);
        $startCount = $orderPlacement->searchKey($jsonResult, (string) $apiStatus->start_count_key);
        $remains = $orderPlacement->searchKey($jsonResult, (string) $apiStatus->remains_key);

        $statusExtracted = is_scalar($status)
            && ! is_bool($status)
            && trim((string) $status) !== '';

        app(ProviderResponseLogger::class)->record(
            ProviderResponseLogger::TYPE_ORDER_STATUS,
            $response->status() === 200 && is_array($json) && $statusExtracted,
            $responseLogs,
            $logContext
        );

        if (! $status || ! is_string($status)) {
            $this->info('ID : '.$value->id.' | Status: '.(is_scalar($status) ? (string) $status : ''));

            return;
        }

        $normalized = strtoupper(trim($status));
        $now = now()->format('Y-m-d H:i:s');
        $nextDay = now()->addDay()->format('Y-m-d H:i:s');
        $nextYear = now()->addDays(365)->format('Y-m-d H:i:s');

        // CI: next_cancel = time() + 60*60*8760 (8760 jam = 365 hari).
        $update = null;

        if (in_array($normalized, ['COMPLETED', 'COMPLETE', 'SUCCESS', 'DONE'], true)) {
            $update = [
                'status' => 'Success',
                'api_log_status' => $body,
                'next_refill' => $nextDay,
                'next_cancel' => $nextYear,
            ];
        } elseif (in_array($normalized, ['INPROGRESS', 'IN_PROGRESS', 'IN-PROGRESS', 'IN PROGRESS'], true)) {
            $update = [
                'status' => 'In progress',
                'api_log_status' => $body,
                'next_refill' => $nextDay,
            ];
        } elseif (in_array($normalized, ['PROCESSING', 'PROCESS'], true)) {
            $update = [
                'status' => 'Processing',
                'api_log_status' => $body,
                'next_refill' => $nextDay,
            ];
        } elseif ($normalized === 'PENDING') {
            $update = [
                'status' => 'Pending',
                'api_log_status' => $body,
                'next_refill' => $nextDay,
            ];
        } elseif (in_array($normalized, ['PARTIAL', 'PARTIALLY', 'PARTIALLY COMPLETED', 'PARTIAL COMPLETE'], true)) {
            $update = [
                'status' => 'Partial',
                'next_refill' => $nextYear,
                'next_cancel' => $nextYear,
            ];
        } elseif (in_array($normalized, ['CANCEL', 'CANCELLED', 'CANCELED', 'ERROR'], true)) {
            $update = [
                'status' => 'Error',
                'next_refill' => $nextYear,
                'next_cancel' => $nextYear,
            ];
        }

        if ($update !== null) {
            $update['start_count'] = $this->nullableInt($startCount);
            $update['remains'] = $this->nullableInt($remains);
            $update['updated_at'] = $now;

            // Selalu update per id lokal order (bukan api_order_id provider
            // yang bisa bentrok/predictable) untuk semua status.
            OrderList::query()->whereKey($value->id)->update($update);

            $fresh = OrderList::query()->find($value->id);

            if (
                $fresh
                && in_array($fresh->status, ['Error', 'Partial'], true)
                && (int) $fresh->is_refund === 0
            ) {
                $refundService ??= app(OrderRefundService::class);

                try {
                    if ($refundService->refundOrder($fresh)) {
                        $this->info('SUKSES REFUND ORDER ID: '.$fresh->id);
                    }
                } catch (Throwable $e) {
                    // Status sudah terupdate; sweeper flaz:cron-refund-orders
                    // bisa mencoba refund lagi pada run berikutnya.
                    $this->error('Order #'.$value->id.' gagal refund otomatis: '.$e->getMessage());
                }
            }
        }

        $this->info('ID : '.$value->id.' | Status: '.$status);
    }

    /**
     * Normalisasi nilai numerik opsional dari provider (start_count/remains):
     * int, float finite, atau string angka (termasuk pemisah ribuan koma yang
     * wajar) -> int; string kosong, bool, null, array, objek, non-numerik,
     * atau nilai negatif -> null. Nilai negatif dari provider ditolak agar
     * tidak tersimpan negatif di kolom start_count/remains. Mencegah string ''
     * dikirim mentah ke kolom int MySQL strict.
     */
    private function nullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value < 0 ? null : $value;
        }

        if (is_float($value)) {
            return is_finite($value) && $value >= 0 ? (int) $value : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                return null;
            }

            // Format ribuan wajar, mis. "1,234" atau "-12,345.67".
            if (preg_match('/^[+-]?\d{1,3}(,\d{3})+(\.\d+)?$/', $trimmed) === 1) {
                $trimmed = str_replace(',', '', $trimmed);
            }

            if (! is_numeric($trimmed)) {
                return null;
            }

            $number = (float) $trimmed;

            return is_finite($number) && $number >= 0 ? (int) $number : null;
        }

        return null;
    }
}
