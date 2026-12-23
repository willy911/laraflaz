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

        [$resultOrderId, $insertId] = DB::transaction(function () use ($user, $orderId, $action, $isCancel, $failedMessage, $nextField, $cooldownMinutes): array {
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

            [$providerId, $providerLog] = $this->resolveProviderAction($lockedOrder, $action, $failedMessage);

            $insertId = $this->createActionRow(
                $lockedOrder,
                $isCancel,
                (int) $user->id,
                $providerId,
                $providerLog,
                $nowString
            );

            return [(int) $lockedOrder->id, $insertId];
        });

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

        [$resultOrderId, $insertId] = DB::transaction(function () use ($orderId, $action, $isCancel, $failedMessage, $nextField, $cooldownMinutes): array {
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

            [$providerId, $providerLog] = $this->resolveProviderAction($lockedOrder, $action, $failedMessage);

            $insertId = $this->createActionRow(
                $lockedOrder,
                $isCancel,
                (int) $lockedOrder->user_id,
                $providerId,
                $providerLog,
                $nowString
            );

            return [(int) $lockedOrder->id, $insertId];
        });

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
            'service' => $lockedOrder->service,
            'target' => $lockedOrder->target,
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
            $attributes['api_cancel_id'] = $providerId;
            $attributes['api_log_cancel'] = $providerLog;

            $row = CancelList::query()->create($attributes);
        } else {
            $attributes['api_refill_id'] = $providerId;
            $attributes['api_log_refill'] = $providerLog;

            $row = RefillList::query()->create($attributes);
        }

        return (int) $row->id;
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
     * @return array{0: mixed, 1: mixed} [provider id, provider log]
     *
     * @throws LegacyOrderActionException pesan gagal aksi
     */
    private function resolveProviderAction(OrderList $order, string $action, string $failedMessage): array
    {
        $apiId = (int) ($order->api_id ?? 0);
        $apiProvider = $apiId > 0 ? ApiProvider::query()->find($apiId) : null;

        // Cabang manual ala CI: tanpa HTTP, id & log = 0.
        if ($apiProvider !== null && (int) $apiProvider->is_manual === 1) {
            return [0, 0];
        }

        // Bukan manual — satu-satunya jalur HTTP di sini.
        if (! $apiProvider) {
            throw new LegacyOrderActionException($failedMessage);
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
            throw new LegacyOrderActionException($failedMessage);
        }

        try {
            $safe = SafeOutboundUrl::assertSafeResolved((string) $endPoint);
            $endPoint = $safe['url'];
        } catch (\InvalidArgumentException $e) {
            throw new LegacyOrderActionException($failedMessage, 0, $e);
        }

        $params = $this->buildProviderParams((int) $apiId, $action, $order);

        try {
            $response = Http::withOptions($safe['options'])->timeout(15)->withoutRedirecting()->asForm()->post($endPoint, $params);
        } catch (Throwable $e) {
            throw new LegacyOrderActionException($failedMessage, 0, $e);
        }

        if ($response->status() !== 200) {
            throw new LegacyOrderActionException($failedMessage);
        }

        $body = $response->body();
        $jsonResult = json_decode($body, true);

        if (! is_array($jsonResult)) {
            throw new LegacyOrderActionException($failedMessage);
        }

        $providerId = $this->orderPlacementService->searchKey($jsonResult, $idKey);

        if (empty($providerId) || is_array($providerId) || is_object($providerId)) {
            throw new LegacyOrderActionException($failedMessage);
        }

        // Kolom log hanya varchar(111): respons full CI dipotong aman.
        $providerLog = mb_substr($body, 0, 100);

        return [(string) $providerId, $providerLog];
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
