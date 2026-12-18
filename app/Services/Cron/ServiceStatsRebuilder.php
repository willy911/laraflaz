<?php

namespace App\Services\Cron;

use App\Models\OrderList;
use App\Models\Service;
use App\Models\ServiceStatsCache;
use App\Models\ServiceStatsMeta;
use Illuminate\Support\Facades\DB;

/**
 * Rekalkulasi cache statistik layanan per service_id, port dari
 * Stats::rebuild_service_cache() + get_meta/set_meta CI.
 *
 * Tabel service_stats_cache / service_stats_meta sudah ada di skema
 * (model ServiceStatsCache/ServiceStatsMeta siap), jadi tidak ada
 * CREATE TABLE seperti CI; upsert menggantikan pola exists?update:insert.
 *
 * Per status dihitung dalam SATU query agregasi (SUM CASE) alih-alih
 * 7x count_all_results CI — hasil identik, jauh lebih murah untuk
 * batch 200 service per run refresh/backfill. Daftar status & aturan
 * 'In Progress' dipertahankan persis dari CI (MySQL collation default
 * case-insensitive, sama dengan CI).
 */
class ServiceStatsRebuilder
{
    /** @var list<string> */
    private const STATUSES = ['Pending', 'In Progress', 'Processing', 'Success', 'Partial', 'Error'];

    public function getMeta(string $key, ?string $default = null): ?string
    {
        $value = ServiceStatsMeta::query()->where('meta_key', $key)->value('meta_value');

        return $value === null ? $default : (string) $value;
    }

    public function setMeta(string $key, string $value): void
    {
        $now = now()->format('Y-m-d H:i:s');

        ServiceStatsMeta::query()->updateOrCreate(
            ['meta_key' => $key],
            ['meta_value' => $value, 'updated_at' => $now]
        );
    }

    /**
     * Hitung ulang satu service; false bila service tidak ada (ala CI).
     */
    public function rebuild(int $serviceId): bool
    {
        $service = Service::query()->find($serviceId);

        if (! $service) {
            return false;
        }

        $serviceTime = isset($service->time) ? (string) $service->time : '-';

        // Rata-rata 10 order Success terakhir (TIMESTAMPDIFF ala CI).
        $avgRows = OrderList::query()
            ->select(DB::raw('TIMESTAMPDIFF(SECOND, created_at, updated_at) AS average'))
            ->where('service_id', $serviceId)
            ->where('status', 'Success')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $avgSeconds = 0;
        if ($avgRows->isNotEmpty()) {
            $totalSeconds = 0;
            $totalRows = 0;
            foreach ($avgRows as $row) {
                if (is_numeric($row->average)) {
                    $totalSeconds += (int) $row->average;
                    $totalRows++;
                }
            }
            if ($totalRows > 0) {
                $avgSeconds = (int) round($totalSeconds / $totalRows);
            }
        }

        $avgText = $avgSeconds > 0 ? $this->formatTime($avgSeconds) : $serviceTime;

        $agg = OrderList::query()
            ->selectRaw(
                'COUNT(*) AS total_orders, '
                .'SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS c_pending, '
                .'SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS c_in_progress, '
                .'SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS c_processing, '
                .'SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS c_success, '
                .'SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS c_partial, '
                .'SUM(CASE WHEN `status` = ? THEN 1 ELSE 0 END) AS c_error',
                self::STATUSES
            )
            ->where('service_id', $serviceId)
            ->first();

        $recentRows = OrderList::query()
            ->select(['id', 'quantity', 'created_at', 'updated_at'])
            ->where('service_id', $serviceId)
            ->where('status', 'Success')
            ->orderByDesc('updated_at')
            ->limit(3)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'quantity' => $row->quantity,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])
            ->values()
            ->all();

        $payload = [
            'service_id' => $serviceId,
            'average_time_text' => $avgText,
            'total_orders' => (int) ($agg->total_orders ?? 0),
            'pending_count' => (int) ($agg->c_pending ?? 0),
            'in_progress_count' => (int) ($agg->c_in_progress ?? 0),
            'processing_count' => (int) ($agg->c_processing ?? 0),
            'success_count' => (int) ($agg->c_success ?? 0),
            'partial_count' => (int) ($agg->c_partial ?? 0),
            'error_count' => (int) ($agg->c_error ?? 0),
            'recent_success_json' => json_encode($recentRows),
            'updated_at' => now()->format('Y-m-d H:i:s'),
        ];

        ServiceStatsCache::query()->updateOrCreate(
            ['service_id' => $serviceId],
            $payload
        );

        return true;
    }

    /**
     * Port persis formatTime() codew_helper.php (termasuk aturan
     * 'detik' hanya bila seconds <= 60).
     */
    public function formatTime(int $seconds): string
    {
        $timeUnits = [
            'tahun' => floor($seconds / (365 * 24 * 60 * 60)),
            'bulan' => floor(($seconds % (365 * 24 * 60 * 60)) / (30 * 24 * 60 * 60)),
            'hari' => floor(($seconds % (30 * 24 * 60 * 60)) / (24 * 60 * 60)),
            'jam' => floor(($seconds % (24 * 60 * 60)) / (60 * 60)),
            'menit' => floor(($seconds % (60 * 60)) / 60),
            'detik' => $seconds % 60,
        ];

        $resultArray = [];
        foreach ($timeUnits as $unit => $value) {
            if ($value > 0) {
                if ($unit !== 'detik' || ($unit === 'detik' && $seconds <= 60)) {
                    $resultArray[] = "$value $unit";
                }
            }
        }

        return implode(', ', $resultArray);
    }
}
