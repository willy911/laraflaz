<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Halaman admin Laporan Deposit (padanan CI admin/Deposit::report).
 *
 * Tidak ada guard level owner (mengikuti laporan deposit legacy). Rentang
 * tanggal `start`-`end` default awal s.d. akhir bulan berjalan. Agregat
 * mengikuti legacy: success/canceled = SUM/COUNT amount per status, chart
 * berisi jumlah deposit per tanggal untuk all/pending/success/canceled.
 */
class DepositReportController extends Controller
{
    private const DATE_FORMAT = 'Y-m-d';

    /**
     * Pemetaan status (lowercase) ke field chart, mengikuti laporan CI.
     *
     * @var array<string, string>
     */
    private const STATUS_BUCKETS = [
        'pending' => 'pending',
        'success' => 'success',
        'canceled' => 'canceled',
    ];

    public function index(Request $request): InertiaResponse
    {
        [$start, $end] = $this->resolveRange($request);

        $rangeStart = $start.' 00:00:00';
        $rangeEndExclusive = Carbon::createFromFormat('!'.self::DATE_FORMAT, $end)
            ->addDay()
            ->format(self::DATE_FORMAT).' 00:00:00';

        $totals = DB::table('deposit')
            ->where('created_at', '>=', $rangeStart)
            ->where('created_at', '<', $rangeEndExclusive)
            ->selectRaw("COALESCE(SUM(CASE WHEN LOWER(status) = 'success' THEN amount END), 0) AS success_rupiah")
            ->selectRaw("COUNT(CASE WHEN LOWER(status) = 'success' THEN amount END) AS success_total")
            ->selectRaw("COALESCE(SUM(CASE WHEN LOWER(status) = 'canceled' THEN amount END), 0) AS canceled_rupiah")
            ->selectRaw("COUNT(CASE WHEN LOWER(status) = 'canceled' THEN amount END) AS canceled_total")
            ->first();

        $widget = [
            'success' => [
                'rupiah' => (float) ($totals->success_rupiah ?? 0),
                'total' => (int) ($totals->success_total ?? 0),
            ],
            'canceled' => [
                'rupiah' => (float) ($totals->canceled_rupiah ?? 0),
                'total' => (int) ($totals->canceled_total ?? 0),
            ],
        ];

        $grouped = DB::table('deposit')
            ->where('created_at', '>=', $rangeStart)
            ->where('created_at', '<', $rangeEndExclusive)
            ->selectRaw('DATE(created_at) AS day')
            ->selectRaw('LOWER(status) AS status_key')
            ->selectRaw('COUNT(*) AS total')
            ->groupByRaw('DATE(created_at), LOWER(status)')
            ->get();

        $buckets = [];
        foreach ($grouped as $row) {
            $day = substr((string) ($row->day ?? ''), 0, 10);

            if ($day === '') {
                continue;
            }

            $bucket = $buckets[$day] ?? [
                'all' => 0,
                'pending' => 0,
                'success' => 0,
                'canceled' => 0,
            ];

            $count = (int) ($row->total ?? 0);
            $bucket['all'] += $count;

            $statusKey = strtolower(trim((string) ($row->status_key ?? '')));

            if (isset(self::STATUS_BUCKETS[$statusKey])) {
                $bucket[self::STATUS_BUCKETS[$statusKey]] += $count;
            }

            $buckets[$day] = $bucket;
        }

        $chart = [];
        $cursor = Carbon::createFromFormat('!'.self::DATE_FORMAT, $start);
        $last = Carbon::createFromFormat('!'.self::DATE_FORMAT, $end);

        while ($cursor->lte($last)) {
            $date = $cursor->format(self::DATE_FORMAT);
            $row = $buckets[$date] ?? [
                'all' => 0,
                'pending' => 0,
                'success' => 0,
                'canceled' => 0,
            ];

            $chart[] = [
                'date' => $date,
                'all' => (int) $row['all'],
                'pending' => (int) $row['pending'],
                'success' => (int) $row['success'],
                'canceled' => (int) $row['canceled'],
            ];

            $cursor->addDay();
        }

        return Inertia::render('admin/reports/DepositReport', [
            'widget' => $widget,
            'chart' => $chart,
            'start' => $start,
            'end' => $end,
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveRange(Request $request): array
    {
        $start = $this->parseDate($request->query('start'));
        $end = $this->parseDate($request->query('end'));

        if ($start === null || $end === null) {
            return [now()->format('Y-m-01'), now()->format('Y-m-t')];
        }

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        return [$start, $end];
    }

    private function parseDate(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!'.self::DATE_FORMAT, $value);
        } catch (\Throwable) {
            return null;
        }

        return $date->format(self::DATE_FORMAT) === $value ? $value : null;
    }
}
