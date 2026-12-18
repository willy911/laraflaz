<?php

namespace App\Http\Controllers\Callback;

use App\Http\Controllers\Controller;
use App\Models\ApiStatus;
use App\Models\OrderList;
use App\Services\Cron\ProviderParamBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Polling status order ke provider upstream — port CI Mani::status().
 *
 * Kontrak CI (dibaca dari sumber):
 *  - application/controllers/Mani.php::status() TANPA parameter: mengambil
 *    SEMUA order_list yang statusnya NOT IN ('Success','Error','Partial')
 *    (ORDER BY id DESC). Untuk tiap order: ambil api_status per api_id;
 *    bila tidak ada, lewati. Param dari api_request_param api_type='status'
 *    (custom literal; param_value 'id' => api_order_id). Provider dipanggil
 *    POST form_params ke api_status.end_point (timeout 30, Accept JSON).
 *    status/start_count/remains dibaca rekursif dari JSON respons memakai
 *    helper global json_search_key() (status_key/start_count_key/remains_key
 *    dari api_status). Status provider dinormalisasi strtoupper+trim lalu
 *    dipetakan (COMPLETED/COMPLETE/SUCCESS/DONE => Success; INPROGRESS/
 *    IN_PROGRESS/IN-PROGRESS/IN PROGRESS => In progress; PROCESSING/PROCESS
 *    => Processing; PENDING => Pending; PARTIAL/PARTIALLY/PARTIALLY
 *    COMPLETED/PARTIAL COMPLETE => Partial; CANCEL/CANCELLED/CANCELED/ERROR
 *    => Error). Update per api_order_id: status, start_count, remains,
 *    api_log_status (body mentah), updated_at, next_refill (+1 hari);
 *    khusus status final (Success/Error/Partial) ditambah next_cancel
 *    (+8760 jam). Respons CI berupa baris teks "ID : <id> | Status: <status>"
 *    diakhiri <br> — di port ini diterjemahkan menjadi JSON terstruktur
 *    {id, status, api_order_id, start_count, remains, updated} agar
 *    kompatibel pemanggil JSON.
 *  - Helper global json_search_key() direplikasi sebagai jsonSearchKey()
 *    privat di bawah (pola sama seperti CronSyncOrderStatusCommand yang
 *    memakai OrderPlacementService::searchKey — di sini direplikasi lokal
 *    agar kontrak CI terbaca langsung). CI TIDAK punya method to() —
 *    tidak ada endpoint to() yang perlu dibuat.
 *
 * Parameter status():
 *  - id / order_id (opsional): batasi ke satu order. Tanpa parameter:
 *    loop semua order non-final ala CI.
 *
 * Polling memanggil provider secara normal (perilaku CI); kegagalan
 * polling (api_status/param hilang, HTTP gagal, JSON tak valid, status
 * tak dikenal) => order dilewati dan respons memuat updated=false.
 */
class ManiController extends Controller
{
    public function __construct(
        private readonly ProviderParamBuilder $paramBuilder,
    ) {
    }

    public function status(Request $request): JsonResponse
    {
        Log::info('CHECKING ORDER');

        $orderId = $request->input('id', $request->input('order_id'));

        if ($orderId !== null && $orderId !== '' && is_numeric($orderId)) {
            $order = OrderList::query()->whereKey((int) $orderId)->first();

            if (! $order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order tidak ditemukan.',
                ], 200);
            }

            $updated = $this->pollOrderIfNeeded($order);

