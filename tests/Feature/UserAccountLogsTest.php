<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use Throwable;

/**
 * Uji halaman terpisah log milik user login:
 * - GET /user/log-login (alias /user/log_login) -> user/profile/login-logs
 * - GET /user/log-balance-usage (alias /user/log_balance_usage)
 *   -> user/profile/balance-logs
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev (cek env + DATABASE()
 * aktual). User disposable berprefix `zz_ulog_test` beserta log_login_user
 * dan log_balance_usage miliknya dibuat per test dan selalu dibersihkan di
 * tearDown, termasuk bila test gagal. Tidak pernah menulis ke database lain.
 */
class UserAccountLogsTest extends TestCase
{
    private const PREFIX = 'zz_ulog_test';

    private const LOGIN_KEYS = ['id', 'ip_address', 'user_agent', 'created_at'];

    private const BALANCE_KEYS = [
        'id', 'type', 'category', 'amount', 'beginning_balance',
        'last_balance', 'description', 'created_at',
    ];

    private const CATEGORIES = [
        'place order' => 'PLACE ORDER',
        'deposit' => 'DEPOSIT',
        'refund order' => 'REFUND ORDER',
        'refferal' => 'REFFERAL',
    ];

    private ?User $userA = null;

    private ?User $userB = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('User account log tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'log_login_user', 'log_balance_usage'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('User account log tests require the fp_test_dev '.$table.' table.');
            }
        }

        // Komponen React log dibuat worker frontend terpisah; test backend
        // tidak butuh asset Vite agar request HTTP tetap merender props Inertia.
        $this->withoutVite();

        $this->cleanupDisposableData();
        $this->userA = $this->makeTestUser('a');
        $this->userB = $this->makeTestUser('b');
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            $this->userA = null;
            $this->userB = null;
            parent::tearDown();
        }
    }

    public function test_routes_are_registered_under_expected_paths_and_names(): void
    {
        $this->assertSame('/user/log-login', parse_url(route('user.log-login.index'), PHP_URL_PATH));
        $this->assertSame('/user/log_login', parse_url(route('user.log-login.legacy'), PHP_URL_PATH));
        $this->assertSame('/user/log-balance-usage', parse_url(route('user.log-balance-usage.index'), PHP_URL_PATH));
        $this->assertSame('/user/log_balance_usage', parse_url(route('user.log-balance-usage.legacy'), PHP_URL_PATH));
    }

    public function test_login_logs_index_and_legacy_alias_return_only_own_logs_with_contract_props(): void
    {
        $olderId = $this->insertLoginLog($this->userA->id, [
            'ip_address' => '10.0.0.1',
            'user_agent' => 'ZZ Ulog Agent Old',
            'created_at' => now()->subMinutes(10)->toDateTimeString(),
        ]);
        $newerId = $this->insertLoginLog($this->userA->id, [
            'ip_address' => '127.0.0.1',
            'user_agent' => 'ZZ Ulog Agent New',
            'created_at' => now()->toDateTimeString(),
        ]);
        $otherId = $this->insertLoginLog($this->userB->id, [
            'ip_address' => '203.0.113.99',
            'user_agent' => 'ZZ Ulog Agent Other User',
            'created_at' => now()->toDateTimeString(),
        ]);

        foreach (['/user/log-login', '/user/log_login'] as $uri) {
            $this->actingAs($this->userA, 'web')
                ->get($uri)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('user/profile/login-logs')
                    ->where('filters.rows', '10')
                    ->where('filters.start_date', '')
                    ->where('filters.end_date', '')
                    ->where('filters.search', '')
                    ->where('rowsOptions', [10, 25, 50, 100])
                    ->where('logs.total', 2)
                    ->where('logs.per_page', 10)
                    ->where('logs.current_page', 1)
                    ->where('logs.last_page', 1)
                    ->where('logs.data', function ($data) use ($newerId, $olderId, $otherId): bool {
                        $rows = $this->rowsFromProps($data);
                        $this->assertCount(2, $rows);

                        $ids = array_map(fn (array $row): int => $row['id'], $rows);
                        $this->assertSame([$newerId, $olderId], $ids, 'Log login harus urut id DESC milik sendiri.');
                        $this->assertNotContains($otherId, $ids);

                        foreach ($rows as $row) {
                            $this->assertSame(self::LOGIN_KEYS, array_keys($row));
                            $this->assertIsInt($row['id']);
                            $this->assertTrue($row['ip_address'] === null || is_string($row['ip_address']));
                            $this->assertTrue($row['user_agent'] === null || is_string($row['user_agent']));
                            $this->assertArrayHasKey('created_at', $row);
                            $this->assertArrayNotHasKey('user_id', $row);
                        }

                        $this->assertSame('10.0.0.1', $rows[1]['ip_address']);
                        $this->assertSame('ZZ Ulog Agent Old', $rows[1]['user_agent']);
                        $this->assertSame('127.0.0.1', $rows[0]['ip_address']);
                        $this->assertSame('ZZ Ulog Agent New', $rows[0]['user_agent']);

                        return true;
                    }));

        }
    }

    public function test_balance_logs_index_and_legacy_alias_return_only_own_logs_with_contract_props(): void
    {
        $olderId = $this->insertBalanceLog($this->userA->id, [
            'type' => 'plus',
            'category' => 'deposit',
            'amount' => 1234.56,
            'beginning_balance' => 100.25,
            'last_balance' => 1334.81,
            'description' => 'ZZ Ulog Balance Old',
            'created_at' => now()->subMinutes(10)->toDateTimeString(),
        ]);
        $newerId = $this->insertBalanceLog($this->userA->id, [
            'type' => 'minus',
            'category' => 'place order',
            'amount' => 2500.75,
            'beginning_balance' => 1334.81,
            'last_balance' => -1165.94,
            'description' => 'ZZ Ulog Balance New',
            'created_at' => now()->toDateTimeString(),
        ]);
        $otherId = $this->insertBalanceLog($this->userB->id, [
            'type' => 'plus',
            'category' => 'deposit',
            'amount' => 777777.77,
            'beginning_balance' => 0.0,
            'last_balance' => 777777.77,
            'description' => 'ZZ Ulog Balance Other User',
            'created_at' => now()->toDateTimeString(),
        ]);

        foreach (['/user/log-balance-usage', '/user/log_balance_usage'] as $uri) {
            $this->actingAs($this->userA, 'web')
                ->get($uri)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('user/profile/balance-logs')
                    ->where('filters.rows', '10')
                    ->where('filters.start_date', '')
                    ->where('filters.end_date', '')
                    ->where('filters.search', '')
                    ->where('filters.category', '')
                    ->where('rowsOptions', [10, 25, 50, 100])
                    ->where('categories', self::CATEGORIES)
                    ->where('logs.total', 2)
                    ->where('logs.per_page', 10)
                    ->where('logs.current_page', 1)
                    ->where('logs.last_page', 1)
                    ->where('logs.data', function ($data) use ($newerId, $olderId, $otherId): bool {
                        $rows = $this->rowsFromProps($data);
                        $this->assertCount(2, $rows);

                        $ids = array_map(fn (array $row): int => $row['id'], $rows);
                        $this->assertSame([$newerId, $olderId], $ids, 'Log saldo harus urut id DESC milik sendiri.');
                        $this->assertNotContains($otherId, $ids);

                        foreach ($rows as $row) {
                            $this->assertSame(self::BALANCE_KEYS, array_keys($row));
                            $this->assertIsInt($row['id']);
                            $this->assertIsFloat($row['amount']);
                            $this->assertIsFloat($row['beginning_balance']);
                            $this->assertIsFloat($row['last_balance']);
                            $this->assertArrayNotHasKey('user_id', $row);
                        }

                        $this->assertSame('minus', $rows[0]['type']);
                        $this->assertSame('place order', $rows[0]['category']);
                        $this->assertSame(2500.75, $rows[0]['amount']);
                        $this->assertSame('ZZ Ulog Balance New', $rows[0]['description']);
                        $this->assertSame('plus', $rows[1]['type']);
                        $this->assertSame(1234.56, $rows[1]['amount']);

                        return true;
                    }));

        }
    }

    public function test_login_logs_filter_rows_and_search_are_scoped_to_authenticated_user(): void
    {
        $token = Str::lower(Str::random(10));
        $otherToken = Str::lower(Str::random(10));

        $ipMatchId = $this->insertLoginLog($this->userA->id, [
            'ip_address' => '203.0.113.77',
            'user_agent' => 'ZZ Ulog Plain Agent One',
        ]);
        $agentMatchId = $this->insertLoginLog($this->userA->id, [
            'ip_address' => '198.51.100.88',
            'user_agent' => 'ZZ Ulog Agent '.$token,
        ]);
        $this->insertLoginLog($this->userB->id, [
            'ip_address' => '203.0.113.77',
            'user_agent' => 'ZZ Ulog OtherOnly '.$otherToken,
        ]);

        // 12 baris tambahan agar pagination rows 10 vs 25 teruji.
        for ($i = 0; $i < 12; $i++) {
            $this->insertLoginLog($this->userA->id, [
                'ip_address' => '192.0.2.'.($i + 1),
                'user_agent' => 'ZZ Ulog Bulk '.$i,
            ]);
        }

        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.per_page', 10)
                ->where('logs.total', 14)
                ->where('logs.last_page', 2)
                ->where('logs.data', function ($data): bool {
                    $this->assertCount(10, $this->rowsFromProps($data));

                    return true;
                }));

        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?rows=25')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.rows', '25')
                ->where('logs.per_page', 25)
                ->where('logs.total', 14)
                ->where('logs.last_page', 1)
                ->where('logs.data', function ($data): bool {
                    $this->assertCount(14, $this->rowsFromProps($data));

                    return true;
                }));

        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?rows=13')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.rows', '10')
                ->where('logs.per_page', 10));

        // Search IP: hanya milik sendiri (user B dengan IP sama tidak ikut).
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?search='.urlencode('203.0.113.77'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', '203.0.113.77')
                ->where('logs.total', 1)
                ->where('logs.data', function ($data) use ($ipMatchId): bool {
                    $rows = $this->rowsFromProps($data);
                    $this->assertSame([$ipMatchId], array_map(fn (array $row): int => $row['id'], $rows));

                    return true;
                }));

        // Search user_agent (dengan spasi di sekitar input -> di-trim).
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?search='.urlencode('  '.$token.'  '))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', $token)
                ->where('logs.total', 1)
                ->where('logs.data', function ($data) use ($agentMatchId): bool {
                    $rows = $this->rowsFromProps($data);
                    $this->assertSame([$agentMatchId], array_map(fn (array $row): int => $row['id'], $rows));

                    return true;
                }));

        // Search id: log dengan id yang dicari ikut tampil.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?search='.urlencode((string) $agentMatchId))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', (string) $agentMatchId)
                ->where('logs.data', function ($data) use ($agentMatchId): bool {
                    $rows = $this->rowsFromProps($data);
                    $ids = array_map(fn (array $row): int => $row['id'], $rows);
                    $this->assertContains($agentMatchId, $ids);

                    return true;
                }));

        // Token yang hanya dimiliki user B tidak boleh membocorkan barisnya.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?search='.urlencode($otherToken))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', $otherToken)
                ->where('logs.total', 0)
                ->where('logs.data', []));
    }

    public function test_login_logs_date_range_and_fallback_rules(): void
    {
        $oldId = $this->insertLoginLog($this->userA->id, [
            'ip_address' => '10.9.9.1',
            'user_agent' => 'ZZ Ulog Old 1999',
            'created_at' => '1999-12-31 10:00:00',
        ]);
        $midDate = now()->subMonths(2)->startOfMonth()->addDays(9);
        $midId = $this->insertLoginLog($this->userA->id, [
            'ip_address' => '10.9.9.2',
            'user_agent' => 'ZZ Ulog Mid Date',
            'created_at' => $midDate->copy()->setTime(12, 0, 0)->toDateTimeString(),
        ]);
        $recentId = $this->insertLoginLog($this->userA->id, [
            'ip_address' => '10.9.9.3',
            'user_agent' => 'ZZ Ulog Recent',
            'created_at' => now()->toDateTimeString(),
        ]);
        $futureId = $this->insertLoginLog($this->userA->id, [
            'ip_address' => '10.9.9.4',
            'user_agent' => 'ZZ Ulog Future',
            'created_at' => now()->addYear()->startOfMonth()->addDays(2)->setTime(9, 0, 0)->toDateTimeString(),
        ]);

        $midDateString = $midDate->toDateString();

        // Rentang valid inklusif: hanya log tanggal mid.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?start_date='.$midDateString.'&end_date='.$midDateString)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.start_date', $midDateString)
                ->where('filters.end_date', $midDateString)
                ->where('logs.total', 1)
                ->where('logs.data', function ($data) use ($midId, $oldId, $recentId, $futureId): bool {
                    $rows = $this->rowsFromProps($data);
                    $ids = array_map(fn (array $row): int => $row['id'], $rows);
                    $this->assertSame([$midId], $ids);
                    $this->assertNotContains($oldId, $ids);
                    $this->assertNotContains($recentId, $ids);
                    $this->assertNotContains($futureId, $ids);

                    return true;
                }));

        // Hanya start_date (end_date kosong) -> fallback 2000-01-01..akhir bulan berjalan.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?start_date='.$midDateString)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.start_date', $midDateString)
                ->where('filters.end_date', '')
                ->where('logs.total', 2)
                ->where('logs.data', function ($data) use ($midId, $recentId, $oldId, $futureId): bool {
                    $rows = $this->rowsFromProps($data);
                    $ids = array_map(fn (array $row): int => $row['id'], $rows);
                    $this->assertSame([$recentId, $midId], $ids);
                    $this->assertNotContains($oldId, $ids);
                    $this->assertNotContains($futureId, $ids);

                    return true;
                }));

        // Format/ tanggal tidak valid -> fallback.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?start_date=2026-13-40&end_date=2026-02-30')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.start_date', '2026-13-40')
                ->where('filters.end_date', '2026-02-30')
                ->where('logs.total', 2));

        // start > end -> fallback.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-login?start_date='.$midDate->copy()->addDay()->toDateString().'&end_date='.$midDateString)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.total', 2));
    }

    public function test_balance_logs_filter_category_rows_and_search(): void
    {
        $depositId = $this->insertBalanceLog($this->userA->id, [
            'type' => 'plus',
            'category' => 'deposit',
            'amount' => 13579.25,
            'beginning_balance' => 1000.5,
            'last_balance' => 14579.75,
            'description' => 'ZZ Ulog Deposit',
        ]);
        $orderId = $this->insertBalanceLog($this->userA->id, [
            'type' => 'minus',
            'category' => 'place order',
            'amount' => 250.5,
            'beginning_balance' => 14579.75,
            'last_balance' => 14329.25,
            'description' => 'ZZ Ulog Order',
        ]);
        $refundId = $this->insertBalanceLog($this->userA->id, [
            'type' => 'plus',
            'category' => 'refund order',
            'amount' => 75.25,
            'beginning_balance' => 14329.25,
            'last_balance' => 14404.5,
            'description' => 'ZZ Ulog Refund',
        ]);
        $referralId = $this->insertBalanceLog($this->userA->id, [
            'type' => 'plus',
            'category' => 'refferal',
            'amount' => 40.75,
            'beginning_balance' => 14404.5,
            'last_balance' => 14445.25,
            'description' => 'ZZ Ulog Referral',
        ]);
        $this->insertBalanceLog($this->userB->id, [
            'type' => 'plus',
            'category' => 'deposit',
            'amount' => 13579.25,
            'beginning_balance' => 0.0,
            'last_balance' => 13579.25,
            'description' => 'ZZ Ulog Other Deposit',
        ]);

        // Filter kategori valid: hanya baris kategori itu milik sendiri.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-balance-usage?category=deposit')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.category', 'deposit')
                ->where('logs.total', 1)
                ->where('logs.data', function ($data) use ($depositId): bool {
                    $rows = $this->rowsFromProps($data);
                    $ids = array_map(fn (array $row): int => $row['id'], $rows);
                    $this->assertSame([$depositId], $ids);
                    $this->assertSame('deposit', $rows[0]['category']);

                    return true;
                }));

        // Kategori tidak dikenal diabaikan (tanpa filter), tetap hanya milik sendiri.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-balance-usage?category=tidak-ada')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.category', 'tidak-ada')
                ->where('logs.total', 4));

        // Search amount / beginning_balance / last_balance + row option.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-balance-usage?rows=50&search='.urlencode('13579'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.rows', '50')
                ->where('filters.search', '13579')
                ->where('logs.per_page', 50)
                ->where('logs.total', 1)
                ->where('logs.data', function ($data) use ($depositId): bool {
                    $rows = $this->rowsFromProps($data);
                    $ids = array_map(fn (array $row): int => $row['id'], $rows);
                    $this->assertSame([$depositId], $ids);

                    return true;
                }));

        $this->actingAs($this->userA, 'web')
            ->get('/user/log-balance-usage?search='.urlencode('14579.75'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.total', 2)
                ->where('logs.data', function ($data) use ($orderId): bool {
                    // beginning_balance 14579.75 cocok untuk order; last_balance
                    // deposit juga 14579.75 sehingga keduanya sah milik user A.
                    $rows = $this->rowsFromProps($data);
                    $ids = array_map(fn (array $row): int => $row['id'], $rows);
                    $this->assertContains($orderId, $ids);
                    $this->assertCount(2, $ids);

                    return true;
                }));

        // Invalid rows -> default 10.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-balance-usage?rows=999')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.rows', '10')
                ->where('logs.per_page', 10)
                ->where('logs.total', 4));
    }

    public function test_balance_logs_date_range_filters_inclusive_and_falls_back_when_invalid(): void
    {
        $midDate = now()->subMonths(2)->startOfMonth()->addDays(9);
        $oldId = $this->insertBalanceLog($this->userA->id, [
            'category' => 'deposit',
            'amount' => 1.5,
            'beginning_balance' => 0.0,
            'last_balance' => 1.5,
            'description' => 'ZZ Ulog Balance Old',
            'created_at' => '1999-12-31 10:00:00',
        ]);
        $midId = $this->insertBalanceLog($this->userA->id, [
            'category' => 'deposit',
            'amount' => 2.5,
            'beginning_balance' => 1.5,
            'last_balance' => 4.0,
            'description' => 'ZZ Ulog Balance Mid',
            'created_at' => $midDate->copy()->setTime(12, 0, 0)->toDateTimeString(),
        ]);
        $recentId = $this->insertBalanceLog($this->userA->id, [
            'category' => 'deposit',
            'amount' => 3.5,
            'beginning_balance' => 4.0,
            'last_balance' => 7.5,
            'description' => 'ZZ Ulog Balance Recent',
            'created_at' => now()->toDateTimeString(),
        ]);
        $futureId = $this->insertBalanceLog($this->userA->id, [
            'category' => 'deposit',
            'amount' => 4.5,
            'beginning_balance' => 7.5,
            'last_balance' => 12.0,
            'description' => 'ZZ Ulog Balance Future',
            'created_at' => now()->addYear()->startOfMonth()->addDays(2)->setTime(9, 0, 0)->toDateTimeString(),
        ]);

        $midDateString = $midDate->toDateString();

        $this->actingAs($this->userA, 'web')
            ->get('/user/log-balance-usage?start_date='.$midDateString.'&end_date='.$midDateString)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.start_date', $midDateString)
                ->where('filters.end_date', $midDateString)
                ->where('logs.total', 1)
                ->where('logs.data', function ($data) use ($midId, $oldId, $recentId, $futureId): bool {
                    $rows = $this->rowsFromProps($data);
                    $ids = array_map(fn (array $row): int => $row['id'], $rows);
                    $this->assertSame([$midId], $ids);
                    $this->assertNotContains($oldId, $ids);
                    $this->assertNotContains($recentId, $ids);
                    $this->assertNotContains($futureId, $ids);

                    return true;
                }));

        // Rentang terbalik -> fallback 2000-01-01..akhir bulan berjalan.
        $this->actingAs($this->userA, 'web')
            ->get('/user/log-balance-usage?start_date='.$midDate->copy()->addDay()->toDateString().'&end_date='.$midDateString)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.total', 2)
                ->where('logs.data', function ($data) use ($midId, $recentId, $oldId, $futureId): bool {
                    $rows = $this->rowsFromProps($data);
                    $ids = array_map(fn (array $row): int => $row['id'], $rows);
                    $this->assertSame([$recentId, $midId], $ids);
                    $this->assertNotContains($oldId, $ids);
                    $this->assertNotContains($futureId, $ids);

                    return true;
                }));
    }

    public function test_guest_is_redirected_to_login_for_all_log_routes(): void
    {
        foreach ([
            '/user/log-login',
            '/user/log_login',
            '/user/log-balance-usage',
            '/user/log_balance_usage',
        ] as $uri) {
            $this->get($uri)->assertRedirect('/login');
        }
    }

    /**
     * Props Inertia tiba sebagai Collection saat assertInertia; normalkan
     * ke array baris agar assertion konsisten.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rowsFromProps(mixed $data): array
    {
        if ($data instanceof Collection) {
            return $data->values()->all();
        }

        return is_array($data) ? array_values($data) : [];
    }

    private function insertLoginLog(int $userId, array $overrides = []): int
    {
        return (int) DB::table('log_login_user')->insertGetId(array_merge([
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'ZZ Ulog Agent',
            'created_at' => now()->toDateTimeString(),
        ], $overrides));
    }

    private function insertBalanceLog(int $userId, array $overrides = []): int
    {
        return (int) DB::table('log_balance_usage')->insertGetId(array_merge([
            'user_id' => $userId,
            'type' => 'plus',
            'category' => 'deposit',
            'amount' => 10000.0,
            'beginning_balance' => 0.0,
            'last_balance' => 10000.0,
            'description' => 'ZZ Ulog Balance',
            'created_at' => now()->toDateTimeString(),
        ], $overrides));
    }

    private function makeTestUser(string $suffix): User
    {
        $now = now()->toDateTimeString();
        $username = self::PREFIX.'_'.$suffix.'_'.Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('zz-ulog-test-password'),
            'full_name' => 'ZZ Ulog Test User',
            'email' => $username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => $this->uniqueWhatsappNumber(),
            'pin' => 0,
            'is_verif' => 0,
            'is_read_popup' => 0,
            'whitelist_ip' => '',
            'mode' => 'false',
            'layout' => 'preset-10',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $user->save();

        return $user;
    }

    private function uniqueWhatsappNumber(): string
    {
        do {
            $number = '6289'.random_int(100000000, 999999999);
        } while (DB::table('user')->where('whatsapp_number', $number)->exists());

        return $number;
    }

    private function cleanupDisposableData(): void
    {
        $ids = DB::table('user')
            ->where('username', 'like', self::PREFIX.'%')
            ->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        DB::table('log_login_user')->whereIn('user_id', $ids)->delete();
        DB::table('log_balance_usage')->whereIn('user_id', $ids)->delete();
        DB::table('user')->whereIn('id', $ids)->delete();
    }
}
