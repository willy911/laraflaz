<?php

namespace App\Support;

/**
 * Port helper CI get_service_average(): pilih `average_time_text` dari
 * service_stats_cache bila terisi, fallback ke kolom `service.time`.
 */
final class ServiceAverage
{
    public static function resolve(mixed $cachedAverage, mixed $serviceTime): string
    {
        if (is_scalar($cachedAverage)) {
            $average = trim((string) $cachedAverage);

            if ($average !== '') {
                return $average;
            }
        }

        if (is_scalar($serviceTime)) {
            return (string) $serviceTime;
        }

        return '';
    }
}
