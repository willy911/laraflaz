<?php

namespace App\Services\Cron;

use App\Models\ApiRequestParam;
use App\Support\ProviderParam;
use Illuminate\Support\Collection;

/**
 * Penyusun parameter body provider (form_params) untuk cronjob, dipisah
 * dari command agar tidak diduplikasi dan agar tidak ada panggilan HTTP
 * di dalamnya (HTTP tetap hanya di cabang enabled milik command).
 *
 * Semua aturan pemetaan mengikuti CI:
 *  - Layanan::updates(): hanya param_type 'custom' (api_type = 'service').
 *  - Order::status(): custom literal, selain itu param_value 'id'
 *    diisi order.api_order_id (api_type = 'status').
 *  - Order::refill(): custom literal, selain itu param_value 'order_id'
 *    diisi order.api_order_id (api_type = 'refill').
 *  - Order::status_refill(): custom literal, selain itu param_value
 *    'order_id' diisi refill.api_refill_id (api_type = 'status_refill').
 *
 * Token dinamis lain yang dikenal CI order-create (target, quantity,
 * dst.) tidak dipakai cronjob, jadi tidak diterjemahkan di sini.
 */
class ProviderParamBuilder
{
    /**
     * Parameter untuk sinkronisasi daftar layanan (Layanan::updates).
     *
     * @return array<string, mixed>
     */
    public function forService(int $apiId): array
    {
        $params = [];

        foreach ($this->rows($apiId, 'service') as $row) {
            if ($row->param_type === 'custom') {
                $params[(string) $row->param_key] = ProviderParam::resolveValue($apiId, $row->param_value);
            }
        }

        return $params;
    }

    /**
     * Parameter polling status order (Order::status).
     *
     * @return array<string, mixed>
     */
    public function forOrderStatus(int $apiId, mixed $apiOrderId): array
    {
        $params = [];

        foreach ($this->rows($apiId, 'status') as $row) {
            if ($row->param_type === 'custom') {
                $params[(string) $row->param_key] = ProviderParam::resolveValue($apiId, $row->param_value);
            } elseif ((string) $row->param_value === 'id') {
                $params[(string) $row->param_key] = $apiOrderId;
            }
        }

        return $params;
    }

    /**
     * Parameter permintaan refill (Order::refill).
     *
     * @return array<string, mixed>
     */
    public function forRefill(int $apiId, mixed $orderApiOrderId): array
    {
        $params = [];

        foreach ($this->rows($apiId, 'refill') as $row) {
            if ($row->param_type === 'custom') {
                $params[(string) $row->param_key] = ProviderParam::resolveValue($apiId, $row->param_value);
            } elseif ((string) $row->param_value === 'order_id') {
                $params[(string) $row->param_key] = $orderApiOrderId;
            }
        }

        return $params;
    }

    /**
     * Parameter polling status refill (Order::status_refill).
     *
     * @return array<string, mixed>
     */
    public function forRefillStatus(int $apiId, mixed $apiRefillId): array
    {
        $params = [];

        foreach ($this->rows($apiId, 'status_refill') as $row) {
            if ($row->param_type === 'custom') {
                $params[(string) $row->param_key] = ProviderParam::resolveValue($apiId, $row->param_value);
            } elseif ((string) $row->param_value === 'order_id') {
                $params[(string) $row->param_key] = $apiRefillId;
            }
        }

        return $params;
    }

    /**
     * CI hanya memanggil provider bila daftar api_request_param untuk
     * api_type tersebut tidak kosong; perilaku itu dipertahankan.
     */
    public function hasParams(int $apiId, string $apiType): bool
    {
        return $this->rows($apiId, $apiType)->isNotEmpty();
    }

    /**
     * @return Collection<int, ApiRequestParam>
     */
    private function rows(int $apiId, string $apiType)
    {
        return ApiRequestParam::query()
            ->where('api_id', $apiId)
            ->where('api_type', $apiType)
            ->orderBy('id')
            ->get();
    }
}
