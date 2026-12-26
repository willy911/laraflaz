<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Support\LegacyText;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Porting endpoint publik CI `/analytics-data` (Monitor Layanan: Cepat, Baru, Lambat).
 *
 * Menyesuaikan skema legacy flazpedia: tabel `order_list`, `service` (tanpa
 * `deleted_at`), dan `service_log` (`update_type = 'NEW SERVICE'`). Status
 * order legacy dicocokkan case-insensitive via LOWER(TRIM(status)).
 */
class AnalyticsController extends Controller
{
    private const WINDOW_DAYS = 14;

    private const FAST_THRESHOLD = 7200;

    private const SLOW_THRESHOLD = 86400;

    /** @var list<string> */
    private const SUCCESS_STATUSES = ['success', 'completed'];

    /** @var list<string> */
    private const FAILED_STATUSES = ['partial', 'error', 'canceled', 'cancelled'];

    /** @var list<string> */
    private const PROCESS_STATUSES = ['pending', 'processing', 'in_progress', 'in progress'];

    public function index(): Response
    {
        $windowDays = self::WINDOW_DAYS;
        $since = now()->subDays($windowDays)->format('Y-m-d H:i:s');

        $dataFast = $this->serviceRows($since, self::FAST_THRESHOLD, '<=', 'ASC');
        $dataSlow = $this->serviceRows($since, self::SLOW_THRESHOLD, '>=', 'DESC');
        $dataNew = $this->newServiceRows($since);

        return response()->view('analytics-data', compact('windowDays', 'dataFast', 'dataSlow', 'dataNew'));
    }

    /**
     * Baris layanan untuk seksi Cepat/Lambat, dihitung dari order sukses
     * (avg_seconds) dalam window, dengan total order semua status valid.
     *
     * @return list<array<string, mixed>>
     */
    private function serviceRows(string $since, int $threshold, string $operator, string $order): array
    {
        // Operator/arah urut berasal dari konstanta internal, tidak dari input.
        $operator = $operator === '>=' ? '>=' : '<=';
        $order = $order === 'DESC' ? 'DESC' : 'ASC';

        $successPlaceholders = $this->placeholders(self::SUCCESS_STATUSES);
        $failedPlaceholders = $this->placeholders(self::FAILED_STATUSES);
        $processPlaceholders = $this->placeholders(self::PROCESS_STATUSES);
        $validStatuses = array_merge(self::SUCCESS_STATUSES, self::FAILED_STATUSES, self::PROCESS_STATUSES);
        $validPlaceholders = $this->placeholders($validStatuses);

        $sql = "
            SELECT
                o.service_id,
                s.name,
                AVG(CASE
                    WHEN LOWER(TRIM(o.status)) IN ({$successPlaceholders})
                        AND o.updated_at >= o.created_at
                    THEN TIMESTAMPDIFF(SECOND, o.created_at, o.updated_at)
                END) AS avg_seconds,
                COUNT(*) AS total_orders,
                SUM(CASE WHEN LOWER(TRIM(o.status)) IN ({$successPlaceholders}) THEN 1 ELSE 0 END) AS cnt_success,
                SUM(CASE WHEN LOWER(TRIM(o.status)) IN ({$failedPlaceholders}) THEN 1 ELSE 0 END) AS cnt_failed,
                SUM(CASE WHEN LOWER(TRIM(o.status)) IN ({$processPlaceholders}) THEN 1 ELSE 0 END) AS cnt_process
            FROM order_list o
            JOIN service s ON s.id = o.service_id
            WHERE LOWER(TRIM(o.status)) IN ({$validPlaceholders})
                AND o.created_at >= ?
                AND s.status = 1
            GROUP BY o.service_id, s.name
            HAVING avg_seconds {$operator} ? AND COUNT(*) >= 1
            ORDER BY avg_seconds {$order}
        ";

        $bindings = array_merge(
            self::SUCCESS_STATUSES,
            self::SUCCESS_STATUSES,
            self::FAILED_STATUSES,
            self::PROCESS_STATUSES,
            $validStatuses,
            [$since, $threshold]
        );

        $rows = [];

        foreach (DB::select($sql, $bindings) as $row) {
            $avgSeconds = (float) $row->avg_seconds;

            $rows[] = [
                'service_id' => (int) $row->service_id,
                'name' => (string) LegacyText::repairName((string) $row->name),
                'stats' => $this->buildStats(
                    $row->total_orders,
                    $row->cnt_success,
                    $row->cnt_failed,
                    $row->cnt_process
                ),
                'avg_seconds' => $avgSeconds,
                'fmt_time' => $this->formatDuration($avgSeconds),
            ];
        }

        return $rows;
    }

