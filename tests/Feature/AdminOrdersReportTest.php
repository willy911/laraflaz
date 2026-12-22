<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\OrderReportController;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji Laporan Pesanan gaya wuzzuser (admin/orders/report): ringkasan per
 * status + tabel transaksi maks. 500 terbaru. WAJIB DB_DATABASE=fp_test_dev —
 * test membuat data disposable berawalan "zz_orders_report_" dan selalu
 * membersihkannya di setUp/tearDown.
 */
class AdminOrdersReportTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_orders_report_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_orders_report_admin';

    private const USER_USERNAME = 'zz_orders_report_user';

    private const ORDER_TARGET_PREFIX = 'ZZ-ORDREP-';

    private const ORDER_SERVICE_NAME = 'ZZ-ORDREP Service';

    /** @var list<string> */
    private const ADMIN_USERNAMES = [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME];

    private Admin $owner;

    private Admin $plainAdmin;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin orders report tests require DB_DATABASE=fp_test_dev.');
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

    public function test_non_owner_orders_report_is_redirected_to_admin_with_error_flash(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $request = $this->makeRequest('/admin/orders/report', [
            'from' => '2099-07-10',
            'to' => '2099-07-12',
        ], $this->plainAdmin);

        $response = app(OrderReportController::class)->report($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin', $response->getTargetUrl());

        $session = $response->getSession();
        $this->assertNotNull($session, 'Redirect non-owner harus membawa flash session.');
        $this->assertSame(
            'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.',
            $session->get('responseError'),
        );
    }

    public function test_owner_orders_report_summarizes_statuses_and_maps_rows_for_range(): void
    {
        $ids = $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        // Request Inertia (X-Inertia true) dengan Accept JSON + query from/to
        // harus tetap merender Inertia, bukan JSON.
        $request = $this->makeRequest('/admin/orders/report', [
            'from' => '2099-07-10',
            'to' => '2099-07-12',
        ], $this->owner, [
            'HTTP_X_INERTIA' => 'true',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $response = app(OrderReportController::class)->report($request);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('admin/reports/OrdersReport', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertSame('2099-07-10', $props['from'] ?? null);
        $this->assertSame('2099-07-12', $props['to'] ?? null);

        $this->assertReportSummary($props['report'] ?? []);

        $rows = $props['rows'] ?? [];
        $this->assertIsArray($rows);
        $this->assertCount(8, $rows);

        // Urut terbaru: created_at DESC.
        $createdAt = array_column($rows, 'created_at');
        $sorted = $createdAt;
        rsort($sorted, SORT_STRING);
        $this->assertSame($sorted, $createdAt);
        $this->assertSame('2099-07-12 23:59:59', $createdAt[0]);

        $sensitiveKeys = [
            'api_id',
            'api_log_order',
            'api_log_status',
            'api_order_id',
            'ip_address',
            'custom_comments',
            'custom_link',
            'next_refill',
            'next_cancel',
            'total_refund',
        ];

        $rowsById = [];
        foreach ($rows as $row) {
            $this->assertSame([
                'id',
                'created_at',
                'user',
                'service_id',
                'service_name',
                'target',
                'quantity',
                'price',
                'profit',
                'status',
            ], array_keys($row));

            $this->assertSame(['id', 'username'], array_keys($row['user'] ?? []));
            $this->assertSame($this->userId, $row['user']['id'] ?? null);
            $this->assertSame(self::USER_USERNAME, $row['user']['username'] ?? null);

            $this->assertNull($row['service_id']);
            $this->assertSame(self::ORDER_SERVICE_NAME, $row['service_name']);
            $this->assertStringStartsWith(self::ORDER_TARGET_PREFIX, $row['target']);

            $this->assertIsNumeric($row['quantity']);
            $this->assertIsNumeric($row['price']);
            $this->assertIsNumeric($row['profit']);
            $this->assertIsString($row['status']);

            foreach ($sensitiveKeys as $key) {
                $this->assertArrayNotHasKey($key, $row);
            }

            $rowsById[$row['id']] = $row;
        }

        $latest = $rowsById[$ids['canceled']] ?? null;
        $this->assertNotNull($latest);
        $this->assertSame('Canceled', $latest['status']);
        $this->assertSame(25.0, (float) $latest['price']);
        $this->assertSame(0.0, (float) $latest['profit']);

        $first = $rowsById[$ids['success_cap']] ?? null;
        $this->assertNotNull($first);
        $this->assertSame('Success', $first['status']);
        $this->assertSame(1000.0, (float) $first['price']);
        $this->assertSame(300.0, (float) $first['profit']);

        foreach ([$ids['success_lower'], $ids['pending'], $ids['in_progress'], $ids['processing'], $ids['partial'], $ids['error']] as $id) {
            $this->assertArrayHasKey($id, $rowsById);
        }
    }

    public function test_orders_report_handles_single_from_reversed_range_invalid_dates_and_aliases(): void
    {
        $ids = $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        $controller = app(OrderReportController::class);

        // Hanya `from` == satu hari penuh.
        $single = $this->makeRequest('/admin/orders/report', ['from' => '2099-07-12'], $this->owner);
        $singleResponse = $controller->report($single);
        $this->assertInstanceOf(InertiaResponse::class, $singleResponse);
        $singleProps = $singleResponse->toResponse($single)->getData(true)['props'] ?? [];

        $this->assertSame('2099-07-12', $singleProps['from'] ?? null);
        $this->assertNull($singleProps['to'] ?? null);
        $this->assertSame(3, $singleProps['report']['total']['total'] ?? null);
        $this->assertSame(175.0, (float) ($singleProps['report']['total']['price'] ?? 0));
        $this->assertSame(2, $singleProps['report']['failed']['total'] ?? null);
        $this->assertSame(150.0, (float) ($singleProps['report']['failed']['price'] ?? 0));
        $this->assertSame(0, $singleProps['report']['completed']['total'] ?? null);
        $this->assertSame(0.0, (float) ($singleProps['report']['completed']['profit'] ?? 0));
        $this->assertCount(3, $singleProps['rows'] ?? []);

        // Rentang terbalik ditukar.
        $reversed = $this->makeRequest('/admin/orders/report', [
            'from' => '2099-07-12',
            'to' => '2099-07-10',
        ], $this->owner);
        $reversedResponse = $controller->report($reversed);
        $this->assertInstanceOf(InertiaResponse::class, $reversedResponse);
        $reversedProps = $reversedResponse->toResponse($reversed)->getData(true)['props'] ?? [];

        $this->assertSame('2099-07-10', $reversedProps['from'] ?? null);
        $this->assertSame('2099-07-12', $reversedProps['to'] ?? null);
        $this->assertReportSummary($reversedProps['report'] ?? []);

        // Alias `start`/`end` didukung.
        $alias = $this->makeRequest('/admin/orders/report', [
            'start' => '2099-07-10',
            'end' => '2099-07-12',
        ], $this->owner);
        $aliasResponse = $controller->report($alias);
        $this->assertInstanceOf(InertiaResponse::class, $aliasResponse);
        $aliasProps = $aliasResponse->toResponse($alias)->getData(true)['props'] ?? [];

        $this->assertSame('2099-07-10', $aliasProps['from'] ?? null);
        $this->assertSame('2099-07-12', $aliasProps['to'] ?? null);
        $this->assertReportSummary($aliasProps['report'] ?? []);

        foreach ([
            ['from' => 'bukan-tanggal', 'to' => '2099-99-99'],
            ['from' => '2026-13-40', 'to' => 'x'],
            ['to' => '2099-07-10'],
        ] as $query) {
            $ignored = $this->makeRequest('/admin/orders/report', $query, $this->owner);
            $ignoredResponse = $controller->report($ignored);
            $this->assertInstanceOf(InertiaResponse::class, $ignoredResponse);
            $ignoredProps = $ignoredResponse->toResponse($ignored)->getData(true)['props'] ?? [];

            $this->assertArrayHasKey('from', $ignoredProps);
            $this->assertArrayHasKey('to', $ignoredProps);
            $this->assertNull($ignoredProps['from']);
            $this->assertNull($ignoredProps['to']);
            $this->assertGreaterThanOrEqual(8, $ignoredProps['report']['total']['total'] ?? 0);

            $rowIds = array_column($ignoredProps['rows'] ?? [], 'id');
            foreach ($ids as $id) {
                $this->assertContains($id, $rowIds);
            }
        }
    }

    public function test_orders_report_returns_json_for_page_parameter_or_json_request(): void
    {
        $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        $controller = app(OrderReportController::class);

        // `page=1` -> JSON walau request Inertia.
        $pageRequest = $this->makeRequest('/admin/orders/report', [
            'page' => 1,
            'from' => '2099-07-10',
            'to' => '2099-07-12',
        ], $this->owner);
        $pageResponse = $controller->report($pageRequest);

        $this->assertInstanceOf(JsonResponse::class, $pageResponse);
        $pagePayload = $pageResponse->getData(true);
        $this->assertTrue($pagePayload['status'] ?? null);
        $this->assertReportSummary($pagePayload['report'] ?? []);
        $this->assertIsArray($pagePayload['data'] ?? null);
        $this->assertCount(8, $pagePayload['data'] ?? []);
        $this->assertArrayHasKey(0, $pagePayload['data'] ?? []);

        // Request JSON biasa (getJson) tanpa `page` -> JSON.
        $jsonRequest = $this->makeRequest('/admin/orders/report', [
            'from' => '2099-07-10',
            'to' => '2099-07-12',
        ], $this->owner, ['HTTP_ACCEPT' => 'application/json']);
        $jsonResponse = $controller->report($jsonRequest);

        $this->assertInstanceOf(JsonResponse::class, $jsonResponse);
        $jsonPayload = $jsonResponse->getData(true);
        $this->assertTrue($jsonPayload['status'] ?? null);
        $this->assertReportSummary($jsonPayload['report'] ?? []);
        $this->assertIsArray($jsonPayload['data'] ?? null);
        $this->assertCount(8, $jsonPayload['data'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function assertReportSummary(array $report): void
    {
        $this->assertSame(['total', 'pending', 'processing', 'completed', 'failed'], array_keys($report));

        $this->assertSame(8, $report['total']['total'] ?? null);
        $this->assertSame(2575.0, (float) ($report['total']['price'] ?? 0));

        $this->assertSame(1, $report['pending']['total'] ?? null);
        $this->assertSame(400.0, (float) ($report['pending']['price'] ?? 0));

        $this->assertSame(2, $report['processing']['total'] ?? null);
        $this->assertSame(500.0, (float) ($report['processing']['price'] ?? 0));

        $this->assertSame(2, $report['completed']['total'] ?? null);
        $this->assertSame(1500.0, (float) ($report['completed']['price'] ?? 0));
        $this->assertSame(400.0, (float) ($report['completed']['profit'] ?? 0));

        $this->assertSame(2, $report['failed']['total'] ?? null);
        $this->assertSame(150.0, (float) ($report['failed']['price'] ?? 0));

        $this->assertIsInt($report['total']['total']);
        $this->assertIsInt($report['pending']['total']);
        $this->assertIsInt($report['processing']['total']);
        $this->assertIsInt($report['completed']['total']);
        $this->assertIsInt($report['failed']['total']);
    }

    /**
     * @return array<string, int>
     */
    private function seedOrderData(): array
    {
        $apiId = (int) (DB::table('api')->value('id') ?? 1);

        // Di luar rentang.
        $this->insertOrder(9999, 9999, 'Success', '2099-07-09 23:59:59', $apiId);
        $this->insertOrder(8888, 8888, 'Pending', '2099-07-13 00:00:00', $apiId);

        return [
            'success_cap' => $this->insertOrder(1000, 300, 'Success', '2099-07-10 00:00:00', $apiId),
            'success_lower' => $this->insertOrder(500, 100, 'success', '2099-07-10 12:00:00', $apiId),
            'pending' => $this->insertOrder(400, 0, 'Pending', '2099-07-10 13:00:00', $apiId),
            'in_progress' => $this->insertOrder(300, 50, 'In progress', '2099-07-11 09:00:00', $apiId),
            'processing' => $this->insertOrder(200, 20, 'Processing', '2099-07-11 10:00:00', $apiId),
            'partial' => $this->insertOrder(100, 10, 'Partial', '2099-07-12 10:00:00', $apiId),
            'error' => $this->insertOrder(50, -5, 'Error', '2099-07-12 11:00:00', $apiId),
            'canceled' => $this->insertOrder(25, 0, 'Canceled', '2099-07-12 23:59:59', $apiId),
        ];
    }

    private function insertOrder(float $price, float $profit, string $status, string $createdAt, int $apiId): int
    {
        return (int) DB::table('order_list')->insertGetId([
            'user_id' => $this->userId,
            'service_id' => null,
            'service' => self::ORDER_SERVICE_NAME,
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

    private function makeRequest(
        string $uri,
        array $query = [],
        ?Admin $admin = null,
        ?array $server = null,
    ): Request {
        $request = Request::create($uri, 'GET', $query, server: $server ?? ['HTTP_X_INERTIA' => 'true']);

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
            'full_name' => 'ZZ Orders Report Admin '.$level,
            'level' => $level,
        ]);

        return Admin::query()->where('username', $username)->firstOrFail();
    }

    private function makeUser(string $username): int
    {
        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Orders Report User',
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
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        // Jaring pengaman bila ada baris disposable tersisa tanpa user terkait.
        DB::table('order_list')
            ->where('target', 'like', self::ORDER_TARGET_PREFIX.'%')
            ->delete();
        DB::table('order_list')
            ->where('service', self::ORDER_SERVICE_NAME)
            ->delete();
        DB::table('admin')->whereIn('username', self::ADMIN_USERNAMES)->delete();
    }
}
