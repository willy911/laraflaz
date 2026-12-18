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

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin dashboard tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestAdmin();
        $this->makeTestAdmin();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestAdmin();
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
        foreach (['revenueMonth', 'profitToday', 'profitMonth', 'depositPendingAmount'] as $key) {
            $this->assertArrayHasKey($key, $stats);
            // Nilai float bulat (mis. 0.0) ter-decode JSON menjadi int — numerik yang benar.
            $this->assertIsNumeric($stats[$key], "stats.{$key} must be numeric.");
            $this->assertGreaterThanOrEqual(0, $stats[$key], "stats.{$key} must be >= 0.");
        }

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
}
