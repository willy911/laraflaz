<?php

namespace App\Services\Legacy;

use App\Models\ApiCancel;
use App\Models\ApiProvider;
use App\Models\ApiRefill;
use App\Models\ApiRequestParam;
use App\Models\CancelList;
use App\Models\OrderList;
use App\Models\RefillList;
use App\Models\User;
use App\Services\Order\OrderPlacementService;
use App\Services\Provider\ProviderResponseLogger;
use App\Support\ProviderParam;
use App\Support\SafeOutboundUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Permintaan cancel/refill API legacy setara CI:
 *  - Api::cancel()  (data sukses: cancel_id, order_id, msg cancel)
 *  - Api::refill()  (data sukses: refill_id, order_id, msg Refill)
 *
 * Urutan cabang per aksi (dipakai bersama web dan seluruh API):
 *  1. Order harus milik user; tidak ada -> 'Pesanan tidak ditemukan'.
 *  2. Gerbang layanan + status + is_refund:
 *     - Order yang sudah direfund (is_refund != 0) selalu ditolak.
 *     - Refill hanya boleh bila is_refill = 1 dan status
 *       'Success'/'Completed' (case-insensitive, di-trim).
 *       Gagal -> 'Refill belum bisa digunakan.'.
 *     - Cancel hanya boleh bila is_cancel = 1 dan status BUKAN
 *       'Success'/'Completed'/'Error'/'Partial'/'Canceled'/'Cancelled'.
 *       Gagal -> 'Pesanan tidak dapat dibatalkan.'.
 *  3. Gerbang waktu next_cancel/next_refill (khusus request user/API,
 *     bukan force admin): bila masih di masa depan, exception pesan
 *     gagal. CATATAN deviasi yang disengaja: CI lama tidak membalas apa
 *     pun di cabang ini (diam), di sini dibalas eksplisit agar klien API
 *     mendapat jawaban.
 *  4. Provider manual (ApiProvider.is_manual = 1): tanpa HTTP,
 *     api_cancel_id/api_refill_id = 0 dan log = 0 (persis CI).
 *  5. Non-manual: SATU-SATUNYA cabang HTTP di service ini. Config/
 *     endpoint hilang, HTTP gagal, atau id provider kosong -> exception
 *     pesan gagal, TANPA insert.
 *
 * forceRefill/forceCancel (admin) melewati gerbang waktu/cooldown saja,
 * mencari order berdasarkan id, tetap mewajibkan gerbang layanan + status
 * + is_refund yang sama dengan request user, dan memakai jalur provider
 * yang sama.
 *
 * Sukses: insert cancel_list/refill_list status 'Pending' dan update
 * next_cancel/next_refill order = now + cooldown dalam satu transaksi
 * dengan baris order dikunci (lockForUpdate). Gerbang kelayakan, gerbang
 * waktu, klaim next_*, panggilan provider, dan insert semuanya dievaluasi
 * di dalam lock yang sama; provider gagal = rollback penuh (next_* tidak
 * berubah, tidak ada insert).
 * Cooldown default 1440 menit (24 jam) untuk cancel maupun refill.
 * Pencarian kunci id provider memakai searchKey() publik milik
 * OrderPlacementService (port codew_helper search_key) — dipakai
 * ulang, bukan diduplikasi.
 */
class OrderActionService
{
    private const CANCEL_FAILED = 'Gagal Melakukan Permintaan cancel (Waktu cancel Sebelumnya Belum Selesai)';

    private const REFILL_FAILED = 'Gagal Melakukan Permintaan Refill (Waktu Refill Sebelumnya Belum Selesai)';

    private const CANCEL_UNAVAILABLE = 'Pesanan tidak dapat dibatalkan.';

    private const REFILL_UNAVAILABLE = 'Refill belum bisa digunakan.';

    /**
     * Skema legacy `cancel_list` dan `refill_list` memakai varchar(111) untuk
     * kolom `service`, `target`, `api_cancel_id`, `api_log_cancel`,
     * `api_refill_id`, dan `api_log_refill`; nilai dari `order_list` (text)
     * harus dipotong agar tidak ditolak MySQL strict mode.
     */
    private const LEGACY_ACTION_VARCHAR_LIMIT = 111;

