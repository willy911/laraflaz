<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Halaman admin Laporan Pesanan (padanan CI admin/Order::report).
 *
 * Hanya admin level `owner`; level lain di-redirect ke /admin dengan flash
 * error seperti HallOfFameController. Rentang tanggal `start`-`end` default
 * awal s.d. akhir bulan berjalan. Agregat mengikuti legacy: gross =
 * SUM/COUNT price, net = SUM/COUNT profit untuk seluruh order dalam rentang,
 * dan chart berisi jumlah order per tanggal untuk tiap status.
 */
class OrderReportController extends Controller
{
    private const DATE_FORMAT = 'Y-m-d';

    /**
     * Pemetaan status (lowercase) ke field chart, mengikuti laporan CI.
     *
     * @var array<string, string>
     */
    private const STATUS_BUCKETS = [
        'pending' => 'pending',
        'in progress' => 'progress',
        'processing' => 'processing',
        'success' => 'success',
        'error' => 'error',
        'partial' => 'partial',
    ];

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        $admin = $request->user('admin') ?? Auth::guard('admin')->user();

        if ($admin?->level !== 'owner') {
            return redirect('/admin')
                ->with('responseError', 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.');
        }

        [$start, $end] = $this->resolveRange($request);

        $rangeStart = $start.' 00:00:00';
        $rangeEndExclusive = Carbon::createFromFormat('!'.self::DATE_FORMAT, $end)
            ->addDay()
            ->format(self::DATE_FORMAT).' 00:00:00';

        $totals = DB::table('order_list')
            ->where('created_at', '>=', $rangeStart)
            ->where('created_at', '<', $rangeEndExclusive)
            ->selectRaw('COALESCE(SUM(price), 0) AS gross_rupiah')
            ->selectRaw('COUNT(price) AS gross_total')
            ->selectRaw('COALESCE(SUM(profit), 0) AS net_rupiah')
            ->selectRaw('COUNT(profit) AS net_total')
            ->first();

        $widget = [
            'gross' => [
                'rupiah' => (float) ($totals->gross_rupiah ?? 0),
                'total' => (int) ($totals->gross_total ?? 0),
            ],
            'net' => [
                'rupiah' => (float) ($totals->net_rupiah ?? 0),
                'total' => (int) ($totals->net_total ?? 0),
            ],
        ];

        $grouped = DB::table('order_list')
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
                'progress' => 0,
                'processing' => 0,
                'success' => 0,
                'error' => 0,
                'partial' => 0,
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
                'progress' => 0,
                'processing' => 0,
                'success' => 0,
                'error' => 0,
                'partial' => 0,
            ];

            $chart[] = [
                'date' => $date,
                'all' => (int) $row['all'],
                'pending' => (int) $row['pending'],
                'progress' => (int) $row['progress'],
                'processing' => (int) $row['processing'],
                'success' => (int) $row['success'],
                'error' => (int) $row['error'],
                'partial' => (int) $row['partial'],
            ];

            $cursor->addDay();
        }

        return Inertia::render('admin/reports/OrderReport', [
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
