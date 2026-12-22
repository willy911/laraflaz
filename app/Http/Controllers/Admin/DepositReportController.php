<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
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
    use AuthorizesAdminOwner;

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
     * Laporan deposit gaya wuzzuser: ringkasan per status + maks. 500
     * transaksi terbaru. Filter tanggal `from`/`to` (alias `start`/`end`),
     * tanpa filter = semua waktu. Hanya admin level owner yang boleh.
     */
    public function report(Request $request): InertiaResponse|JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $from = $this->parseDate($request->query('from')) ?? $this->parseDate($request->query('start'));
        $to = $this->parseDate($request->query('to')) ?? $this->parseDate($request->query('end'));

        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        // Filter akhir tanggal saja diabaikan (mengikuti laporan wuzzuser).
        if ($from === null) {
            $to = null;
        }

        $baseQuery = DB::table('deposit');

        if ($from !== null) {
            $endDate = $to ?? $from;
            $endExclusive = Carbon::createFromFormat('!'.self::DATE_FORMAT, $endDate)
                ->addDay()
                ->format(self::DATE_FORMAT).' 00:00:00';

            $baseQuery->where('deposit.created_at', '>=', $from.' 00:00:00')
                ->where('deposit.created_at', '<', $endExclusive);
        }

        $summary = (clone $baseQuery)
            ->selectRaw('COUNT(*) AS total_count')
            ->selectRaw('COALESCE(SUM(amount), 0) AS total_amount')
            ->selectRaw("COUNT(CASE WHEN LOWER(TRIM(status)) = 'pending' THEN 1 END) AS pending_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN LOWER(TRIM(status)) = 'pending' THEN amount ELSE 0 END), 0) AS pending_amount")
            ->selectRaw("COUNT(CASE WHEN LOWER(TRIM(status)) = 'success' THEN 1 END) AS success_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN LOWER(TRIM(status)) = 'success' THEN amount ELSE 0 END), 0) AS success_amount")
            ->selectRaw("COUNT(CASE WHEN LOWER(TRIM(status)) IN ('expired', 'canceled', 'cancelled') THEN 1 END) AS failed_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN LOWER(TRIM(status)) IN ('expired', 'canceled', 'cancelled') THEN amount ELSE 0 END), 0) AS failed_amount")
            ->first();

        $report = [
            'total' => [
                'total' => (int) ($summary->total_count ?? 0),
                'amount' => round((float) ($summary->total_amount ?? 0), 2),
            ],
            'pending' => [
                'total' => (int) ($summary->pending_count ?? 0),
                'amount' => round((float) ($summary->pending_amount ?? 0), 2),
            ],
            'success' => [
                'total' => (int) ($summary->success_count ?? 0),
                'amount' => round((float) ($summary->success_amount ?? 0), 2),
            ],
            'failed' => [
                'total' => (int) ($summary->failed_count ?? 0),
                'amount' => round((float) ($summary->failed_amount ?? 0), 2),
            ],
        ];

        $rows = (clone $baseQuery)
            ->leftJoin('user as u', 'u.id', '=', 'deposit.user_id')
            ->leftJoin('deposit_method as m', 'm.id', '=', 'deposit.deposit_method_id')
            ->orderByDesc('deposit.created_at')
            ->orderByDesc('deposit.id')
            ->limit(500)
            ->get([
                'deposit.id',
                'deposit.user_id',
                'u.username',
                'm.name as payment_method_name',
                'deposit.amount',
                'deposit.status',
                'deposit.created_at',
            ])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'created_at' => (string) $row->created_at,
                'user' => [
                    'id' => (int) $row->user_id,
                    'username' => $row->username ?? null,
                ],
                'payment_method_name' => $row->payment_method_name ?? null,
                'amount' => round((float) $row->amount, 2),
                'status' => (string) $row->status,
            ])
            ->values()
            ->all();

        $isInertia = (bool) $request->header('X-Inertia');

        if ($request->has('page') || ($request->expectsJson() && ! $isInertia)) {
            return response()->json([
                'status' => true,
                'report' => $report,
                'data' => $rows,
            ]);
        }

        return Inertia::render('admin/reports/DepositsReport', [
            'report' => $report,
            'rows' => $rows,
            'from' => $from,
            'to' => $to,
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