    public function __construct(private OrderPlacementService $orderPlacementService)
    {
    }

    /**
     * @param  int|null  $cooldownMinutes  null = default 1440 menit (1 hari)
     * @return array{cancel_id: int, order_id: int, msg: string}
     *
     * @throws LegacyOrderActionException
     */
    public function requestCancel(User $user, int $orderId, ?int $cooldownMinutes = null): array
    {
        return $this->request($user, $orderId, 'cancel', $cooldownMinutes);
    }

    /**
     * @return array{refill_id: int, order_id: int, msg: string}
     *
     * @throws LegacyOrderActionException
     */
    public function requestRefill(User $user, int $orderId): array
    {
        return $this->request($user, $orderId, 'refill');
    }

    /**
     * Force cancel admin: bypass waktu/cooldown saja; gerbang layanan,
     * status, dan is_refund tetap ditegakkan lewat actionAllowed().
     * Memanggil provider bila non-manual.
     *
     * @param  int|null  $cooldownMinutes  null = default 1440 menit (1 hari)
     * @return array{cancel_id: int, order_id: int, msg: string}
     *
     * @throws LegacyOrderActionException
     */
    public function forceCancel(int $orderId, ?int $cooldownMinutes = null): array
    {
        return $this->force($orderId, 'cancel', $cooldownMinutes);
    }

