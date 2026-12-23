<?php

namespace App\Http\Controllers\Callback;

use App\Http\Controllers\Controller;
use App\Models\ApiStatus;
use App\Models\OrderList;
use App\Services\Cron\ProviderParamBuilder;
use App\Support\SafeOutboundUrl;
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
 *    => Error). Update per id lokal order (whereKey($order->id), bukan
 *    api_order_id yang bisa bentrok/predictable): status, start_count,
 *    remains, api_log_status (body mentah), updated_at, next_refill (+1 hari);
 *    khusus status final (Success/Error/Partial) ditambah next_cancel
 *    (+8760 jam). Respons CI berupa baris teks "ID : <id> | Status: <status>"
 *    diakhiri <br> — di port ini diterjemahkan menjadi JSON terstruktur
 *    {id, status, start_count, remains, updated} agar kompatibel
 *    pemanggil JSON. `api_order_id` sengaja TIDAK dibocorkan di payload
 *    karena nilainya predictable/bisa bentrok antar provider.
 *  - Helper global json_search_key() direplikasi sebagai jsonSearchKey()
 *    privat di bawah (pola sama seperti CronSyncOrderStatusCommand yang
 *    memakai OrderPlacementService::searchKey — di sini direplikasi lokal
 *    agar kontrak CI terbaca langsung). CI TIDAK punya method to() —
 *    tidak ada endpoint to() yang perlu dibuat.
 *
 * Parameter status():
 *  - id / order_id (opsional): batasi ke satu order; tetap terikat
 *    deadline request.
 *  - Tanpa parameter: mengambil SEMUA order non-final (ORDER BY id DESC)
 *    untuk daftar respons seperti CI, tetapi polling provider dibatasi
 *    anggaran waktu (POLL_BUDGET_SECONDS dihitung dari awal request) dan
 *    ukuran batch (MAX_BATCH). Order manual (api_id 0) tidak dipoll dan
 *    tetap muncul di respons dengan updated=false. Target polling diacak
 *    agar adil antar order (semangat inRandomOrder() cron), bukan selalu
 *    id terakhir yang sama. Timeout HTTP per provider di-cap
 *    REQUEST_TIMEOUT_SECONDS (connect CONNECT_TIMEOUT_SECONDS) dan tidak
 *    pernah melewati sisa deadline.
 *
 * Polling memanggil provider secara normal (perilaku CI); kegagalan
 * polling (api_status/param hilang, HTTP gagal, JSON tak valid, status
 * tak dikenal, atau sisa waktu habis) => order dilewati dan respons
 * memuat updated=false.
 */
class ManiController extends Controller
{
    private const POLL_BUDGET_SECONDS = 18.0;

    private const MIN_POLL_REMAINING_SECONDS = 1.5;

    private const REQUEST_TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 4;

    private const MAX_BATCH = 100;

    public function __construct(
        private readonly ProviderParamBuilder $paramBuilder,
    ) {}

    public function status(Request $request): JsonResponse
    {
        Log::info('CHECKING ORDER');

        $startedAt = microtime(true);
        $deadline = $startedAt + self::POLL_BUDGET_SECONDS;

        $orderId = $request->input('id', $request->input('order_id'));

        if ($orderId !== null && $orderId !== '' && is_numeric($orderId)) {
            $order = OrderList::query()->whereKey((int) $orderId)->first();

            if (! $order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order tidak ditemukan.',
                ], 200);
            }

            $updated = $this->pollOrderIfNeeded($order, $deadline);