            return response()->json(
                array_merge($this->orderPayload($order->fresh() ?? $order), ['updated' => $updated]),
                200
            );
        }

        // Tanpa id: loop semua order non-final ala CI Mani::status().
        $orders = OrderList::query()
            ->whereNotIn('status', ['Success', 'Error', 'Partial'])
            ->orderBy('id', 'desc')
            ->get();

        if ($orders->isEmpty()) {
            return response()->json([
                'orders' => [],
                'count' => 0,
                'message' => 'Tidak ada pesanan pending',
            ], 200);
        }

        $payloads = [];

        foreach ($orders as $order) {
            $updated = $this->pollOrderIfNeeded($order);
            $payloads[] = array_merge(
                $this->orderPayload($order->fresh() ?? $order),
                ['updated' => $updated]
            );
        }

        return response()->json([
            'orders' => $payloads,
            'count' => count($payloads),
        ], 200);
    }

    /**
     * @return array{id: int, status: mixed, api_order_id: mixed, start_count: mixed, remains: mixed}
     */
    private function orderPayload(OrderList $order): array
    {
        return [
            'id' => (int) $order->id,
            'status' => $order->status,
            'api_order_id' => $order->api_order_id,
            'start_count' => $order->start_count,
            'remains' => $order->remains,
        ];
    }

    /**
     * Polling satu order. Order final (Success/Error/Partial) tidak
     * dipoll — sama seperti kriteria loop CI.
     */
    private function pollOrderIfNeeded(OrderList $order): bool
    {
        if (in_array((string) $order->status, ['Success', 'Error', 'Partial'], true)) {
            return false;
        }

        return $this->pollProvider($order);
    }

    /**
     * SATU-SATUNYA jalur HTTP di controller ini, dipanggil dari status().
     * Kegagalan apa pun (api_status/param hilang, HTTP gagal, JSON tak
     * valid, status tak dikenal) => order dilewati, false.
     */
    private function pollProvider(OrderList $order): bool
    {
        try {
            $apiId = (int) $order->api_id;

            $apiStatus = ApiStatus::query()->where('api_id', $apiId)->first();

            if (! $apiStatus) {
                return false;
            }

            if (! $this->paramBuilder->hasParams($apiId, 'status')) {
                return false;
            }

            $params = $this->paramBuilder->forOrderStatus($apiId, $order->api_order_id);

            // Satu-satunya panggilan Http:: di file ini.
            $response = Http::timeout(30)
                ->withHeaders(['Accept' => 'application/json'])
                ->asForm()
                ->post((string) $apiStatus->end_point, $params);

            if ($response->status() !== 200) {
                Log::error('Mani: HTTP '.$response->status().' saat cek status order #'.$order->id);

                return false;
            }

            $body = $response->body();
            $jsonResult = $response->json();

            if (! is_array($jsonResult)) {
                Log::error('Mani: respons status provider bukan JSON valid untuk order #'.$order->id);

                return false;
            }

            $status = $this->jsonSearchKey($jsonResult, (string) ($apiStatus->status_key ?? ''));
            $startCount = $this->jsonSearchKey($jsonResult, (string) ($apiStatus->start_count_key ?? ''));
            $remains = $this->jsonSearchKey($jsonResult, (string) ($apiStatus->remains_key ?? ''));

            if (! $status || ! is_string($status)) {
                return false;
            }

            $mapped = $this->mapStatus(strtoupper(trim($status)));

            if ($mapped === null) {
                return false;
            }

            $now = now()->format('Y-m-d H:i:s');

            $update = [
                'status' => $mapped,
                'start_count' => is_scalar($startCount) ? $startCount : null,
                'remains' => is_scalar($remains) ? $remains : null,
                'api_log_status' => $body,
                'updated_at' => $now,
                'next_refill' => now()->addDay()->format('Y-m-d H:i:s'),
            ];

            // CI: next_cancel hanya untuk status final (time()+60*60*8760).
            if (in_array($mapped, ['Success', 'Error', 'Partial'], true)) {
                $update['next_cancel'] = now()->addDays(365)->format('Y-m-d H:i:s');
            }

            // CI mengupdate per api_order_id.
            OrderList::query()
                ->where('api_order_id', $order->api_order_id)
                ->update($update);

            return true;
        } catch (Throwable $e) {
            Log::error('Mani: gagal polling order #'.$order->id.': '.$e->getMessage());

            return false;
        }
    }

    /**
     * Peta status provider ala CI Mani::status() ($status_map).
     */
    private function mapStatus(string $normalized): ?string
    {
        return match ($normalized) {
            'COMPLETED', 'COMPLETE', 'SUCCESS', 'DONE' => 'Success',
            'INPROGRESS', 'IN_PROGRESS', 'IN-PROGRESS', 'IN PROGRESS' => 'In progress',
            'PROCESSING', 'PROCESS' => 'Processing',
            'PENDING' => 'Pending',
            'PARTIAL', 'PARTIALLY', 'PARTIALLY COMPLETED', 'PARTIAL COMPLETE' => 'Partial',
            'CANCEL', 'CANCELLED', 'CANCELED', 'ERROR' => 'Error',
            default => null,
        };
    }

    /**
     * Replika helper global json_search_key() CI Mani.php: cari kunci
     * secara rekursif; kembalikan false bila tidak ditemukan (atau kunci
     * kosong). Perbandingan kunci longgar (==) seperti CI.
     */
    private function jsonSearchKey(array $array, string $key): mixed
    {
        if ($key === '') {
            return false;
        }

        foreach ($array as $k => $v) {
            if ($k == $key) {
                return $v;
            }

            if (is_array($v)) {
                $result = $this->jsonSearchKey($v, $key);

                if ($result !== false) {
                    return $result;
                }
            }
        }

        return false;
    }
}
