<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\LegacyText;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Dashboard admin: statistik agregat + daftar terbaru.
 *
 * Semangat CI: admin/Auth@index (file Dashboard.php tidak ada di CI;
 * dashboard admin CI dirender dari Auth@index ke view admin/auth/index).
 * Definisi metrik mengikuti CI:
 *  - order hari/bulan ini dan revenue/profit-nya: COUNT/SUM(price)/SUM(profit)
 *    atas order_list pada rentang hari/bulan berjalan TANPA filter status
 *    (bukan hanya status Success seperti tebakan awal brief).
 *  - KPI target: website_config kpi_target_*_monthly, default CI
 *    (order 50000, revenue 50000000, profit 10000000) bila key tidak ada;
 *    progres dibatasi maks 100 (CI) dan dijaga >= 0.
 * Deviasi yang disengaja (diminta brief, tidak ada di CI):
 *  - depositPending & ticketPending adalah antrean keseluruhan
 *    (deposit status Pending; tiket Waiting/User Reply = menunggu admin),
 *    CI hanya menghitung deposit bulan berjalan dan tidak punya kartu tiket.
 *  - recentOrders/deposits/tickets: 10 terakhir keseluruhan (id DESC),
 *    CI latest_orders dibatasi bulan berjalan.
 *  - rentang tanggal memakai >= awal < awal berikutnya (setara DATE() CI,
 *    tapi bisa memakai index bila kelak ditambahkan).
 * Field sensitif provider (api_id, api_log_order, api_log_status, target
 * order, reference/gateway deposit) tidak pernah dikirim ke browser.
 * Otorisasi: route /admin bermiddleware auth:admin (diwiring mandor);
 * controller ini tidak memeriksa guard sendiri, sama seperti controller
 * user lain yang mengandalkan middleware route.
 */
class DashboardController extends Controller
{
    /** Status tiket yang masih menunggu balasan admin (CI Ticket). */
    private const TICKET_PENDING_STATUSES = ['Waiting', 'User Reply'];

    public function index(Request $request): InertiaResponse
    {
        $now = now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $todayStart->copy()->addDay();
        $monthStart = $now->copy()->startOfMonth();
        $monthEnd = $monthStart->copy()->addMonth();

        $orderToday = $this->orderAggregate($todayStart, $todayEnd);
        $orderMonth = $this->orderAggregate($monthStart, $monthEnd);

        $depositPending = DB::table('deposit')
            ->where('status', 'Pending')
            ->selectRaw('COUNT(*) AS total, COALESCE(SUM(amount), 0) AS total_amount')
            ->first();

        $ticketPending = DB::table('ticket')
            ->whereIn('status', self::TICKET_PENDING_STATUSES)
            ->selectRaw(
                "COUNT(*) AS total, SUM(CASE WHEN status = 'Waiting' THEN 1 ELSE 0 END) AS total_waiting"
            )
            ->first();

        // Biaya bonus deposit (definisi CI admin/Auth@index): selisih
        // SUM(balance) - SUM(amount) deposit Success bulan berjalan, min 0.
        $depositBonusMonth = DB::table('deposit')
            ->where('status', 'Success')
            ->where('created_at', '>=', $monthStart)
            ->where('created_at', '<', $monthEnd)
            ->selectRaw('COALESCE(SUM(amount), 0) AS total_amount, COALESCE(SUM(balance), 0) AS total_balance')
            ->first();

        $depositBonusAmountMonth = (float) ($depositBonusMonth->total_amount ?? 0);
        $depositBonusBalanceMonth = (float) ($depositBonusMonth->total_balance ?? 0);
        $depositBonusCostMonth = max(0.0, $depositBonusBalanceMonth - $depositBonusAmountMonth);
        $depositBonusRateMonth = $depositBonusAmountMonth > 0
            ? ($depositBonusCostMonth / $depositBonusAmountMonth) * 100
            : 0.0;
        $grossProfitMonth = $orderMonth['profit'];
        $netProfitMonth = $grossProfitMonth - $depositBonusCostMonth;
        $avgOrderValue = $orderMonth['total'] > 0
            ? $orderMonth['revenue'] / $orderMonth['total']
            : 0.0;

        $stats = [
            'totalUser' => (int) DB::table('user')->count(),
            'orderToday' => $orderToday['total'],
            'orderMonth' => $orderMonth['total'],
            'revenueMonth' => $orderMonth['revenue'],
            'profitToday' => $orderToday['profit'],
            'profitMonth' => $orderMonth['profit'],
            'grossProfitMonth' => $grossProfitMonth,
            'depositBonusCostMonth' => $depositBonusCostMonth,
            'depositBonusRateMonth' => $depositBonusRateMonth,
            'netProfitMonth' => $netProfitMonth,
            'avgOrderValue' => $avgOrderValue,
            'depositPending' => (int) ($depositPending->total ?? 0),
            'depositPendingAmount' => (float) ($depositPending->total_amount ?? 0),
            'ticketPending' => (int) ($ticketPending->total ?? 0),
            'ticketWaiting' => (int) ($ticketPending->total_waiting ?? 0),
        ];

        $kpi = $this->kpi($orderMonth);

        return Inertia::render('admin/Dashboard', [
            'stats' => $stats,
            'kpi' => $kpi,
            'recentOrders' => $this->recentOrders(),
            'recentDeposits' => $this->recentDeposits(),
            'recentTickets' => $this->recentTickets(),
        ]);
    }

