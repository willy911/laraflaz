<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DepositReportController;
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
 * Uji halaman admin Laporan Deposit gaya wuzzuser
 * (`admin/deposits/report`: ringkasan per status + maks. 500 transaksi
 * terbaru). WAJIB DB_DATABASE=fp_test_dev — test membuat data disposable
 * berawalan "zz_deposits_report_" / "ZZ-DEPREP-" dan selalu membersihkannya
 * di setUp/tearDown.
 */
class AdminDepositsReportTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_deposits_report_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_deposits_report_admin';

    private const USER_USERNAME = 'zz_deposits_report_user';

    private const DEPOSIT_REF_PREFIX = 'ZZ-DEPREP-';

    private const METHOD_NAME = 'ZZ-DEPREP-Method';

    /** @var list<string> */
    private const ADMIN_USERNAMES = [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME];

    private Admin $owner;

    private Admin $plainAdmin;

    private int $userId;

    private int $methodId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin deposits report tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->owner = $this->makeAdmin(self::OWNER_USERNAME, 'owner');
        $this->plainAdmin = $this->makeAdmin(self::PLAIN_ADMIN_USERNAME, 'admin');
        $this->userId = $this->makeUser(self::USER_USERNAME);
        $this->methodId = $this->makeMethod(self::METHOD_NAME);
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

    public function test_owner_deposit_report_returns_summary_rows_and_safe_field_mapping(): void
    {
        $this->seedDepositData();
        $this->actingAs($this->owner, 'admin');

        $request = $this->makeRequest('/admin/deposits/report', [
            'from' => '2099-08-10',
            'to' => '2099-08-12',
        ], $this->owner);

        $response = app(DepositReportController::class)->report($request);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('admin/reports/DepositsReport', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertSame('2099-08-10', $props['from'] ?? null);
        $this->assertSame('2099-08-12', $props['to'] ?? null);

        $this->assertSame([
            'total' => ['total' => 6, 'amount' => 18300.0],
            'pending' => ['total' => 1, 'amount' => 2000.0],
            'success' => ['total' => 2, 'amount' => 12500.0],
            'failed' => ['total' => 2, 'amount' => 3700.0],
        ], $this->normalizeReport($props['report'] ?? []));

        $rows = $props['rows'] ?? [];
        $this->assertIsArray($rows);
        $this->assertCount(6, $rows);

        $expectedRows = [
            [
                'created_at' => '2099-08-12 23:59:59',
                'user_id' => $this->userId,
                'username' => self::USER_USERNAME,
                'payment_method_name' => self::METHOD_NAME,
                'amount' => 100.0,
                'status' => 'Unknown',
            ],
            [
                'created_at' => '2099-08-11 11:00:00',
                'user_id' => $this->userId,
                'username' => self::USER_USERNAME,
                'payment_method_name' => self::METHOD_NAME,
                'amount' => 700.0,
                'status' => 'Expired',
            ],
            [
                'created_at' => '2099-08-11 10:00:00',
                'user_id' => $this->userId,
                'username' => self::USER_USERNAME,
                'payment_method_name' => self::METHOD_NAME,
                'amount' => 2500.0,
                'status' => 'success',
            ],
            [
                'created_at' => '2099-08-10 09:00:00',
                'user_id' => $this->userId,
                'username' => self::USER_USERNAME,
                'payment_method_name' => self::METHOD_NAME,
                'amount' => 3000.0,
                'status' => 'Canceled',
            ],
            [
                'created_at' => '2099-08-10 08:00:00',
                'user_id' => $this->userId,
                'username' => self::USER_USERNAME,
                'payment_method_name' => self::METHOD_NAME,
                'amount' => 2000.0,
                'status' => 'Pending',
            ],
            [
                'created_at' => '2099-08-10 00:00:00',
                'user_id' => $this->userId,
                'username' => self::USER_USERNAME,
                'payment_method_name' => self::METHOD_NAME,
                'amount' => 10000.0,
                'status' => 'Success',
            ],
        ];

        $this->assertSame($expectedRows, $this->normalizeRows($rows));

        foreach ($rows as $row) {
            $this->assertIsInt($row['id']);
            $this->assertSame(
                ['id', 'created_at', 'user', 'payment_method_name', 'amount', 'status'],
                array_keys($row),
            );
            $this->assertSame(['id', 'username'], array_keys($row['user']));

            foreach ([
                'reference',
                'phone_number',
                'payment_gateway',
                'payment_gateway_response',
                'payment_gateway_callback',
                'balance',
            ] as $forbidden) {
                $this->assertArrayNotHasKey($forbidden, $row);
            }
        }
    }

    public function test_single_from_filters_one_full_day_and_to_only_is_ignored(): void
    {
        $this->seedDepositData();
        $this->actingAs($this->owner, 'admin');

        $fromOnly = $this->makeRequest('/admin/deposits/report', [
            'from' => '2099-08-11',
        ], $this->owner);
        $response = app(DepositReportController::class)->report($fromOnly);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $props = $response->toResponse($fromOnly)->getData(true)['props'] ?? [];
        $this->assertSame('2099-08-11', $props['from'] ?? null);
        $this->assertNull($props['to'] ?? null);

        $this->assertSame([
            'total' => ['total' => 2, 'amount' => 3200.0],
            'pending' => ['total' => 0, 'amount' => 0.0],
            'success' => ['total' => 1, 'amount' => 2500.0],
            'failed' => ['total' => 1, 'amount' => 700.0],
        ], $this->normalizeReport($props['report'] ?? []));

        $rows = $props['rows'] ?? [];
        $this->assertCount(2, $rows);
        $this->assertSame(['Expired', 'success'], array_column($rows, 'status'));
        $this->assertSame(['2099-08-11 11:00:00', '2099-08-11 10:00:00'], array_column($rows, 'created_at'));

        // Hanya `to` tanpa `from`: filter diabaikan, hasil sama dengan
        // request baseline tanpa query (tidak bergantung data global tetap).
        $baseline = $this->fetchReportProps([]);
        $this->assertNull($baseline['from'] ?? null);
        $this->assertNull($baseline['to'] ?? null);
        $this->assertSeededRowsPresent($baseline['rows'] ?? []);

        $toOnly = $this->fetchReportProps(['to' => '2099-08-12']);
        $this->assertNull($toOnly['from'] ?? null);
        $this->assertNull($toOnly['to'] ?? null);
        $this->assertSame(
            $this->normalizeReport($baseline['report'] ?? []),
            $this->normalizeReport($toOnly['report'] ?? []),
        );
        $this->assertCount(count($baseline['rows'] ?? []), $toOnly['rows'] ?? []);
        $this->assertSeededRowsPresent($toOnly['rows'] ?? []);
    }

    public function test_reversed_dates_are_swapped_and_start_end_aliases_are_supported(): void
    {
        $this->seedDepositData();
        $this->actingAs($this->owner, 'admin');

        $reversed = $this->makeRequest('/admin/deposits/report', [
            'from' => '2099-08-12',
            'to' => '2099-08-10',
        ], $this->owner);
        $response = app(DepositReportController::class)->report($reversed);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $props = $response->toResponse($reversed)->getData(true)['props'] ?? [];
        $this->assertSame('2099-08-10', $props['from'] ?? null);
        $this->assertSame('2099-08-12', $props['to'] ?? null);
        $this->assertSame([
            'total' => ['total' => 6, 'amount' => 18300.0],
            'pending' => ['total' => 1, 'amount' => 2000.0],
            'success' => ['total' => 2, 'amount' => 12500.0],
            'failed' => ['total' => 2, 'amount' => 3700.0],
        ], $this->normalizeReport($props['report'] ?? []));

        $aliased = $this->makeRequest('/admin/deposits/report', [
            'start' => '2099-08-10',
            'end' => '2099-08-12',
        ], $this->owner);
        $response = app(DepositReportController::class)->report($aliased);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $props = $response->toResponse($aliased)->getData(true)['props'] ?? [];
        $this->assertSame('2099-08-10', $props['from'] ?? null);
        $this->assertSame('2099-08-12', $props['to'] ?? null);
        $this->assertSame([
            'total' => ['total' => 6, 'amount' => 18300.0],
            'pending' => ['total' => 1, 'amount' => 2000.0],
            'success' => ['total' => 2, 'amount' => 12500.0],
            'failed' => ['total' => 2, 'amount' => 3700.0],
        ], $this->normalizeReport($props['report'] ?? []));
        $this->assertCount(6, $props['rows'] ?? []);
    }

    public function test_invalid_or_empty_dates_are_ignored(): void
    {
        $this->seedDepositData();
        $this->actingAs($this->owner, 'admin');

        // Baseline tanpa query: kasus tanggal invalid/kosong harus identik
        // dengan baseline, bukan angka global yang di-hardcode.
        $baseline = $this->fetchReportProps([]);
        $this->assertNull($baseline['from'] ?? null);
        $this->assertNull($baseline['to'] ?? null);
        $this->assertSeededRowsPresent($baseline['rows'] ?? []);

        foreach ([
            ['from' => '2099-13-40', 'to' => 'bukan-tanggal'],
            ['from' => '', 'to' => ''],
        ] as $query) {
            $props = $this->fetchReportProps($query);

            $this->assertNull($props['from'] ?? null);
            $this->assertNull($props['to'] ?? null);
            $this->assertSame(
                $this->normalizeReport($baseline['report'] ?? []),
                $this->normalizeReport($props['report'] ?? []),
            );
            $this->assertCount(count($baseline['rows'] ?? []), $props['rows'] ?? []);
            $this->assertSeededRowsPresent($props['rows'] ?? []);
        }
    }

    public function test_owner_deposit_report_returns_json_for_page_or_json_requests(): void
    {
        $this->seedDepositData();
        $this->actingAs($this->owner, 'admin');

        $pageRequest = $this->makeRequest('/admin/deposits/report', [
            'page' => 1,
            'from' => '2099-08-10',
            'to' => '2099-08-12',
        ], $this->owner);
        $response = app(DepositReportController::class)->report($pageRequest);

        $this->assertInstanceOf(JsonResponse::class, $response);

        $payload = $response->getData(true);
        $this->assertTrue($payload['status'] ?? null);
        $this->assertSame([
            'total' => ['total' => 6, 'amount' => 18300.0],
            'pending' => ['total' => 1, 'amount' => 2000.0],
            'success' => ['total' => 2, 'amount' => 12500.0],
            'failed' => ['total' => 2, 'amount' => 3700.0],
        ], $this->normalizeReport($payload['report'] ?? []));
        $this->assertCount(6, $payload['data'] ?? []);
        $this->assertSame('Unknown', $payload['data'][0]['status'] ?? null);

        $jsonRequest = Request::create('/admin/deposits/report', 'GET', [
            'from' => '2099-08-10',
            'to' => '2099-08-12',
        ], server: ['HTTP_ACCEPT' => 'application/json']);
        $jsonRequest->setUserResolver(fn () => $this->owner);

        $response = app(DepositReportController::class)->report($jsonRequest);
        $this->assertInstanceOf(JsonResponse::class, $response);

        $payload = $response->getData(true);
        $this->assertTrue($payload['status'] ?? null);
        $this->assertCount(6, $payload['data'] ?? []);
        $this->assertSame(18300.0, (float) ($payload['report']['total']['amount'] ?? 0));
    }

    public function test_non_owner_deposit_report_is_redirected_while_legacy_index_stays_accessible(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $request = $this->makeRequest('/admin/deposits/report', [
            'from' => '2099-08-10',
            'to' => '2099-08-12',
        ], $this->plainAdmin);

        $response = app(DepositReportController::class)->report($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin', $response->getTargetUrl());

        $session = $response->getSession();
        $this->assertNotNull($session, 'Redirect non-owner harus membawa flash session.');
        $this->assertSame(
            'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.',
            $session->get('responseError'),
        );

        // Legacy /admin/deposit/report tetap boleh diakses admin non-owner.
        $legacyRequest = $this->makeRequest('/admin/deposit/report', [
            'start' => '2099-08-10',
            'end' => '2099-08-12',
        ], $this->plainAdmin);

        $legacyResponse = app(DepositReportController::class)->index($legacyRequest);

        $this->assertInstanceOf(InertiaResponse::class, $legacyResponse);
        $legacyPayload = $legacyResponse->toResponse($legacyRequest)->getData(true);
        $this->assertSame('admin/reports/DepositReport', $legacyPayload['component'] ?? null);
    }

    private function seedDepositData(): void
    {
        // Di luar rentang 2099-08-10..2099-08-12.
        $this->insertDeposit(50000, 'Success', '2099-08-09 23:59:59');
        $this->insertDeposit(60000, 'Pending', '2099-08-13 00:00:00');

        // Dalam rentang (termasuk batas awal & akhir hari).
        $this->insertDeposit(10000, 'Success', '2099-08-10 00:00:00');
        $this->insertDeposit(2000, 'Pending', '2099-08-10 08:00:00');
        $this->insertDeposit(3000, 'Canceled', '2099-08-10 09:00:00');
        $this->insertDeposit(2500, 'success', '2099-08-11 10:00:00');
        $this->insertDeposit(700, 'Expired', '2099-08-11 11:00:00');
        $this->insertDeposit(100, 'Unknown', '2099-08-12 23:59:59');
    }

    private function insertDeposit(float $amount, string $status, string $createdAt): void
    {
        DB::table('deposit')->insert([
            'user_id' => $this->userId,
            'deposit_method_id' => $this->methodId,
            'amount' => $amount,
            'balance' => $amount,
            'status' => $status,
            'reference' => self::DEPOSIT_REF_PREFIX.Str::random(16),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function normalizeReport(array $report): array
    {
        $normalized = [];

        foreach (['total', 'pending', 'success', 'failed'] as $key) {
            $normalized[$key] = [
                'total' => (int) ($report[$key]['total'] ?? 0),
                'amount' => (float) ($report[$key]['amount'] ?? 0),
            ];
        }

        return $normalized;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function normalizeRows(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'created_at' => (string) ($row['created_at'] ?? ''),
            'user_id' => (int) ($row['user']['id'] ?? 0),
            'username' => $row['user']['username'] ?? null,
            'payment_method_name' => $row['payment_method_name'] ?? null,
            'amount' => (float) ($row['amount'] ?? 0),
            'status' => (string) ($row['status'] ?? ''),
        ], $rows);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function fetchReportProps(array $query): array
    {
        $request = $this->makeRequest('/admin/deposits/report', $query, $this->owner);
        $response = app(DepositReportController::class)->report($request);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        return $response->toResponse($request)->getData(true)['props'] ?? [];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function assertSeededRowsPresent(array $rows): void
    {
        $found = false;

        foreach ($rows as $row) {
            if (($row['status'] ?? null) === 'Unknown'
                && (float) ($row['amount'] ?? 0) === 100.0
                && ($row['created_at'] ?? null) === '2099-08-12 23:59:59') {
                $found = true;
                break;
            }
        }

        $this->assertTrue($found, 'Data seed 2099-08-12 harus muncul di rows.');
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
            'full_name' => 'ZZ Deposits Report Admin '.$level,
            'level' => $level,
        ]);

        return Admin::query()->where('username', $username)->firstOrFail();
    }

    private function makeUser(string $username): int
    {
        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Deposits Report User',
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

    private function makeMethod(string $name): int
    {
        return (int) DB::table('deposit_method')->insertGetId([
            'image' => null,
            'name' => $name,
            'type' => 'direct',
            'category' => 'bank',
            'rate' => 1.0,
            'description' => 'ZZ Deposits Report fixture',
            'min_deposit' => 1.0,
            'payment_gateway' => null,
            'payment_gateway_code' => null,
            'status' => 1,
        ]);
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', self::USER_USERNAME)
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        // Jaring pengaman bila ada baris disposable tersisa tanpa user terkait.
        DB::table('deposit')->where('reference', 'like', self::DEPOSIT_REF_PREFIX.'%')->delete();
        DB::table('deposit_method')->where('name', 'like', self::DEPOSIT_REF_PREFIX.'%')->delete();
        DB::table('admin')->whereIn('username', self::ADMIN_USERNAMES)->delete();
    }
}
