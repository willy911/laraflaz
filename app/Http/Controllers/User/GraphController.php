<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Porting data grafik CI `Order::graph()` dan `Deposit::graph()`.
 *
 * CI me-render halaman server-side (`public/order/graph`,
 * `public/deposit/graph`) dengan dua blok data:
 * - `chart`: seri per hari `[{date, count}]` untuk setiap hari dalam
 *   rentang (hari tanpa data = 0), label sumbu-x memakai `Lib::format_chart`.
 * - `widget`: ringkasan per status `{rupiah, total}` dalam rentang
 *   (order: pending/processing/success/error/partial atas `SUM(price)`;
 *   deposit: success/canceled atas `SUM(amount)`).
 *
 * Di Laravel blok data yang sama dikembalikan sebagai JSON (kontrak unit
 * ini); halaman grafiknya sendiri bukan bagian tugas ini.
 *
 * Rentang mengikuti CI: bila `start_date` dan `end_date` keduanya terisi
 * dan valid, rentang itu dipakai; selain itu awal bulan berjalan sampai
 * hari ini. Deviasi sadar: rentang tak valid/terbalik jatuh ke rentang
 * default, bukan menghasilkan seri kosong/error seperti CI lama.
 *
 * Agregasi dilakukan di SQL (`GROUP BY DATE(created_at)` dan
 * `GROUP BY status`) — bukan query per hari/per status seperti CI lama.
 * Semua query difilter `user_id` user login; tanpa user login hasil
 * berupa nol semua (tidak ada data orang lain yang bocor). Penegakan
 * auth adalah tugas wiring route.
 */
class GraphController extends Controller
{
    /** @var array<string, string> Potongan `Lib::format_chart` (label sumbu-x CI). */
    private const CHART_MONTHS = [
        '01' => 'Jan',
        '02' => 'Feb',
        '03' => 'Mar',
        '04' => 'Apr',
        '05' => 'Mei',
        '06' => 'Jun',
        '07' => 'Jul',
        '08' => 'Aug',
        '09' => 'Sept',
        '10' => 'Okt',
        '11' => 'Nov',
        '12' => 'Des',
    ];

    public function orderGraph(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);
        $userId = $request->user()?->id ?? Auth::id();

        $chartCounts = $this->dailyCounts('order_list', $userId, $start, $end);
        $widget = $this->orderWidget($userId, $start, $end);
        $chart = $this->buildChart($start, $end, $chartCounts);

