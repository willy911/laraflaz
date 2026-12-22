<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ProfitLossController;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Uji halaman admin Laporan Laba Rugi (port wuzzuser admin/profit-loss)
 * dengan memanggil controller langsung. WAJIB DB_DATABASE=fp_test_dev — test
 * membuat data disposable berawalan "zz_pl_" / "ZZ-PL-" dan selalu
 * membersihkannya di setUp/tearDown.
 */
class AdminProfitLossTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_pl_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_pl_admin';

    private const USER_USERNAME = 'zz_pl_user';

    private const ORDER_TARGET_PREFIX = 'ZZ-PL-';

    /** @var list<string> */
    private const ADMIN_USERNAMES = [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME];

    private Admin $owner;

    private Admin $plainAdmin;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin profit-loss tests require DB_DATABASE=fp_test_dev.');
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

    public function test_owner_profit_loss_report_aggregates_success_and_completed_for_range(): void
    {
        $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        $request = $this->makeRequest('/admin/profit-loss', [
            'filter' => [
                'created_at' => [
                    'start' => '2099-06-01',
                    'end' => '2099-06-02',
                ],
            ],
        ], $this->owner);

        $response = app(ProfitLossController::class)->index($request);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('admin/reports/ProfitLoss', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertSame('2099-06-01', $props['start'] ?? null);
        $this->assertSame('2099-06-02', $props['end'] ?? null);

        $report = $props['report'] ?? [];
        $this->assertIsArray($report);

        $summary = $report['summary'] ?? [];
        $this->assertSame(3500.0, (float) ($summary['revenue'] ?? 0));
        $this->assertSame(2400.0, (float) ($summary['modal'] ?? 0));
        $this->assertSame(1100.0, (float) ($summary['profit'] ?? 0));
        $this->assertSame(31.43, (float) ($summary['margin'] ?? 0));
        $this->assertSame(3, $summary['transactions'] ?? null);
        $this->assertIsInt($summary['transactions']);
        $this->assertIsNumeric($summary['revenue']);
        $this->assertIsNumeric($summary['modal']);
        $this->assertIsNumeric($summary['profit']);
        $this->assertIsNumeric($summary['margin']);

        $perDay = $report['per_day'] ?? [];
        $this->assertSame([
            [
                'date' => '2099-06-01',
                'orders' => 1,
                'revenue' => 1000.0,
                'modal' => 700.0,
                'profit' => 300.0,
                'margin' => 30.0,
            ],
            [
                'date' => '2099-06-02',
                'orders' => 2,
                'revenue' => 2500.0,
                'modal' => 1700.0,
                'profit' => 800.0,
                'margin' => 32.0,
            ],
        ], array_map(function (array $row): array {
            return [
                'date' => $row['date'],
                'orders' => $row['orders'],
                'revenue' => (float) $row['revenue'],
                'modal' => (float) $row['modal'],
                'profit' => (float) $row['profit'],
                'margin' => (float) $row['margin'],
            ];
        }, $perDay));
    }

    public function test_alias_start_end_query_and_single_day_start_only(): void
    {
        $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        // Alias query start/end.
        $alias = $this->makeRequest('/admin/profit-loss', [
            'start' => '2099-06-01',
            'end' => '2099-06-02',
        ], $this->owner);

        $aliasResponse = app(ProfitLossController::class)->index($alias);
        $this->assertInstanceOf(InertiaResponse::class, $aliasResponse);

        $aliasProps = $aliasResponse->toResponse($alias)->getData(true)['props'] ?? [];
        $this->assertSame('2099-06-01', $aliasProps['start'] ?? null);
        $this->assertSame('2099-06-02', $aliasProps['end'] ?? null);
        $this->assertSame(3500.0, (float) ($aliasProps['report']['summary']['revenue'] ?? 0));
        $this->assertCount(2, $aliasProps['report']['per_day'] ?? []);

        // Hanya start valid: filter satu hari.
        $single = $this->makeRequest('/admin/profit-loss', [
            'start' => '2099-06-01',
        ], $this->owner);

        $singleResponse = app(ProfitLossController::class)->index($single);
        $this->assertInstanceOf(InertiaResponse::class, $singleResponse);

        $singleProps = $singleResponse->toResponse($single)->getData(true)['props'] ?? [];
        $this->assertSame('2099-06-01', $singleProps['start'] ?? null);
        $this->assertNull($singleProps['end'] ?? null);

        $singleDays = $singleProps['report']['per_day'] ?? [];
        $this->assertCount(1, $singleDays);
        $this->assertSame('2099-06-01', $singleDays[0]['date'] ?? null);
        $this->assertSame(1, $singleDays[0]['orders'] ?? null);
        $this->assertSame(1000.0, (float) ($singleDays[0]['revenue'] ?? 0));
        $this->assertSame(300.0, (float) ($singleDays[0]['profit'] ?? 0));
        $this->assertSame(1, $singleProps['report']['summary']['transactions'] ?? null);
    }

    public function test_reversed_range_is_swapped_and_invalid_date_falls_back_to_all_time(): void
    {
        $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        $reversed = $this->makeRequest('/admin/profit-loss', [
            'start' => '2099-06-02',
            'end' => '2099-06-01',
        ], $this->owner);

        $reversedResponse = app(ProfitLossController::class)->index($reversed);
        $this->assertInstanceOf(InertiaResponse::class, $reversedResponse);

        $reversedProps = $reversedResponse->toResponse($reversed)->getData(true)['props'] ?? [];
        $this->assertSame('2099-06-01', $reversedProps['start'] ?? null);
        $this->assertSame('2099-06-02', $reversedProps['end'] ?? null);
        $this->assertSame(3500.0, (float) ($reversedProps['report']['summary']['revenue'] ?? 0));
        $this->assertSame(
            ['2099-06-01', '2099-06-02'],
            array_column($reversedProps['report']['per_day'] ?? [], 'date'),
        );

        // Invalid date = null -> tanpa filter (semua waktu).
        $invalid = $this->makeRequest('/admin/profit-loss', [
            'start' => 'bukan-tanggal',
            'end' => '2099-99-99',
        ], $this->owner);

        $invalidResponse = app(ProfitLossController::class)->index($invalid);
        $this->assertInstanceOf(InertiaResponse::class, $invalidResponse);

        $invalidProps = $invalidResponse->toResponse($invalid)->getData(true)['props'] ?? [];
        $this->assertNull($invalidProps['start'] ?? null);
        $this->assertNull($invalidProps['end'] ?? null);

        $noFilter = $this->makeRequest('/admin/profit-loss', [], $this->owner);
        $noFilterResponse = app(ProfitLossController::class)->index($noFilter);
        $this->assertInstanceOf(InertiaResponse::class, $noFilterResponse);

        $noFilterProps = $noFilterResponse->toResponse($noFilter)->getData(true)['props'] ?? [];

        // Bandingkan dengan agregat aktual DB (jangan hardcode total global).
        $actual = DB::table('order_list')
            ->whereRaw("LOWER(TRIM(status)) IN ('success', 'completed')")
            ->selectRaw('COUNT(*) AS transactions')
            ->selectRaw('COALESCE(SUM(price), 0) AS revenue')
            ->selectRaw('COALESCE(SUM(price - profit), 0) AS modal')
            ->selectRaw('COALESCE(SUM(profit), 0) AS profit')
            ->first();

        $actualRevenue = round((float) $actual->revenue, 2);
        $actualProfit = round((float) $actual->profit, 2);

        foreach ([$invalidProps, $noFilterProps] as $props) {
            $summary = $props['report']['summary'] ?? [];
            $this->assertSame((int) $actual->transactions, $summary['transactions'] ?? null);
            $this->assertSame($actualRevenue, (float) ($summary['revenue'] ?? 0));
            $this->assertSame(round((float) $actual->modal, 2), (float) ($summary['modal'] ?? 0));
            $this->assertSame($actualProfit, (float) ($summary['profit'] ?? 0));
            $this->assertSame(
                $actualRevenue > 0 ? round($actualProfit / $actualRevenue * 100, 2) : 0.0,
                (float) ($summary['margin'] ?? 0),
            );
        }
    }

    public function test_json_page_returns_status_and_report_data(): void
    {
        $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        $request = $this->makeRequest('/admin/profit-loss', [
            'page' => 1,
            'filter' => [
                'created_at' => [
                    'start' => '2099-06-01',
                    'end' => '2099-06-02',
                ],
            ],
        ], $this->owner);

        $response = app(ProfitLossController::class)->index($request);

        $this->assertInstanceOf(JsonResponse::class, $response);

        $payload = $response->getData(true);
        $this->assertTrue($payload['status'] ?? null);

        $summary = $payload['data']['summary'] ?? [];
        $this->assertSame(3500.0, (float) ($summary['revenue'] ?? 0));
        $this->assertSame(2400.0, (float) ($summary['modal'] ?? 0));
        $this->assertSame(1100.0, (float) ($summary['profit'] ?? 0));
        $this->assertSame(31.43, (float) ($summary['margin'] ?? 0));
        $this->assertSame(3, $summary['transactions'] ?? null);
        $this->assertCount(2, $payload['data']['per_day'] ?? []);
    }

    public function test_non_owner_is_redirected_to_admin_with_error_flash_on_index_and_export(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $indexRequest = $this->makeRequest('/admin/profit-loss', [], $this->plainAdmin);
        $indexResponse = app(ProfitLossController::class)->index($indexRequest);

        $this->assertInstanceOf(RedirectResponse::class, $indexResponse);
        $this->assertStringEndsWith('/admin', $indexResponse->getTargetUrl());

        $session = $indexResponse->getSession();
        $this->assertNotNull($session, 'Redirect non-owner harus membawa flash session.');
        $this->assertSame(
            'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.',
            $session->get('responseError'),
        );

        $exportRequest = $this->makeRequest('/admin/profit-loss/export', [], $this->plainAdmin);
        $exportResponse = app(ProfitLossController::class)->export($exportRequest);

        $this->assertInstanceOf(RedirectResponse::class, $exportResponse);
        $this->assertStringEndsWith('/admin', $exportResponse->getTargetUrl());

        $exportSession = $exportResponse->getSession();
        $this->assertNotNull($exportSession, 'Redirect non-owner export harus membawa flash session.');
        $this->assertSame(
            'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.',
            $exportSession->get('responseError'),
        );
    }

    public function test_owner_export_streams_csv_with_header_and_total_row(): void
    {
        $this->seedOrderData();

        $this->actingAs($this->owner, 'admin');

        $request = $this->makeRequest('/admin/profit-loss/export', [
            'start' => '2099-06-01',
            'end' => '2099-06-02',
        ], $this->owner);

        $response = app(ProfitLossController::class)->export($request);

        $this->assertInstanceOf(StreamedResponse::class, $response);

        $disposition = (string) $response->headers->get('content-disposition');
        $this->assertStringContainsString('profit-loss-', $disposition);
        $this->assertStringContainsString('.csv', $disposition);

        $this->assertStringContainsString(
            'text/csv',
            (string) $response->headers->get('content-type'),
        );

        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);

        $lines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', substr($csv, 3)) ?: [],
            fn (string $line): bool => trim($line) !== '',
        ));

        $this->assertGreaterThanOrEqual(4, count($lines));

        // Parse dengan str_getcsv agar quoting field berspasi (mis. "Jumlah Pesanan",
        // "Margin (%)") tetap diterima sebagai CSV valid.
        $this->assertSame(
            ['Tanggal', 'Jumlah Pesanan', 'Pendapatan', 'Modal', 'Laba', 'Margin (%)'],
            str_getcsv($lines[0]),
        );
        $this->assertSame(
            ['2099-06-01', '1', '1000.00', '700.00', '300.00', '30.00'],
            str_getcsv($lines[1]),
        );
        $this->assertSame(
            ['2099-06-02', '2', '2500.00', '1700.00', '800.00', '32.00'],
            str_getcsv($lines[2]),
        );
        $this->assertSame(
            ['TOTAL', '3', '3500.00', '2400.00', '1100.00', '31.43'],
            str_getcsv($lines[3]),
        );
    }

    private function seedOrderData(): void
    {
        $apiId = (int) (DB::table('api')->value('id') ?? 1);

        // Di luar rentang.
        $this->insertOrder(5000, 1500, 'Success', '2099-05-31 23:59:59', $apiId);
        $this->insertOrder(7000, 2100, 'Success', '2099-06-04 00:00:00', $apiId);

        // Dalam rentang 2099-06-01..2099-06-02.
        $this->insertOrder(1000, 300, 'Success', '2099-06-01 08:00:00', $apiId);
        // Status non-sukses dengan angka besar: wajib dikecualikan.
        $this->insertOrder(8888, 8888, 'Pending', '2099-06-01 09:00:00', $apiId);
        $this->insertOrder(9999, 9999, 'Error', '2099-06-01 10:00:00', $apiId);

        $this->insertOrder(2000, 700, 'success', '2099-06-02 00:00:00', $apiId);
        $this->insertOrder(500, 100, 'completed', '2099-06-02 23:59:59', $apiId);
        $this->insertOrder(7777, 7777, 'Partial', '2099-06-02 12:00:00', $apiId);
    }

    private function insertOrder(float $price, float $profit, string $status, string $createdAt, int $apiId): void
    {
        DB::table('order_list')->insert([
            'user_id' => $this->userId,
            'service_id' => null,
            'service' => 'ZZ PL Service',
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
            'full_name' => 'ZZ PL Admin '.$level,
            'level' => $level,
        ]);

        return Admin::query()->where('username', $username)->firstOrFail();
    }

    private function makeUser(string $username): int
    {
        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ PL User',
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
        DB::table('order_list')->where('target', 'like', self::ORDER_TARGET_PREFIX.'%')->delete();
        DB::table('admin')->whereIn('username', self::ADMIN_USERNAMES)->delete();
    }
}