    /**
     * Force refill admin: bypass waktu/cooldown saja; gerbang layanan,
     * status, dan is_refund tetap ditegakkan lewat actionAllowed().
     * Memanggil provider bila non-manual.
     *
     * @return array{refill_id: int, order_id: int, msg: string}
     *
     * @throws LegacyOrderActionException
     */
    public function forceRefill(int $orderId): array
    {
        return $this->force($orderId, 'refill');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws LegacyOrderActionException
     */
    private function request(User $user, int $orderId, string $action, ?int $cooldownMinutes = null): array
    {
        $isCancel = $action === 'cancel';
        $failedMessage = $isCancel ? self::CANCEL_FAILED : self::REFILL_FAILED;
        $nextField = $isCancel ? 'next_cancel' : 'next_refill';
        $logType = $isCancel
            ? ProviderResponseLogger::TYPE_ORDER_CANCEL_CREATE
            : ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE;

        try {
            [$resultOrderId, $insertId, $responseLogs, $logContext] = DB::transaction(function () use ($user, $orderId, $action, $isCancel, $failedMessage, $nextField, $cooldownMinutes): array {
                $lockedOrder = OrderList::query()
                    ->where('user_id', $user->id)
                    ->whereKey($orderId)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedOrder) {
                    throw new LegacyOrderActionException('Pesanan tidak ditemukan');
                }

                // Gerbang kelayakan + waktu dievaluasi ulang di dalam lock agar
                // keputusan memakai state order terbaru.
                if (! $this->actionAllowed($lockedOrder, $isCancel)) {
                    throw new LegacyOrderActionException($isCancel ? self::CANCEL_UNAVAILABLE : self::REFILL_UNAVAILABLE);
                }

                if (! $this->timePassed($lockedOrder->{$nextField} ?? null)) {
                    throw new LegacyOrderActionException($failedMessage);
                }

                $now = now();
                $nowString = $now->toDateTimeString();

                // Klaim next_* SEBELUM panggilan provider. Lock baris order tetap
                // dipegang sampai insert selesai; provider gagal/exception
                // menggagalkan transaksi sehingga klaim ini ikut di-rollback.
                $lockedOrder->forceFill([
                    $nextField => $now->copy()->addMinutes($cooldownMinutes ?? 1440)->toDateTimeString(),
                ])->save();

                [$providerId, $providerLog, $responseLogs] = $this->resolveProviderAction($lockedOrder, $action, $failedMessage);

                $insertId = $this->createActionRow(
                    $lockedOrder,
                    $isCancel,
                    (int) $user->id,
                    $providerId,
                    $providerLog,
                    $nowString
                );

                $logContext = [
                    'user_id' => (int) $lockedOrder->user_id,
                    'order_id' => (int) $lockedOrder->id,
                    'service_id' => (int) $lockedOrder->service_id,
                    'service_provider_id' => (int) $lockedOrder->api_id,
                    'order_cancel_id' => $isCancel ? $insertId : null,
                    'order_refill_id' => $isCancel ? null : $insertId,
                ];

                return [(int) $lockedOrder->id, $insertId, $responseLogs, $logContext];
            });
        } catch (LegacyOrderActionException $e) {
            // Log kegagalan provider SETELAH rollback agar tidak ikut hilang.
            if ($e->providerLogs !== null) {
                $order = OrderList::query()->find($orderId);

                app(ProviderResponseLogger::class)->record(
                    $logType,
                    false,
                    $e->providerLogs,
                    [
                        'user_id' => $order?->user_id,
                        'order_id' => $orderId,
                        'service_id' => $order?->service_id,
                        'service_provider_id' => $order?->api_id,
                        'order_refill_id' => null,
                        'order_cancel_id' => null,
                    ]
                );
            }

            throw $e;
        }

        if ($responseLogs !== null) {
            app(ProviderResponseLogger::class)->record($logType, true, $responseLogs, $logContext);
        }

        return $this->formatResult($isCancel, $resultOrderId, $insertId);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws LegacyOrderActionException
     */
    private function force(int $orderId, string $action, ?int $cooldownMinutes = null): array
    {
        $isCancel = $action === 'cancel';
        $failedMessage = $isCancel ? self::CANCEL_FAILED : self::REFILL_FAILED;
        $nextField = $isCancel ? 'next_cancel' : 'next_refill';
        $logType = $isCancel
            ? ProviderResponseLogger::TYPE_ORDER_CANCEL_CREATE
            : ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE;

        try {
            [$resultOrderId, $insertId, $responseLogs, $logContext] = DB::transaction(function () use ($orderId, $action, $isCancel, $failedMessage, $nextField, $cooldownMinutes): array {
                $lockedOrder = OrderList::query()
                    ->whereKey($orderId)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedOrder) {
                    throw new LegacyOrderActionException('Pesanan tidak ditemukan');
                }

                if (! $this->actionAllowed($lockedOrder, $isCancel)) {
                    throw new LegacyOrderActionException($isCancel ? self::CANCEL_UNAVAILABLE : self::REFILL_UNAVAILABLE);
                }

                $now = now();
                $nowString = $now->toDateTimeString();

                // Force admin melewati gerbang waktu/cooldown, tetapi klaim
                // next_* tetap dilakukan sebelum panggilan provider di dalam
                // transaksi yang sama.
                $lockedOrder->forceFill([
                    $nextField => $now->copy()->addMinutes($cooldownMinutes ?? 1440)->toDateTimeString(),
                ])->save();

                [$providerId, $providerLog, $responseLogs] = $this->resolveProviderAction($lockedOrder, $action, $failedMessage);

                $insertId = $this->createActionRow(
                    $lockedOrder,
                    $isCancel,
                    (int) $lockedOrder->user_id,
                    $providerId,
                    $providerLog,
                    $nowString
                );

                $logContext = [
                    'user_id' => (int) $lockedOrder->user_id,
                    'order_id' => (int) $lockedOrder->id,
                    'service_id' => (int) $lockedOrder->service_id,
                    'service_provider_id' => (int) $lockedOrder->api_id,
                    'order_cancel_id' => $isCancel ? $insertId : null,
                    'order_refill_id' => $isCancel ? null : $insertId,
                ];

                return [(int) $lockedOrder->id, $insertId, $responseLogs, $logContext];
            });
        } catch (LegacyOrderActionException $e) {
            // Log kegagalan provider SETELAH rollback agar tidak ikut hilang.
            if ($e->providerLogs !== null) {
                $order = OrderList::query()->find($orderId);

                app(ProviderResponseLogger::class)->record(
                    $logType,
                    false,
                    $e->providerLogs,
                    [
                        'user_id' => $order?->user_id,
                        'order_id' => $orderId,
                        'service_id' => $order?->service_id,
                        'service_provider_id' => $order?->api_id,
                        'order_refill_id' => null,
                        'order_cancel_id' => null,
                    ]
                );
            }

            throw $e;
        }

        if ($responseLogs !== null) {
            app(ProviderResponseLogger::class)->record($logType, true, $responseLogs, $logContext);
        }

        return $this->formatResult($isCancel, $resultOrderId, $insertId);
    }

