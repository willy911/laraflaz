<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DashboardController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji DashboardController@index langsung (route /admin masih closure milik
 * unit wiring; lihat laporan). WAJIB DB_DATABASE=fp_test_dev — test membuat
 * admin disposable `zz_admin_dash` (password acak ter-hash) dan selalu
 * membersihkannya di tearDown, termasuk saat test gagal.
 */
class AdminDashboardTest extends TestCase
{
    private const TEST_USERNAME = 'zz_admin_dash';

    private const FIN_SERVICE_PREFIX = 'ZZ Dash Fin ';

    private const FIN_REF_PREFIX = 'ZZ-DASH-FIN-';

    /** @var list<int> */
    private array $financialOrderIds = [];

    /** @var list<int> */
    private array $financialDepositIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin dashboard tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestAdmin();
        $this->cleanupFinancialFixtures();
        $this->makeTestAdmin();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestAdmin();
            $this->cleanupFinancialFixtures();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_index_returns_dashboard_props_with_expected_types(): void
    {
        $request = Request::create('/admin', 'GET', server: ['HTTP_X_INERTIA' => 'true']);

        $inertia = app(DashboardController::class)->index($request);
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('admin/Dashboard', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        foreach (['stats', 'kpi', 'recentOrders', 'recentDeposits', 'recentTickets'] as $key) {
            $this->assertArrayHasKey($key, $props, "Prop {$key} must exist.");
        }

        $stats = $props['stats'];
        $this->assertIsArray($stats);
        foreach ([
            'totalUser',
            'orderToday',
            'orderMonth',
            'depositPending',
            'ticketPending',
            'ticketWaiting',
        ] as $key) {
            $this->assertArrayHasKey($key, $stats);
            $this->assertIsInt($stats[$key], "stats.{$key} must be int.");
            $this->assertGreaterThanOrEqual(0, $stats[$key], "stats.{$key} must be >= 0.");
        }
        foreach ([
            'revenueMonth',
            'profitToday',
            'profitMonth',
            'depositPendingAmount',
            'grossProfitMonth',
            'depositBonusCostMonth',
            'depositBonusRateMonth',
            'avgOrderValue',
        ] as $key) {
            $this->assertArrayHasKey($key, $stats);
            // Nilai float bulat (mis. 0.0) ter-decode JSON menjadi int — numerik yang benar.
            $this->assertIsNumeric($stats[$key], "stats.{$key} must be numeric.");
            $this->assertGreaterThanOrEqual(0, $stats[$key], "stats.{$key} must be >= 0.");
        }
        $this->assertArrayHasKey('netProfitMonth', $stats);
        $this->assertIsNumeric($stats['netProfitMonth'], 'stats.netProfitMonth must be numeric.');
        $this->assertEqualsWithDelta(
            (float) $stats['profitMonth'],
            (float) $stats['grossProfitMonth'],
            0.0001,
            'stats.grossProfitMonth must equal stats.profitMonth.'
        );

        $this->assertSame((int) DB::table('user')->count(), $stats['totalUser']);
        $this->assertSame(
            (int) DB::table('order_list')
                ->where('created_at', '>=', now()->startOfMonth())
                ->where('created_at', '<', now()->startOfMonth()->addMonth())
                ->count(),
            $stats['orderMonth']
        );

        $kpi = $props['kpi'];
        $this->assertIsArray($kpi);
        $this->assertArrayHasKey('order', $kpi);
        $this->assertArrayHasKey('revenue', $kpi);
        $this->assertArrayHasKey('profit', $kpi);
        foreach ($kpi as $key => $item) {
            $this->assertIsArray($item, "kpi.{$key} must be array.");
            $this->assertArrayHasKey('target', $item);
            $this->assertArrayHasKey('current', $item);
            $this->assertArrayHasKey('progress', $item);
            $this->assertIsNumeric($item['target']);
            $this->assertIsNumeric($item['current']);
            $this->assertIsNumeric($item['progress']);
            $this->assertGreaterThanOrEqual(0, $item['progress']);
            $this->assertLessThanOrEqual(100, $item['progress']);

            // Progress harus konsisten dengan target (guard bagi-nol).
            $expected = (float) $item['target'] > 0
                ? max(0.0, min(100.0, round(((float) $item['current'] / (float) $item['target']) * 100, 2)))
                : 0.0;
            $this->assertEqualsWithDelta($expected, (float) $item['progress'], 0.0001, "kpi.{$key}.progress mismatch.");
        }

        $this->assertEquals((float) $stats['orderMonth'], (float) $kpi['order']['current']);
        $this->assertEquals((float) $stats['revenueMonth'], (float) $kpi['revenue']['current']);
        $this->assertEquals((float) $stats['profitMonth'], (float) $kpi['profit']['current']);
    }

    public function test_recent_lists_are_bounded_and_free_of_sensitive_fields(): void
    {
        $request = Request::create('/admin', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $payload = app(DashboardController::class)->index($request)->toResponse($request)->getData(true);
        $props = $payload['props'] ?? [];

        $orders = $props['recentOrders'] ?? null;
        $deposits = $props['recentDeposits'] ?? null;
        $tickets = $props['recentTickets'] ?? null;

        $this->assertIsArray($orders);
        $this->assertIsArray($deposits);
        $this->assertIsArray($tickets);

        $this->assertLessThanOrEqual(10, count($orders));
        $this->assertLessThanOrEqual(10, count($deposits));
        $this->assertLessThanOrEqual(10, count($tickets));

        foreach ($orders as $order) {
            $this->assertArrayHasKey('id', $order);
            $this->assertArrayHasKey('user_id', $order);
            $this->assertArrayHasKey('username', $order);
            $this->assertArrayHasKey('service_id', $order);
            $this->assertArrayHasKey('price', $order);
            $this->assertArrayHasKey('status', $order);
            $this->assertArrayHasKey('created_at', $order);

            foreach (['api_id', 'api_log_order', 'api_log_status', 'target', 'api_order_id'] as $sensitive) {
                $this->assertArrayNotHasKey($sensitive, $order, "Order prop must not expose {$sensitive}.");
            }
        }

        foreach ($deposits as $deposit) {
            $this->assertArrayHasKey('id', $deposit);
            $this->assertArrayHasKey('username', $deposit);
            $this->assertArrayHasKey('amount', $deposit);
            $this->assertArrayHasKey('balance', $deposit);
            $this->assertArrayHasKey('status', $deposit);
            $this->assertArrayHasKey('created_at', $deposit);

            foreach (['reference', 'payment_gateway', 'payment_gateway_response', 'payment_gateway_callback'] as $sensitive) {
                $this->assertArrayNotHasKey($sensitive, $deposit, "Deposit prop must not expose {$sensitive}.");
            }
        }

        foreach ($tickets as $ticket) {
            $this->assertArrayHasKey('id', $ticket);
            $this->assertArrayHasKey('username', $ticket);
            $this->assertArrayHasKey('subject', $ticket);
            $this->assertArrayHasKey('status', $ticket);
            $this->assertArrayHasKey('created_at', $ticket);
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $orders);
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids, 'Recent orders must be ordered by id DESC.');
    }

    public function test_financial_card_metrics_follow_legacy_formulas(): void
    {
        $monthStart = now()->startOfMonth();
        $monthEnd = $monthStart->copy()->addMonth();
        $stamp = $monthStart->copy()->addMinute()->toDateTimeString();

        // Order lintas status (tanpa filter status), termasuk profit negatif.
        foreach ([
            ['price' => 120000.0, 'profit' => 24000.0, 'status' => 'Success'],
            ['price' => 80000.0, 'profit' => 16000.0, 'status' => 'Pending'],
            ['price' => 50000.0, 'profit' => -5000.0, 'status' => 'Cancelled'],
        ] as $i => $order) {
            $this->financialOrderIds[] = (int) DB::table('order_list')->insertGetId([
                'user_id' => 0,
                'service_id' => null,
                'service' => self::FIN_SERVICE_PREFIX.$i,
                'target' => 'https://example.test/zz-dash-fin-target',
                'quantity' => 1,
                'price' => $order['price'],
                'profit' => $order['profit'],
                'status' => $order['status'],
                'is_api' => 0,
                'is_refund' => 0,
                'is_refill' => 0,
                'is_cancel' => 0,
                'total_refund' => 0.0,
                'api_id' => 0,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);
        }

        // Deposit Success (ada bonus) + Pending yang tidak boleh dihitung.
        foreach ([
            ['amount' => 100000.0, 'balance' => 110000.0, 'status' => 'Success'],
            ['amount' => 50000.0, 'balance' => 52500.0, 'status' => 'Success'],
            ['amount' => 777777.0, 'balance' => 1555554.0, 'status' => 'Pending'],
        ] as $i => $deposit) {
            $this->financialDepositIds[] = (int) DB::table('deposit')->insertGetId([
                'user_id' => 0,
                'deposit_method_id' => 0,
                'amount' => $deposit['amount'],
                'balance' => $deposit['balance'],
                'status' => $deposit['status'],
                'phone_number' => '080000000000',
                'reference' => self::FIN_REF_PREFIX.$i.'-'.Str::upper(Str::random(8)),
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);
        }

        $request = Request::create('/admin', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $payload = app(DashboardController::class)->index($request)->toResponse($request)->getData(true);
        $stats = $payload['props']['stats'] ?? [];

        // Expected dihitung langsung dari DB dengan rentang bulan berjalan.
        $orderRow = DB::table('order_list')
            ->where('created_at', '>=', $monthStart)
            ->where('created_at', '<', $monthEnd)
            ->selectRaw('COUNT(*) AS total, COALESCE(SUM(price), 0) AS revenue, COALESCE(SUM(profit), 0) AS profit')
            ->first();
        $total = (int) ($orderRow->total ?? 0);
        $revenue = (float) ($orderRow->revenue ?? 0);
        $profit = (float) ($orderRow->profit ?? 0);

        $depositRow = DB::table('deposit')
            ->where('status', 'Success')
            ->where('created_at', '>=', $monthStart)
            ->where('created_at', '<', $monthEnd)
            ->selectRaw('COALESCE(SUM(amount), 0) AS total_amount, COALESCE(SUM(balance), 0) AS total_balance')
            ->first();
        $amount = (float) ($depositRow->total_amount ?? 0);
        $balance = (float) ($depositRow->total_balance ?? 0);
        $expectedCost = max(0.0, $balance - $amount);
        $expectedRate = $amount > 0 ? ($expectedCost / $amount) * 100 : 0.0;
        $expectedAvg = $total > 0 ? $revenue / $total : 0.0;

        $this->assertEqualsWithDelta($profit, (float) $stats['grossProfitMonth'], 0.0001, 'grossProfitMonth mismatch.');
        $this->assertEqualsWithDelta($profit, (float) $stats['profitMonth'], 0.0001, 'profitMonth mismatch.');
        $this->assertEqualsWithDelta($expectedCost, (float) $stats['depositBonusCostMonth'], 0.0001, 'depositBonusCostMonth mismatch.');
        $this->assertEqualsWithDelta($expectedRate, (float) $stats['depositBonusRateMonth'], 0.0001, 'depositBonusRateMonth mismatch.');
        $this->assertEqualsWithDelta(
            (float) $stats['grossProfitMonth'] - (float) $stats['depositBonusCostMonth'],
            (float) $stats['netProfitMonth'],
            0.0001,
            'netProfitMonth must equal grossProfitMonth - depositBonusCostMonth without clamping.'
        );
        $this->assertEqualsWithDelta($expectedAvg, (float) $stats['avgOrderValue'], 0.001, 'avgOrderValue mismatch.');

        $this->assertGreaterThanOrEqual(3, $stats['orderMonth']);
        $this->assertGreaterThanOrEqual(12500.0, (float) $stats['depositBonusCostMonth']);
        $this->assertGreaterThanOrEqual(0.0, (float) $stats['depositBonusCostMonth']);
        $this->assertGreaterThanOrEqual(0.0, (float) $stats['depositBonusRateMonth']);
        $this->assertGreaterThanOrEqual(0.0, (float) $stats['avgOrderValue']);

        $expectedAvgFromStats = $stats['orderMonth'] > 0
            ? (float) $stats['revenueMonth'] / (float) $stats['orderMonth']
            : 0.0;
        $this->assertEqualsWithDelta($expectedAvgFromStats, (float) $stats['avgOrderValue'], 0.001, 'avgOrderValue must match revenueMonth / orderMonth.');
        $this->assertEqualsWithDelta(
            (float) $stats['grossProfitMonth'],
            (float) $stats['profitMonth'],
            0.0001,
            'grossProfitMonth must equal profitMonth.'
        );
    }

    private function makeTestAdmin(): void
    {
        DB::table('admin')->insert([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Dashboard Test',
            'level' => 'admin',
        ]);
    }

    private function cleanupTestAdmin(): void
    {
        DB::table('admin')->where('username', self::TEST_USERNAME)->delete();
    }

    private function cleanupFinancialFixtures(): void
    {
        if ($this->financialOrderIds !== []) {
            DB::table('order_list')->whereIn('id', $this->financialOrderIds)->delete();
            $this->financialOrderIds = [];
        }
        if ($this->financialDepositIds !== []) {
            DB::table('deposit')->whereIn('id', $this->financialDepositIds)->delete();
            $this->financialDepositIds = [];
        }

        DB::table('order_list')->where('service', 'like', self::FIN_SERVICE_PREFIX.'%')->delete();
        DB::table('deposit')->where('reference', 'like', self::FIN_REF_PREFIX.'%')->delete();
    }
}