            return response()->json(
                array_merge($this->orderPayload($order->fresh() ?? $order), ['updated' => $updated]),
                200
            );
        }

        // Tanpa id: daftar respons tetap semua order non-final ala CI
        // Mani::status(), tetapi polling dibatasi time budget + batch.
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

        // Hanya order dengan api_id > 0 yang mungkin berubah saat polling;
        // order manual tetap masuk daftar respons dengan updated=false.
        $targets = $orders
            ->filter(static fn (OrderList $order): bool => (int) $order->api_id > 0)
            ->shuffle()
            ->values();

        $updatedById = [];
        $polled = 0;

        foreach ($targets as $order) {
            if ($polled >= self::MAX_BATCH
                || microtime(true) >= $deadline - self::MIN_POLL_REMAINING_SECONDS) {
                break;
            }

            $updatedById[(int) $order->id] = $this->pollOrderIfNeeded($order, $deadline);
            $polled++;
        }

        // Reload semua order yang di-list dalam satu query dan susun ulang
        // urutan id DESC; updated hanya true untuk order yang dipoll sukses.
        $freshOrders = OrderList::query()
            ->whereIn('id', $orders->pluck('id')->all())
            ->orderBy('id', 'desc')
            ->get();

        $payloads = [];

        foreach ($freshOrders as $order) {
            $payloads[] = array_merge(
                $this->orderPayload($order),
                ['updated' => $updatedById[(int) $order->id] ?? false]
            );
        }

        return response()->json([
            'orders' => $payloads,
            'count' => count($payloads),
        ], 200);
    }

    /**
     * Payload publik order; `api_order_id` tidak pernah disertakan.
     *
     * @return array{id: int, status: mixed, start_count: mixed, remains: mixed}
     */
    private function orderPayload(OrderList $order): array
    {
        return [
            'id' => (int) $order->id,
            'status' => $order->status,
            'start_count' => $order->start_count,
            'remains' => $order->remains,
        ];
    }

    /**
     * Polling satu order. Order final (Success/Error/Partial) tidak
     * dipoll — sama seperti kriteria loop CI.
     */
    private function pollOrderIfNeeded(OrderList $order, ?float $deadline = null): bool
    {
        if (in_array((string) $order->status, ['Success', 'Error', 'Partial'], true)) {
            return false;
        }

        return $this->pollProvider($order, $deadline);
    }

    /**
     * SATU-SATUNYA jalur HTTP di controller ini, dipanggil dari status().
     * Dengan deadline, timeout per request di-cap REQUEST_TIMEOUT_SECONDS
     * dan dipangkas agar tidak melewati sisa anggaran waktu; sisa waktu
     * terlalu tipis => lewati tanpa HTTP. Kegagalan apa pun (api_status/
     * param hilang, HTTP gagal, JSON tak valid, status tak dikenal) =>
     * order dilewati, false.
     */
    private function pollProvider(OrderList $order, ?float $deadline = null): bool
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

            $remaining = $deadline !== null
                ? $deadline - microtime(true)
                : (float) self::REQUEST_TIMEOUT_SECONDS;

            if ($remaining <= 0.5) {
                return false;
            }

            $timeout = max(
                1,
                (int) floor(min((float) self::REQUEST_TIMEOUT_SECONDS, $remaining - 0.25))
            );

            $params = $this->paramBuilder->forOrderStatus($apiId, $order->api_order_id);
            $safe = SafeOutboundUrl::assertSafeResolved((string) $apiStatus->end_point);
            $endPoint = $safe['url'];

            // Satu-satunya panggilan Http:: di file ini.
            $response = Http::withOptions($safe['options'])
                ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $timeout))
                ->timeout($timeout)
                ->withoutRedirecting()
                ->withHeaders(['Accept' => 'application/json'])
                ->asForm()
                ->post($endPoint, $params);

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
                'start_count' => $this->normalizeNonNegativeInt($startCount),
                'remains' => $this->normalizeNonNegativeInt($remains),
                'api_log_status' => $body,
                'updated_at' => $now,
                'next_refill' => now()->addDay()->format('Y-m-d H:i:s'),
            ];

            // CI: next_cancel hanya untuk status final (time()+60*60*8760).
            if (in_array($mapped, ['Success', 'Error', 'Partial'], true)) {
                $update['next_cancel'] = now()->addDays(365)->format('Y-m-d H:i:s');
            }

            // Update hanya baris order lokal yang dipilih (bukan
            // api_order_id provider yang bisa bentrok/predictable).
            OrderList::query()
                ->whereKey($order->id)
                ->update($update);

            return true;
        } catch (Throwable $e) {
            Log::error('Mani: gagal polling order #'.$order->id.': '.$e->getMessage());

            return false;
        }
    }

    /**
     * Normalisasi nilai numerik non-negatif dari provider (start_count/remains):
     * int, float finite, atau string angka (termasuk pemisah ribuan koma yang
     * wajar) -> int >= 0; nilai negatif, string kosong, bool, null, array,
     * objek, atau non-numerik -> null. Mencegah nilai negatif/string mentah
     * masuk ke kolom int MySQL strict.
     */
    private function normalizeNonNegativeInt(mixed $value): ?int
    {
        if (is_bool($value)) {
            return null;
        }

        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_float($value)) {
            if (! is_finite($value) || $value < 0) {
                return null;
            }

            return (int) $value;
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

            if (! is_finite($number) || $number < 0) {
                return null;
            }

            return (int) $number;
        }

        return null;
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