    /**
     * Baris layanan baru dari `service_log` bertipe NEW SERVICE dalam window,
     * dilengkapi statistik order 14 hari per layanan.
     *
     * @return list<array<string, mixed>>
     */
    private function newServiceRows(string $since): array
    {
        $newRows = DB::select(
            "
                SELECT
                    su.service_id,
                    s.name,
                    MAX(su.updated_at) AS added_date
                FROM service_log su
                JOIN service s ON s.id = su.service_id
                WHERE su.update_type = 'NEW SERVICE'
                    AND su.updated_at >= ?
                    AND s.status = 1
                GROUP BY su.service_id, s.name
                ORDER BY added_date DESC
            ",
            [$since]
        );

        if ($newRows === []) {
            return [];
        }

        $serviceIds = array_values(array_unique(array_map(
            static fn (object $row): int => (int) $row->service_id,
            $newRows
        )));

        $statsMap = $this->orderStatsByService($serviceIds, $since);
        $rows = [];

        foreach ($newRows as $row) {
            $serviceId = (int) $row->service_id;
            $stats = $statsMap[$serviceId] ?? [
                'total' => 0,
                'success' => 0,
                'failed' => 0,
                'process' => 0,
            ];

            $rows[] = [
                'service_id' => $serviceId,
                'name' => (string) LegacyText::repairName((string) $row->name),
                'stats' => $this->buildStats(
                    $stats['total'],
                    $stats['success'],
                    $stats['failed'],
                    $stats['process']
                ),
                'fmt_date' => Carbon::parse((string) $row->added_date)->format('d M'),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<int>  $serviceIds
     * @return array<int, array{total: int, success: int, failed: int, process: int}>
     */
    private function orderStatsByService(array $serviceIds, string $since): array
    {
        $successPlaceholders = $this->placeholders(self::SUCCESS_STATUSES);
        $failedPlaceholders = $this->placeholders(self::FAILED_STATUSES);
        $processPlaceholders = $this->placeholders(self::PROCESS_STATUSES);
        $validStatuses = array_merge(self::SUCCESS_STATUSES, self::FAILED_STATUSES, self::PROCESS_STATUSES);
        $validPlaceholders = $this->placeholders($validStatuses);
        $idPlaceholders = implode(',', array_fill(0, count($serviceIds), '?'));

        $sql = "
            SELECT
                o.service_id,
                COUNT(*) AS total,
                SUM(CASE WHEN LOWER(TRIM(o.status)) IN ({$successPlaceholders}) THEN 1 ELSE 0 END) AS success,
                SUM(CASE WHEN LOWER(TRIM(o.status)) IN ({$failedPlaceholders}) THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN LOWER(TRIM(o.status)) IN ({$processPlaceholders}) THEN 1 ELSE 0 END) AS process
            FROM order_list o
            WHERE o.service_id IN ({$idPlaceholders})
                AND o.created_at >= ?
                AND LOWER(TRIM(o.status)) IN ({$validPlaceholders})
            GROUP BY o.service_id
        ";

        $bindings = array_merge(
            self::SUCCESS_STATUSES,
            self::FAILED_STATUSES,
            self::PROCESS_STATUSES,
            $serviceIds,
            [$since],
            $validStatuses
        );

        $statsMap = [];

        foreach (DB::select($sql, $bindings) as $row) {
            $statsMap[(int) $row->service_id] = [
                'total' => (int) $row->total,
                'success' => (int) $row->success,
                'failed' => (int) $row->failed,
                'process' => (int) $row->process,
            ];
        }

        return $statsMap;
    }

    /**
     * @return array{total: int, success: int, failed: int, process: int, rate: float}
     */
    private function buildStats(mixed $total, mixed $success, mixed $failed, mixed $process): array
    {
        $total = (int) $total;
        $success = (int) $success;

        return [
            'total' => $total,
            'success' => $success,
            'failed' => (int) $failed,
            'process' => (int) $process,
            'rate' => $total > 0 ? round(($success / $total) * 100, 1) : 0.0,
        ];
    }

    /**
     * Format durasi gaya CI: `Xh Yj Zm` (hari/jam/menit), `<1m` bila < 1 menit.
     */
    private function formatDuration(float $seconds): string
    {
        $seconds = (int) floor($seconds);
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        $parts = [];

        if ($days > 0) {
            $parts[] = $days.'h';
        }

        if ($hours > 0) {
            $parts[] = $hours.'j';
        }

        if ($minutes > 0) {
            $parts[] = $minutes.'m';
        }

        return $parts === [] ? '<1m' : implode(' ', $parts);
    }

    /**
     * @param  list<string>  $values
     */
    private function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
