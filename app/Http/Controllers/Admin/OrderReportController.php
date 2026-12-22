<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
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
    use AuthorizesAdminOwner;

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
     * Laporan Pesanan gaya wuzzuser (ringkasan per status + tabel transaksi
     * maks. 500 terbaru). Tanpa filter tanggal berarti seluruh waktu.
     */
    public function report(Request $request)
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        [$from, $to] = $this->resolveReportRange($request);

        $base = DB::table('order_list');

        if ($from !== null && $to !== null) {
            $rangeStart = $from.' 00:00:00';
            $rangeEndExclusive = Carbon::createFromFormat('!'.self::DATE_FORMAT, $to)
                ->addDay()
                ->format(self::DATE_FORMAT).' 00:00:00';

            $base->where('order_list.created_at', '>=', $rangeStart)
                ->where('order_list.created_at', '<', $rangeEndExclusive);
        } elseif ($from !== null) {
            $rangeStart = $from.' 00:00:00';
            $rangeEndExclusive = Carbon::createFromFormat('!'.self::DATE_FORMAT, $from)
                ->addDay()
                ->format(self::DATE_FORMAT).' 00:00:00';

            $base->where('order_list.created_at', '>=', $rangeStart)
                ->where('order_list.created_at', '<', $rangeEndExclusive);
        }

        $summaryRows = (clone $base)
            ->selectRaw('LOWER(TRIM(status)) AS status_key')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('COALESCE(SUM(price), 0) AS price')
            ->selectRaw('COALESCE(SUM(profit), 0) AS profit')
            ->groupByRaw('LOWER(TRIM(status))')
            ->get();

        $totals = [
            'total' => ['count' => 0, 'price' => 0.0],
            'pending' => ['count' => 0, 'price' => 0.0],
            'processing' => ['count' => 0, 'price' => 0.0],
            'completed' => ['count' => 0, 'price' => 0.0, 'profit' => 0.0],
            'failed' => ['count' => 0, 'price' => 0.0],
        ];

        foreach ($summaryRows as $row) {
            $count = (int) ($row->total ?? 0);
            $price = (float) ($row->price ?? 0);
            $profit = (float) ($row->profit ?? 0);
            $statusKey = strtolower(trim((string) ($row->status_key ?? '')));

            $totals['total']['count'] += $count;
            $totals['total']['price'] += $price;

            if ($statusKey === 'pending') {
                $totals['pending']['count'] += $count;
                $totals['pending']['price'] += $price;
            } elseif (in_array($statusKey, ['processing', 'in_progress', 'in progress'], true)) {
                $totals['processing']['count'] += $count;
                $totals['processing']['price'] += $price;
            } elseif (in_array($statusKey, ['success', 'completed'], true)) {
                $totals['completed']['count'] += $count;
                $totals['completed']['price'] += $price;
                $totals['completed']['profit'] += $profit;
            } elseif (in_array($statusKey, ['partial', 'error'], true)) {
                $totals['failed']['count'] += $count;
                $totals['failed']['price'] += $price;
            }
        }

        $report = [
            'total' => [
                'total' => $totals['total']['count'],
                'price' => round($totals['total']['price'], 2),
            ],
            'pending' => [
                'total' => $totals['pending']['count'],
                'price' => round($totals['pending']['price'], 2),
            ],
            'processing' => [
                'total' => $totals['processing']['count'],
                'price' => round($totals['processing']['price'], 2),
            ],
            'completed' => [
                'total' => $totals['completed']['count'],
                'price' => round($totals['completed']['price'], 2),
                'profit' => round($totals['completed']['profit'], 2),
            ],
            'failed' => [
                'total' => $totals['failed']['count'],
                'price' => round($totals['failed']['price'], 2),
            ],
        ];

        $rows = (clone $base)
            ->leftJoin('user as u', 'u.id', '=', 'order_list.user_id')
            ->leftJoin('service as s', 's.id', '=', 'order_list.service_id')
            ->orderByDesc('order_list.created_at')
            ->orderByDesc('order_list.id')
            ->limit(500)
            ->get([
                'order_list.id',
                'order_list.created_at',
                'order_list.user_id',
                'u.username',
                'order_list.service_id',
                'order_list.service',
                's.name as service_name',
                'order_list.target',
                'order_list.quantity',
                'order_list.price',
                'order_list.profit',
                'order_list.status',
            ])
            ->map(function ($row) {
                $serviceName = $row->service_name;

                if ($serviceName === null || $serviceName === '') {
                    $serviceName = $row->service;
                }

                return [
                    'id' => (int) $row->id,
                    'created_at' => (string) $row->created_at,
                    'user' => [
                        'id' => $row->user_id !== null ? (int) $row->user_id : null,
                        'username' => $row->username,
                    ],
                    'service_id' => $row->service_id !== null ? (int) $row->service_id : null,
                    'service_name' => $serviceName,
                    'target' => (string) ($row->target ?? ''),
                    'quantity' => (float) $row->quantity,
                    'price' => round((float) $row->price, 2),
                    'profit' => round((float) $row->profit, 2),
                    'status' => (string) $row->status,
                ];
            })
            ->values()
            ->all();

        $wantsJson = $request->has('page')
            || ($request->expectsJson() && ! $request->header('X-Inertia'));

        if ($wantsJson) {
            return response()->json([
                'status' => true,
                'report' => $report,
                'data' => $rows,
            ]);
        }

        return Inertia::render('admin/reports/OrdersReport', [
            'report' => $report,
            'rows' => $rows,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Rentang tanggal laporan gaya wuzzuser: `from`/`to` (alias `start`/`end`).
     * Keduanya valid -> rentang inklusif (swap bila terbalik); hanya `from`
     * valid -> satu hari penuh; hanya `to` valid -> diabaikan; tanpa filter
     * -> semua waktu.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveReportRange(Request $request): array
    {
        $from = $this->parseDate($request->query('from'))
            ?? $this->parseDate($request->query('start'));
        $to = $this->parseDate($request->query('to'))
            ?? $this->parseDate($request->query('end'));

        if ($from !== null && $to !== null) {
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }

            return [$from, $to];
        }

        if ($from !== null) {
            return [$from, null];
        }

        return [null, null];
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