    /**
     * COUNT + SUM(price) + SUM(profit) order_list pada rentang [start, end).
     *
     * @return array{total: int, revenue: float, profit: float}
     */
    private function orderAggregate(Carbon $start, Carbon $end): array
    {
        $row = DB::table('order_list')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('COUNT(*) AS total, COALESCE(SUM(price), 0) AS revenue, COALESCE(SUM(profit), 0) AS profit')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'revenue' => (float) ($row->revenue ?? 0),
            'profit' => (float) ($row->profit ?? 0),
        ];
    }

    /**
     * Target KPI bulanan dari website_config + capaian persen.
     *
     * Key tidak ada -> default CI. Key ada tapi tidak numerik/<= 0 ->
     * target 0 dan progres 0 (guard bagi-nol), bukan default.
     *
     * @param  array{total: int, revenue: float, profit: float}  $orderMonth
     * @return array<string, array{target: float, current: float, progress: float}>
     */
    private function kpi(array $orderMonth): array
    {
        $values = $this->websiteConfigValues([
            'kpi_target_order_monthly',
            'kpi_target_revenue_monthly',
            'kpi_target_profit_monthly',
        ]);

        $targets = [
            'order' => $this->targetValue($values, 'kpi_target_order_monthly', 50000.0),
            'revenue' => $this->targetValue($values, 'kpi_target_revenue_monthly', 50000000.0),
            'profit' => $this->targetValue($values, 'kpi_target_profit_monthly', 10000000.0),
        ];

        $currents = [
            'order' => (float) $orderMonth['total'],
            'revenue' => $orderMonth['revenue'],
            'profit' => $orderMonth['profit'],
        ];

        $kpi = [];
        foreach ($targets as $key => $target) {
            $kpi[$key] = [
                'target' => $target,
                'current' => $currents[$key],
                'progress' => $this->progress($currents[$key], $target),
            ];
        }

        return $kpi;
    }

    /**
     * Baca beberapa key website_config sekaligus (satu query).
     *
     * @param  list<string>  $keys
     * @return array<string, string|null>
     */
    private function websiteConfigValues(array $keys): array
    {
        $rows = DB::table('website_config')
            ->whereIn('name', $keys)
            ->pluck('value', 'name');

        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $rows->has($key) ? (string) $rows->get($key) : null;
        }

        return $values;
    }

    /** @param array<string, string|null> $values */
    private function targetValue(array $values, string $key, float $default): float
    {
        if (! array_key_exists($key, $values) || $values[$key] === null) {
            return $default;
        }

        return is_numeric($values[$key]) ? (float) $values[$key] : 0.0;
    }

    private function progress(float $current, float $target): float
    {
        if ($target <= 0) {
            return 0.0;
        }

        return max(0.0, min(100.0, round(($current / $target) * 100, 2)));
    }

    /**
     * 10 order terakhir. Username via LEFT JOIN user (aman: hanya kolom
     * username yang dipilih); user terhapus tidak menghilangkan order.
     *
     * @return list<array{id: int, user_id: int, username: string|null, service_id: int|null, service: string|null, quantity: int, price: float, status: string, created_at: string|null}>
     */
    private function recentOrders(): array
    {
        return DB::table('order_list as o')
            ->leftJoin('user as u', 'u.id', '=', 'o.user_id')
            ->orderByDesc('o.id')
            ->limit(10)
            ->get([
                'o.id',
                'o.user_id',
                'u.username',
                'o.service_id',
                'o.service',
                'o.quantity',
                'o.price',
                'o.status',
                'o.created_at',
            ])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'user_id' => (int) $row->user_id,
                'username' => $row->username !== null ? (string) $row->username : null,
                'service_id' => $row->service_id !== null ? (int) $row->service_id : null,
                'service' => $row->service !== null ? LegacyText::repairName((string) $row->service) : null,
                'quantity' => (int) $row->quantity,
                'price' => (float) $row->price,
                'status' => (string) $row->status,
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            ])
            ->all();
    }

    /**
     * 10 deposit terakhir (tanpa reference/gateway/response gateway).
     *
     * @return list<array{id: int, username: string|null, amount: float, balance: float, status: string, created_at: string|null}>
     */
    private function recentDeposits(): array
    {
        return DB::table('deposit as d')
            ->leftJoin('user as u', 'u.id', '=', 'd.user_id')
            ->orderByDesc('d.id')
            ->limit(10)
            ->get([
                'd.id',
                'u.username',
                'd.amount',
                'd.balance',
                'd.status',
                'd.created_at',
            ])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'username' => $row->username !== null ? (string) $row->username : null,
                'amount' => (float) $row->amount,
                'balance' => (float) $row->balance,
                'status' => (string) $row->status,
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            ])
            ->all();
    }

    /**
     * 10 tiket terakhir (kolom nyata: subject, type, status).
     *
     * @return list<array{id: int, username: string|null, subject: string, type: string, status: string, created_at: string|null}>
     */
    private function recentTickets(): array
    {
        return DB::table('ticket as t')
            ->leftJoin('user as u', 'u.id', '=', 't.user_id')
            ->orderByDesc('t.id')
            ->limit(10)
            ->get([
                't.id',
                'u.username',
                't.subject',
                't.type',
                't.status',
                't.created_at',
            ])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'username' => $row->username !== null ? (string) $row->username : null,
                'subject' => (string) $row->subject,
                'type' => (string) $row->type,
                'status' => (string) $row->status,
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            ])
            ->all();
    }
}