    /**
     * Gerbang kelayakan aksi (dipakai request user/API maupun force admin):
     *  - is_refund harus 0 (order yang sudah direfund tidak boleh aksi lagi);
     *  - cancel: is_cancel = 1 dan status bukan status final/terminal;
     *  - refill: is_refill = 1 dan status hanya Success/Completed.
     * Status dinormalisasi lower+trim.
     */
    private function actionAllowed(OrderList $order, bool $isCancel): bool
    {
        if ((int) ($order->is_refund ?? 0) !== 0) {
            return false;
        }

        $status = strtolower(trim((string) $order->status));

        if ($isCancel) {
            return (int) $order->is_cancel === 1
                && ! in_array($status, ['success', 'completed', 'error', 'partial', 'canceled', 'cancelled'], true);
        }

        return (int) $order->is_refill === 1
            && in_array($status, ['success', 'completed'], true);
    }

    /**
     * Insert baris cancel_list/refill_list untuk aksi yang sudah lolos
     * gerbang dan panggilan provider.
     */
    private function createActionRow(
        OrderList $lockedOrder,
        bool $isCancel,
        int $userId,
        mixed $providerId,
        mixed $providerLog,
        string $nowString
    ): int {
        $apiId = (int) ($lockedOrder->api_id ?? 0);

        $attributes = [
            'user_id' => $userId,
            'order_id' => (int) $lockedOrder->id,
            'api_id' => $apiId,
            'service' => $this->fitLegacyActionVarchar($lockedOrder->service),
            'target' => $this->fitLegacyActionVarchar($lockedOrder->target),
            'created_at' => $nowString,
            'updated_at' => $nowString,
        ];

        // cancel_list di skema fp_test/fp_test_dev tidak punya kolom
        // status (refill_list punya) — hanya isi bila kolomnya ada,
        // agar insert tidak gagal "unknown column" seperti CI lama.
        $table = $isCancel ? 'cancel_list' : 'refill_list';
        if (Schema::hasColumn($table, 'status')) {
            $attributes['status'] = 'Pending';
        }

        if ($isCancel) {
            $attributes['api_cancel_id'] = $this->fitLegacyActionVarchar($providerId);
            $attributes['api_log_cancel'] = $this->fitLegacyActionVarchar($providerLog);

            $row = CancelList::query()->create($attributes);
        } else {
            $attributes['api_refill_id'] = $this->fitLegacyActionVarchar($providerId);
            $attributes['api_log_refill'] = $this->fitLegacyActionVarchar($providerLog);

            $row = RefillList::query()->create($attributes);
        }

        return (int) $row->id;
    }