        return response()->json([
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'chart' => $chart,
            'widget' => $widget,
            'series' => [
                'name' => 'Jumlah Pesanan',
                'data' => array_column($chart, 'count'),
                'categories' => array_column($chart, 'label'),
            ],
        ]);
    }

    public function depositGraph(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);
        $userId = $request->user()?->id ?? Auth::id();

        $chartCounts = $this->dailyCounts('deposit', $userId, $start, $end);
        $widget = $this->depositWidget($userId, $start, $end);
        $chart = $this->buildChart($start, $end, $chartCounts);

        return response()->json([
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'chart' => $chart,
            'widget' => $widget,
            'series' => [
                'name' => 'Jumlah Deposit',
                'data' => array_column($chart, 'count'),
                'categories' => array_column($chart, 'label'),
            ],
        ]);
    }

    /**
     * Rentang tanggal CI: param valid dipakai apa adanya, selain itu
     * awal bulan berjalan s.d. hari ini.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function dateRange(Request $request): array
    {
        $start = $this->parseDate($request->query('start_date'));
        $end = $this->parseDate($request->query('end_date'));

        if ($start !== null && $end !== null && $end->greaterThanOrEqualTo($start)) {
            return [$start->startOfDay(), $end->startOfDay()];
        }

        return [now()->startOfMonth(), now()->startOfDay()];
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', trim($value));
        } catch (\Throwable) {
            return null;
        }

        // Tolak tanggal yang dinormalisasi Carbon (mis. 2026-02-31).
        return $parsed !== false && $parsed->format('Y-m-d') === trim($value)
            ? $parsed
            : null;
    }

    /**
     * Satu query agregasi per hari untuk user dalam rentang.
     *
     * @return array<string, int> Map `Y-m-d` => jumlah baris.
     */
    private function dailyCounts(string $table, mixed $userId, Carbon $start, Carbon $end): array
    {
        $rows = DB::table($table)
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')
            ->where('user_id', $userId)
            ->where('created_at', '>=', $start->toDateString().' 00:00:00')
            ->where('created_at', '<', $end->copy()->addDay()->toDateString().' 00:00:00')
            ->groupByRaw('DATE(created_at)')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->day] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Widget order CI: SUM(price) + COUNT(id) per status.
     *
     * @return array<string, array{rupiah: float, total: int}>
     */
    private function orderWidget(mixed $userId, Carbon $start, Carbon $end): array
    {
        $statuses = ['Pending', 'Processing', 'Success', 'Error', 'Partial'];
        $keys = [
            'Pending' => 'pending',
            'Processing' => 'processing',
            'Success' => 'success',
            'Error' => 'error',
            'Partial' => 'partial',
        ];

        $rows = DB::table('order_list')
            ->selectRaw('status, SUM(price) AS rupiah, COUNT(id) AS total')
            ->where('user_id', $userId)
            ->whereIn('status', $statuses)
            ->where('created_at', '>=', $start->toDateString().' 00:00:00')
            ->where('created_at', '<', $end->copy()->addDay()->toDateString().' 00:00:00')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $widget = [];

        foreach ($keys as $status => $key) {
            $row = $rows->get($status);
            $widget[$key] = [
                'rupiah' => $row ? (float) $row->rupiah : 0.0,
                'total' => $row ? (int) $row->total : 0,
            ];
        }

        return $widget;
    }

    /**
     * Widget deposit CI: SUM(amount) + COUNT(amount) untuk Success/Canceled.
     *
     * @return array<string, array{rupiah: float, total: int}>
     */
    private function depositWidget(mixed $userId, Carbon $start, Carbon $end): array
    {
        $keys = [
            'Success' => 'success',
            'Canceled' => 'canceled',
        ];

        $rows = DB::table('deposit')
            ->selectRaw('status, SUM(amount) AS rupiah, COUNT(amount) AS total')
            ->where('user_id', $userId)
            ->whereIn('status', array_keys($keys))
            ->where('created_at', '>=', $start->toDateString().' 00:00:00')
            ->where('created_at', '<', $end->copy()->addDay()->toDateString().' 00:00:00')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $widget = [];

        foreach ($keys as $status => $key) {
            $row = $rows->get($status);
            $widget[$key] = [
                'rupiah' => $row ? (float) $row->rupiah : 0.0,
                'total' => $row ? (int) $row->total : 0,
            ];
        }

        return $widget;
    }

    /**
     * Seri lengkap setiap hari dalam rentang (nol bila tak ada data),
     * meniru `Lib::list_date_range` CI yang inklusif di kedua ujung.
     *
     * @param  array<string, int>  $counts
     * @return array<int, array{date: string, label: string, count: int}>
     */
    private function buildChart(Carbon $start, Carbon $end, array $counts): array
    {
        $chart = [];

        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $date = $day->toDateString();
            $chart[] = [
                'date' => $date,
                'label' => $this->chartLabel($date),
                'count' => $counts[$date] ?? 0,
            ];
        }

        return $chart;
    }

    /** Label sumbu-x CI `Lib::format_chart`: "05 Mei" untuk 2026-05-05. */
    private function chartLabel(string $date): string
    {
        $parts = explode('-', $date);

        return $parts[2].' '.(self::CHART_MONTHS[$parts[1]] ?? $parts[1]);
    }
}
