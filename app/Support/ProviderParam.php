<?php

namespace App\Support;

use App\Models\ApiProvider;
use InvalidArgumentException;

/**
 * Marker aman untuk parameter request yang nilainya berasal dari kolom
 * default provider (`api.api_id`, `api.api_key`, `api.secret_key`).
 *
 * Nilai secret provider tidak pernah disimpan plaintext di
 * `api_request_param`; yang disimpan hanya marker
 * `@@provider_default:<target>@@` dan di-resolve saat runtime
 * (profile, cronjob, order-create, cancel/refill). Nilai legacy yang
 * masih plaintext tetap didukung apa adanya.
 */
class ProviderParam
{
    public const MARKER_PREFIX = '@@provider_default:';

    public const MARKER_SUFFIX = '@@';

    /** @var list<string> */
    public const TARGETS = ['api_id', 'api_key', 'secret_key'];

    public static function markerFor(string $target): string
    {
        if (! in_array($target, self::TARGETS, true)) {
            throw new InvalidArgumentException('Target default parameter tidak valid.');
        }

        return self::MARKER_PREFIX.$target.self::MARKER_SUFFIX;
    }

    public static function isMarker(mixed $value): bool
    {
        return self::targetFromMarker($value) !== null;
    }

    public static function targetFromMarker(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        if (! str_starts_with($value, self::MARKER_PREFIX) || ! str_ends_with($value, self::MARKER_SUFFIX)) {
            return null;
        }

        $length = strlen($value) - strlen(self::MARKER_PREFIX) - strlen(self::MARKER_SUFFIX);
        if ($length <= 0) {
            return null;
        }

        $target = substr($value, strlen(self::MARKER_PREFIX), $length);

        return in_array($target, self::TARGETS, true) ? $target : null;
    }

    /**
     * Ubah nilai yang persis sama dengan salah satu field provider
     * (non-empty) menjadi marker target terkait. Nilai lain dikembalikan
     * apa adanya. Marker tidak pernah memuat nilai secret.
     */
    public static function normalizeForStorage(int $apiId, string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (self::isMarker($value)) {
            return $value;
        }

        $provider = ApiProvider::query()->find($apiId);
        if ($provider === null) {
            return $value;
        }

        foreach (['api_key', 'secret_key', 'api_id'] as $target) {
            $fieldValue = (string) ($provider->{$target} ?? '');
            if ($fieldValue !== '' && $value === $fieldValue) {
                return self::markerFor($target);
            }
        }

        return $value;
    }

    /**
     * Resolve marker ke nilai field provider saat ini. Bukan marker ->
     * dikembalikan apa adanya (kompatibel nilai legacy plaintext).
     */
    public static function resolveValue(int $apiId, mixed $value): mixed
    {
        $target = self::targetFromMarker($value);
        if ($target === null) {
            return $value;
        }

        $provider = ApiProvider::query()->find($apiId);
        if ($provider === null) {
            return '';
        }

        return (string) ($provider->{$target} ?? '');
    }

    /**
     * Resolve semua marker pada map params dengan satu query provider.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function resolveParams(int $apiId, array $params): array
    {
        $provider = null;

        foreach ($params as $key => $value) {
            $target = self::targetFromMarker($value);
            if ($target === null) {
                continue;
            }

            $provider ??= ApiProvider::query()->find($apiId);
            $params[$key] = $provider === null ? '' : (string) ($provider->{$target} ?? '');
        }

        return $params;
    }
}