    /**
     * Potong nilai menjadi maksimal 111 karakter (batas varchar(111) legacy,
     * setara skema `cancel_list`/`refill_list`) tanpa memecah multibyte UTF-8.
     * Nilai <= 111 karakter (atau null) dikembalikan apa adanya.
     */
    private function fitLegacyActionVarchar(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr((string) $value, 0, self::LEGACY_ACTION_VARCHAR_LIMIT, 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    private function formatResult(bool $isCancel, int $orderId, int $insertId): array
    {
        if ($isCancel) {
            return [
                'cancel_id' => $insertId,
                'order_id' => $orderId,
                'msg' => 'Berhasil melakukan permintaan cancel.',
            ];
        }

        return [
            'refill_id' => $insertId,
            'order_id' => $orderId,
            'msg' => 'Berhasil melakukan permintaan Refill.',
        ];
    }

    /**
     * Semantik CI: time() > strtotime(next_*). Nilai kosong/tak terbaca
     * diperlakukan CI sebagai lolos (strtotime gagal = false, time()
     * selalu > 0) — dipertahankan di sini.
     */
    private function timePassed(mixed $value): bool
    {
        if ($value === null || (string) $value === '') {
            return true;
        }

        $timestamp = strtotime((string) $value);

        if ($timestamp === false) {
            return true;
        }

        return time() > $timestamp;
    }

    /**
     * Menentukan id + log provider untuk satu aksi.
     *
     * @return array{0: mixed, 1: mixed, 2: mixed} [provider id, provider log, JSON respons penuh (null untuk manual)]
     *
     * @throws LegacyOrderActionException pesan gagal aksi (dengan providerLogs terisi untuk kegagalan provider)
     */
    private function resolveProviderAction(OrderList $order, string $action, string $failedMessage): array
    {
        $apiId = (int) ($order->api_id ?? 0);
        $apiProvider = $apiId > 0 ? ApiProvider::query()->find($apiId) : null;

        // Cabang manual ala CI: tanpa HTTP, id & log = 0.
        if ($apiProvider !== null && (int) $apiProvider->is_manual === 1) {
            return [0, 0, null];
        }

        // Bukan manual — satu-satunya jalur HTTP di sini.
        if (! $apiProvider) {
            throw new LegacyOrderActionException($failedMessage, 0, null, [
                'error' => 'Provider tidak ditemukan',
                'api_id' => $apiId,
            ]);
        }

        if ($action === 'cancel') {
            $config = ApiCancel::query()->where('api_id', $apiId)->first();
            $endPoint = $config?->end_point;
            $idKey = $config?->cancel_id_key;
        } else {
            $config = ApiRefill::query()->where('api_id', $apiId)->first();
            $endPoint = $config?->end_point;
            $idKey = $config?->refill_id_key;
        }

        if (! $config || ! is_string($endPoint) || trim($endPoint) === ''
            || ! is_string($idKey) || trim($idKey) === '') {
            throw new LegacyOrderActionException($failedMessage, 0, null, [
                'error' => 'Konfigurasi API tidak lengkap',
                'action' => $action,
                'api_id' => $apiId,
            ]);
        }

        try {
            $safe = SafeOutboundUrl::assertSafeResolved((string) $endPoint);
            $endPoint = $safe['url'];
        } catch (\InvalidArgumentException $e) {
            throw new LegacyOrderActionException($failedMessage, 0, $e, [
                'error' => 'Endpoint provider tidak aman',
                'action' => $action,
                'message' => $e->getMessage(),
            ]);
        }

        $params = $this->buildProviderParams((int) $apiId, $action, $order);

        try {
            $response = Http::withOptions($safe['options'])->timeout(15)->withoutRedirecting()->asForm()->post($endPoint, $params);
        } catch (Throwable $e) {
            throw new LegacyOrderActionException($failedMessage, 0, $e, [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
        }

        if ($response->status() !== 200) {
            throw new LegacyOrderActionException($failedMessage, 0, null, [
                'http_status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 60000),
            ]);
        }

        $body = $response->body();
        $jsonResult = json_decode($body, true);

        if (! is_array($jsonResult)) {
            throw new LegacyOrderActionException($failedMessage, 0, null, [
                'http_status' => 200,
                'body' => mb_substr($body, 0, 60000),
            ]);
        }

        $providerId = $this->orderPlacementService->searchKey($jsonResult, $idKey);

        if (empty($providerId) || is_array($providerId) || is_object($providerId)) {
            throw new LegacyOrderActionException($failedMessage, 0, null, $jsonResult);
        }

        // Kolom log hanya varchar(111): respons full CI dipotong aman.
        $providerLog = mb_substr($body, 0, 100);

        return [(string) $providerId, $providerLog, $jsonResult];
    }

    /**
     * Pemetaan api_request_param ala CI Api::cancel/refill:
     * param_type 'custom' => param_value literal; selain itu hanya
     * param_value 'order_id' => order.api_order_id.
     *
     * @return array<string, mixed>
     */
    private function buildProviderParams(int $apiId, string $action, OrderList $order): array
    {
        $params = [];

        $rows = ApiRequestParam::query()
            ->where('api_id', $apiId)
            ->where('api_type', $action)
            ->get();

        foreach ($rows as $row) {
            $paramKey = (string) $row->param_key;
            $paramValue = (string) $row->param_value;

            if ($row->param_type === 'custom') {
                $params[$paramKey] = ProviderParam::resolveValue($apiId, $row->param_value);
            } elseif ($paramValue === 'order_id') {
                $params[$paramKey] = $order->api_order_id;
            }
        }

        return $params;
    }
}
