<?php

namespace App\Services\Provider;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\DB;
use JsonSerializable;
use Throwable;

/**
 * Pencatat respon API provider upstream ke tabel `service_provider_responses`.
 *
 * Hanya respon request refill (`order_refill_create`) dan request cancel
 * (`order_cancel_create`) yang dipersist; tipe lain diabaikan tanpa error.
 * Logging bersifat best-effort: kegagalan DB/encoding ditelan agar tidak
 * pernah menggagalkan alur utama (order/refill/cancel/profile/fetch).
 */
class ProviderResponseLogger
{
    public const TYPE_ACCOUNT_PROFILE = 'account_profile';

    public const TYPE_ORDER_CREATE = 'order_create';

    public const TYPE_ORDER_STATUS = 'order_status';

    public const TYPE_ORDER_CANCEL_CREATE = 'order_cancel_create';

    public const TYPE_ORDER_REFILL_CREATE = 'order_refill_create';

    public const TYPE_ORDER_REFILL_STATUS = 'order_refill_status';

    /** @var list<string> Tipe yang boleh dipersist ke tabel. */
    public const RECORDABLE_TYPES = [
        self::TYPE_ORDER_CANCEL_CREATE,
        self::TYPE_ORDER_REFILL_CREATE,
    ];

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private const MAX_RAW_LOG_LENGTH = 60000;

    /**
     * @param  array{
     *     user_id?: mixed,
     *     order_id?: mixed,
     *     order_refill_id?: mixed,
     *     order_cancel_id?: mixed,
     *     service_id?: mixed,
     *     service_provider_id?: mixed
     * }  $context
     */
    public function record(string $type, bool $success, mixed $logs = null, array $context = []): void
    {
        if (! in_array($type, self::RECORDABLE_TYPES, true)) {
            return;
        }

        try {
            DB::table('service_provider_responses')->insert([
                'type' => $type,
                'status' => $success ? 'success' : 'fail',
                'user_id' => $this->nullableInt($context['user_id'] ?? null),
                'order_id' => $this->nullableInt($context['order_id'] ?? null),
                'order_refill_id' => $this->nullableInt($context['order_refill_id'] ?? null),
                'order_cancel_id' => $this->nullableInt($context['order_cancel_id'] ?? null),
                'service_id' => $this->nullableInt($context['service_id'] ?? null),
                'service_provider_id' => $this->nullableInt($context['service_provider_id'] ?? null),
                'logs' => $this->encodeLogs($this->normalizeLogs($logs)),
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // Logging tidak boleh menggagalkan flow utama.
        }
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @return array<mixed>
     */
    private function normalizeLogs(mixed $logs): array
    {
        if ($logs === null) {
            return [];
        }

        if (is_array($logs)) {
            return $logs;
        }

        if (is_string($logs)) {
            $trimmed = trim($logs);
            if ($trimmed !== '') {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }

            return ['raw' => mb_substr($logs, 0, self::MAX_RAW_LOG_LENGTH)];
        }

        if ($logs instanceof Arrayable) {
            $array = $logs->toArray();

            return is_array($array) ? $array : [];
        }

        if ($logs instanceof JsonSerializable) {
            $serialized = $logs->jsonSerialize();

            if ($serialized === $logs) {
                return [];
            }

            if (is_array($serialized)) {
                return $serialized;
            }

            if (is_string($serialized) || is_object($serialized)) {
                return $this->normalizeLogs($serialized);
            }

            if ($serialized === null) {
                return [];
            }

            return ['raw' => $serialized];
        }

        if (is_object($logs)) {
            $encoded = json_encode($logs, self::JSON_FLAGS);
            if (is_string($encoded)) {
                $decoded = json_decode($encoded, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }

            return ['raw' => mb_substr((string) $logs, 0, self::MAX_RAW_LOG_LENGTH)];
        }

        if (is_scalar($logs)) {
            return ['raw' => $logs];
        }

        return [];
    }

    /**
     * @param  array<mixed>  $logs
     */
    private function encodeLogs(array $logs): string
    {
        try {
            $encoded = json_encode($logs, self::JSON_FLAGS);
            if (is_string($encoded)) {
                return $encoded;
            }
        } catch (Throwable) {
            // Jatuh ke fallback di bawah.
        }

        return '[]';
    }
}
