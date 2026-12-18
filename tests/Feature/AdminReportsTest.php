<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DepositReportController;
use App\Http\Controllers\Admin\OrderReportController;
use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji halaman admin Laporan Pesanan & Laporan Deposit (padanan CI
 * admin/Order::report dan admin/Deposit::report) dengan memanggil controller
 * langsung. WAJIB DB_DATABASE=fp_test_dev — test membuat data disposable
 * berawalan "zz_report_" dan selalu membersihkannya di tearDown.
 */
class AdminReportsTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_report_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_report_admin';

    private const USER_USERNAME = 'zz_report_user';

    private const ORDER_TARGET_PREFIX = 'zz-report-target-';

    private const DEPOSIT_REF_PREFIX = 'ZZREPORT-';

    /** @var list<string> */
    private const ADMIN_USERNAMES = [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME];

    private Admin $owner;

    private Admin $plainAdmin;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin report tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->owner = $this->makeAdmin(self::OWNER_USERNAME, 'owner');
        $this->plainAdmin = $this->makeAdmin(self::PLAIN_ADMIN_USERNAME, 'admin');
        $this->userId = $this->makeUser(self::USER_USERNAME);
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_non_owner_order_report_is_redirected_to_admin_with_error_flash(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $request = $this->makeRequest('/admin/order/report', [
            'start' => '2099-03-10',
            'end' => '2099-03-12',
        ], $this->plainAdmin);

        $response = app(OrderReportController::class)->index($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin', $response->getTargetUrl());

        $session = $response->getSession();
        $this->assertNotNull($session, 'Redirect non-owner harus membawa flash session.');
        $this->assertSame(
            'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.',
            $session->get('responseError'),
        );
    }

    public function test_owner_order_report_aggregates_gross_net_and_daily_statuses_for_range(): void
    {
        $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        $request = $this->makeRequest('/admin/order/report', [
            'start' => '2099-03-10',
            'end' => '2099-03-12',
        ], $this->owner);

        $response = app(OrderReportController::class)->index($request);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('admin/reports/OrderReport', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertSame('2099-03-10', $props['start'] ?? null);
        $this->assertSame('2099-03-12', $props['end'] ?? null);

        $widget = $props['widget'] ?? [];
        $this->assertIsArray($widget);

        $this->assertSame(3250.0, (float) ($widget['gross']['rupiah'] ?? 0));
        $this->assertSame(8, $widget['gross']['total'] ?? null);
        $this->assertSame(705.0, (float) ($widget['net']['rupiah'] ?? 0));
        $this->assertSame(8, $widget['net']['total'] ?? null);

        // Nilai rupiah bisa terserialisasi sebagai int bila pecahannya .0.
        $this->assertIsNumeric($widget['gross']['rupiah']);
        $this->assertIsInt($widget['gross']['total']);
        $this->assertIsNumeric($widget['net']['rupiah']);
        $this->assertIsInt($widget['net']['total']);

        $chart = $props['chart'] ?? [];
        $this->assertIsArray($chart);
        $this->assertCount(3, $chart);

        $this->assertSame([
            [
                'date' => '2099-03-10',
                'all' => 3,
                'pending' => 1,
                'progress' => 1,
                'processing' => 0,
                'success' => 1,
                'error' => 0,
                'partial' => 0,
            ],
            [
                'date' => '2099-03-11',
                'all' => 2,
                'pending' => 0,
                'progress' => 0,
                'processing' => 1,
                'success' => 1,
                'error' => 0,
                'partial' => 0,
            ],
            [
                'date' => '2099-03-12',
                'all' => 3,
                'pending' => 0,
                'progress' => 0,
                'processing' => 0,
                'success' => 0,
                'error' => 1,
                'partial' => 1,
            ],
        ], $chart);

        foreach ($chart as $row) {
            foreach (['all', 'pending', 'progress', 'processing', 'success', 'error', 'partial'] as $key) {
                $this->assertIsInt($row[$key]);
            }
        }
    }

    public function test_owner_order_report_defaults_to_current_month_and_handles_invalid_reversed_and_inclusive_dates(): void
    {
        $this->actingAs($this->owner, 'admin');

        $defaultStart = now()->format('Y-m-01');
        $defaultEnd = now()->format('Y-m-t');

        foreach ([[], ['start' => 'bukan-tanggal', 'end' => '2099-99-99']] as $query) {
            $request = $this->makeRequest('/admin/order/report', $query, $this->owner);
            $response = app(OrderReportController::class)->index($request);

            $this->assertInstanceOf(InertiaResponse::class, $response);

            $props = $response->toResponse($request)->getData(true)['props'] ?? [];
            $this->assertSame($defaultStart, $props['start'] ?? null);
            $this->assertSame($defaultEnd, $props['end'] ?? null);

            $chart = $props['chart'] ?? [];
            $this->assertIsArray($chart);
            $this->assertCount((int) now()->daysInMonth, $chart);
            $this->assertSame($defaultStart, $chart[0]['date'] ?? null);
            $this->assertSame($defaultEnd, $chart[count($chart) - 1]['date'] ?? null);
        }

        // Rentang terbalik ditukar; chart memuat setiap tanggal inklusif lintas bulan.
        $reversed = $this->makeRequest('/admin/order/report', [
            'start' => '2099-02-02',
            'end' => '2099-01-30',
        ], $this->owner);
        $response = app(OrderReportController::class)->index($reversed);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $props = $response->toResponse($reversed)->getData(true)['props'] ?? [];
        $this->assertSame('2099-01-30', $props['start'] ?? null);
        $this->assertSame('2099-02-02', $props['end'] ?? null);

        $dates = array_column($props['chart'] ?? [], 'date');
        $this->assertSame(['2099-01-30', '2099-01-31', '2099-02-01', '2099-02-02'], $dates);

        foreach ($props['chart'] ?? [] as $row) {
            foreach (['all', 'pending', 'progress', 'processing', 'success', 'error', 'partial'] as $key) {
                $this->assertSame(0, $row[$key]);
                $this->assertIsInt($row[$key]);
            }
        }
    }

    public function test_deposit_report_returns_widget_and_chart_and_is_available_for_non_owner(): void
    {
        $this->seedDepositData();

        // Legacy deposit report tidak mengecek level owner; admin biasa tetap boleh.
        $this->actingAs($this->plainAdmin, 'admin');

        $request = $this->makeRequest('/admin/deposit/report', [
            'start' => '2099-04-05',
            'end' => '2099-04-07',
        ], $this->plainAdmin);

        $response = app(DepositReportController::class)->index($request);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('admin/reports/DepositReport', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertSame('2099-04-05', $props['start'] ?? null);
        $this->assertSame('2099-04-07', $props['end'] ?? null);

        $widget = $props['widget'] ?? [];
        $this->assertIsArray($widget);
        $this->assertSame(17500.0, (float) ($widget['success']['rupiah'] ?? 0));
        $this->assertSame(3, $widget['success']['total'] ?? null);
        $this->assertSame(3700.0, (float) ($widget['canceled']['rupiah'] ?? 0));
        $this->assertSame(2, $widget['canceled']['total'] ?? null);

        $this->assertIsNumeric($widget['success']['rupiah']);
        $this->assertIsInt($widget['success']['total']);
        $this->assertIsNumeric($widget['canceled']['rupiah']);
        $this->assertIsInt($widget['canceled']['total']);

        $chart = $props['chart'] ?? [];
        $this->assertIsArray($chart);
        $this->assertCount(3, $chart);

        $this->assertSame([
            ['date' => '2099-04-05', 'all' => 3, 'pending' => 1, 'success' => 1, 'canceled' => 1],
            ['date' => '2099-04-06', 'all' => 2, 'pending' => 0, 'success' => 2, 'canceled' => 0],
            ['date' => '2099-04-07', 'all' => 2, 'pending' => 0, 'success' => 0, 'canceled' => 1],
        ], $chart);

        foreach ($chart as $row) {
            foreach (['all', 'pending', 'success', 'canceled'] as $key) {
                $this->assertIsInt($row[$key]);
            }
        }
    }

    public function test_deposit_report_defaults_to_current_month_and_handles_invalid_reversed_and_inclusive_dates(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $defaultStart = now()->format('Y-m-01');
        $defaultEnd = now()->format('Y-m-t');

        foreach ([[], ['start' => '2026-13-40', 'end' => 'x']] as $query) {
            $request = $this->makeRequest('/admin/deposit/report', $query, $this->plainAdmin);
            $response = app(DepositReportController::class)->index($request);

            $this->assertInstanceOf(InertiaResponse::class, $response);

            $props = $response->toResponse($request)->getData(true)['props'] ?? [];
            $this->assertSame($defaultStart, $props['start'] ?? null);
            $this->assertSame($defaultEnd, $props['end'] ?? null);

            $chart = $props['chart'] ?? [];
            $this->assertIsArray($chart);
            $this->assertCount((int) now()->daysInMonth, $chart);
            $this->assertSame($defaultStart, $chart[0]['date'] ?? null);
            $this->assertSame($defaultEnd, $chart[count($chart) - 1]['date'] ?? null);
        }

        $reversed = $this->makeRequest('/admin/deposit/report', [
            'start' => '2099-05-04',
            'end' => '2099-05-02',
        ], $this->plainAdmin);
        $response = app(DepositReportController::class)->index($reversed);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $props = $response->toResponse($reversed)->getData(true)['props'] ?? [];
        $this->assertSame('2099-05-02', $props['start'] ?? null);
        $this->assertSame('2099-05-04', $props['end'] ?? null);

        $dates = array_column($props['chart'] ?? [], 'date');
        $this->assertSame(['2099-05-02', '2099-05-03', '2099-05-04'], $dates);

        foreach ($props['chart'] ?? [] as $row) {
            foreach (['all', 'pending', 'success', 'canceled'] as $key) {
                $this->assertSame(0, $row[$key]);
                $this->assertIsInt($row[$key]);
            }
        }
    }

    private function seedOrderData(): void
    {
        $apiId = (int) (DB::table('api')->value('id') ?? 1);

        // Di luar rentang.
        $this->insertOrder(9999, 9999, 'Success', '2099-03-09 23:59:59', $apiId);
        $this->insertOrder(5000, 5000, 'Success', '2099-03-13 00:00:00', $apiId);

        // Dalam rentang (termasuk batas awal & akhir hari).
        $this->insertOrder(1000, 300, 'Success', '2099-03-10 00:00:00', $apiId);
        $this->insertOrder(500, 100, 'Pending', '2099-03-10 12:00:00', $apiId);
        $this->insertOrder(250, 50, 'In progress', '2099-03-10 13:00:00', $apiId);

        $this->insertOrder(750, 150, 'Processing', '2099-03-11 09:00:00', $apiId);
        $this->insertOrder(200, 80, 'success', '2099-03-11 10:00:00', $apiId);

        $this->insertOrder(400, 0, 'Error', '2099-03-12 23:59:59', $apiId);
        $this->insertOrder(100, 20, 'Partial', '2099-03-12 10:00:00', $apiId);
        // Status tak dikenal tetap masuk hitungan 'all' seperti legacy.
        $this->insertOrder(50, 5, 'Refunded', '2099-03-12 11:00:00', $apiId);
    }

    private function seedDepositData(): void
    {
        $depositMethodId = (int) (DB::table('deposit_method')->value('id') ?? 1);

        // Di luar rentang.
        $this->insertDeposit(99999, 'Success', '2099-04-04 23:59:59', $depositMethodId);
        $this->insertDeposit(88888, 'Success', '2099-04-08 00:00:00', $depositMethodId);

        // Dalam rentang (termasuk batas awal & akhir hari).
        $this->insertDeposit(10000, 'Success', '2099-04-05 00:00:00', $depositMethodId);
        $this->insertDeposit(2000, 'Pending', '2099-04-05 10:00:00', $depositMethodId);
        $this->insertDeposit(3000, 'Canceled', '2099-04-05 11:00:00', $depositMethodId);

        $this->insertDeposit(5000, 'Success', '2099-04-06 12:00:00', $depositMethodId);
        $this->insertDeposit(2500, 'success', '2099-04-06 13:00:00', $depositMethodId);

        $this->insertDeposit(700, 'Canceled', '2099-04-07 23:59:59', $depositMethodId);
        // Status tak dikenal tetap masuk hitungan 'all' seperti legacy.
        $this->insertDeposit(100, 'Expired', '2099-04-07 10:00:00', $depositMethodId);
    }

    private function insertOrder(float $price, float $profit, string $status, string $createdAt, int $apiId): void
    {
        DB::table('order_list')->insert([
            'user_id' => $this->userId,
            'service_id' => null,
            'service' => 'ZZ Report Service',
            'target' => self::ORDER_TARGET_PREFIX.Str::random(16),
            'quantity' => 1,
            'price' => $price,
            'profit' => $profit,
            'status' => $status,
            'api_id' => $apiId,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function insertDeposit(float $amount, string $status, string $createdAt, int $depositMethodId): void
    {
        DB::table('deposit')->insert([
            'user_id' => $this->userId,
            'deposit_method_id' => $depositMethodId,
            'amount' => $amount,
            'balance' => $amount,
            'status' => $status,
            'reference' => self::DEPOSIT_REF_PREFIX.Str::random(16),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function makeRequest(string $uri, array $query = [], ?Admin $admin = null): Request
    {
        $request = Request::create($uri, 'GET', $query, server: ['HTTP_X_INERTIA' => 'true']);

        if ($admin !== null) {
            $request->setUserResolver(fn () => $admin);
        }

        return $request;
    }

    private function makeAdmin(string $username, string $level): Admin
    {
        DB::table('admin')->insert([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Report Admin '.$level,
            'level' => $level,
        ]);

        return Admin::query()->where('username', $username)->firstOrFail();
    }

    private function makeUser(string $username): int
    {
        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Report User',
            'email' => $username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000000',
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', self::USER_USERNAME)
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        // Jaring pengaman bila ada baris disposable tersisa tanpa user terkait.
        DB::table('order_list')->where('target', 'like', self::ORDER_TARGET_PREFIX.'%')->delete();
        DB::table('deposit')->where('reference', 'like', self::DEPOSIT_REF_PREFIX.'%')->delete();
        DB::table('admin')->whereIn('username', self::ADMIN_USERNAMES)->delete();
    }
}
