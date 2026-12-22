<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Halaman admin Laporan Laba Rugi (port wuzzuser admin/profit-loss) memakai
 * skema legacy Flazpedia (`order_list`).
 *
 * Hanya admin level `owner`; level lain di-redirect ke /admin dengan flash
 * error. Hanya order berstatus `Success`/`success`/`completed` (case-insensitive)
 * yang dihitung. Pendapatan = SUM(price), modal = SUM(price - profit),
 * laba = SUM(profit), margin = laba / pendapatan * 100.
 */
class ProfitLossController extends Controller
{
    use AuthorizesAdminOwner;

    private const DATE_FORMAT = 'Y-m-d';

    public function index(Request $request): InertiaResponse|JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        [$start, $end] = $this->resolveRange($request);
        $report = $this->report($start, $end);

        if ($request->has('page')) {
            return response()->json([
                'status' => true,
                'data' => $report,
            ]);
        }

        return Inertia::render('admin/reports/ProfitLoss', [
            'report' => $report,
            'start' => $start,
            'end' => $end,
        ]);
    }

    public function export(Request $request): StreamedResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        [$start, $end] = $this->resolveRange($request);
        $report = $this->report($start, $end);

        return response()->streamDownload(function () use ($report): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            // BOM UTF-8 agar karakter Indonesia tampil benar di Excel.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'Tanggal',
                'Jumlah Pesanan',
                'Pendapatan',
                'Modal',
                'Laba',
                'Margin (%)',
            ]);

            foreach ($report['per_day'] as $row) {
                fputcsv($handle, [
                    $row['date'],
                    (string) $row['orders'],
                    $this->formatNumber($row['revenue']),
                    $this->formatNumber($row['modal']),
                    $this->formatNumber($row['profit']),
                    $this->formatNumber($row['margin']),
                ]);
            }

            fputcsv($handle, [
                'TOTAL',
                (string) $report['summary']['transactions'],
                $this->formatNumber($report['summary']['revenue']),
                $this->formatNumber($report['summary']['modal']),
                $this->formatNumber($report['summary']['profit']),
                $this->formatNumber($report['summary']['margin']),
            ]);

            fclose($handle);
        }, 'profit-loss-'.date('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Resolve filter tanggal: utamakan `filter[created_at][start|end]`, alias
     * query `start`/`end`. Invalid/kosong = null.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveRange(Request $request): array
    {
        $start = $this->parseDate($request->input('filter.created_at.start'));
        if ($start === null) {
            $start = $this->parseDate($request->query('start'));
        }

        $end = $this->parseDate($request->input('filter.created_at.end'));
        if ($end === null) {
            $end = $this->parseDate($request->query('end'));
        }

        if ($start !== null && $end !== null) {
            if ($start > $end) {
                [$start, $end] = [$end, $start];
            }

            return [$start, $end];
        }

        if ($start !== null) {
            return [$start, null];
        }

        // Hanya end valid: diabaikan (perilaku wuzzuser).
        return [null, null];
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

    /**
     * @return array{summary: array{revenue: float, modal: float, profit: float, margin: float, transactions: int}, per_day: list<array{date: string, orders: int, revenue: float, modal: float, profit: float, margin: float}>}
     */
    private function report(?string $start, ?string $end): array
    {
        $perDay = $this->reportBaseQuery($start, $end)
            ->selectRaw('DATE(created_at) AS date')
            ->selectRaw('COUNT(*) AS orders')
            ->selectRaw('COALESCE(SUM(price), 0) AS revenue')
            ->selectRaw('COALESCE(SUM(price - profit), 0) AS modal')
            ->selectRaw('COALESCE(SUM(profit), 0) AS profit')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get()
            ->map(function ($row): array {
                $revenue = round((float) $row->revenue, 2);
                $profit = round((float) $row->profit, 2);

                return [
                    'date' => substr((string) $row->date, 0, 10),
                    'orders' => (int) $row->orders,
                    'revenue' => $revenue,
                    'modal' => round((float) $row->modal, 2),
                    'profit' => $profit,
                    'margin' => $revenue > 0 ? round($profit / $revenue * 100, 2) : 0.0,
                ];
            })
            ->values()
            ->all();

        // Summary dihitung dari agregat global (bukan penjumlahan per_day yang
        // sudah dibulatkan) agar tidak ada selisih pembulatan pada data besar.
        $totals = $this->reportBaseQuery($start, $end)
            ->selectRaw('COUNT(*) AS transactions')
            ->selectRaw('COALESCE(SUM(price), 0) AS revenue')
            ->selectRaw('COALESCE(SUM(price - profit), 0) AS modal')
            ->selectRaw('COALESCE(SUM(profit), 0) AS profit')
            ->first();

        $revenue = round((float) ($totals->revenue ?? 0), 2);
        $profit = round((float) ($totals->profit ?? 0), 2);

        return [
            'summary' => [
                'revenue' => $revenue,
                'modal' => round((float) ($totals->modal ?? 0), 2),
                'profit' => $profit,
                'margin' => $revenue > 0 ? round($profit / $revenue * 100, 2) : 0.0,
                'transactions' => (int) ($totals->transactions ?? 0),
            ],
            'per_day' => $perDay,
        ];
    }

    /**
     * Query dasar laporan: order berstatus sukses/selesai + filter tanggal
     * yang identik untuk summary dan per_day.
     */
    private function reportBaseQuery(?string $start, ?string $end): Builder
    {
        $query = DB::table('order_list')
            ->whereRaw("LOWER(TRIM(status)) IN ('success', 'completed')");

        if ($start !== null && $end !== null) {
            $query->whereDate('created_at', '>=', $start)
                ->whereDate('created_at', '<=', $end);
        } elseif ($start !== null) {
            $query->whereDate('created_at', '=', $start);
        }

        return $query;
    }

    /**
     * Format angka untuk CSV (tanpa pemisah ribuan agar dapat diolah Excel).
     */
    private function formatNumber(float|int|string|null $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
