<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\HallOfFameController;
use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji admin Hall of Fame (padanan CI admin/User::hof) dengan memanggil
 * controller langsung. WAJIB DB_DATABASE=fp_test_dev — test membuat data
 * disposable berawalan "zz_hof_" dan selalu membersihkannya di tearDown.
 */
class AdminHallOfFameTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_hof_admin_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_hof_admin_plain';

    private const USER_A = 'zz_hof_active_a';

    private const USER_B = 'zz_hof_active_b';

    private const USER_INACTIVE = 'zz_hof_inactive';

    /** @var list<string> */
    private const USERNAMES = [self::USER_A, self::USER_B, self::USER_INACTIVE];

    /** @var list<string> */
    private const ADMIN_USERNAMES = [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME];

    private Admin $owner;

    private Admin $plainAdmin;

    /** @var array<string, int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin HallOfFame tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->owner = $this->makeAdmin(self::OWNER_USERNAME, 'owner');
        $this->plainAdmin = $this->makeAdmin(self::PLAIN_ADMIN_USERNAME, 'admin');

        $this->userIds = [
            self::USER_A => $this->makeUser(self::USER_A, 1),
            self::USER_B => $this->makeUser(self::USER_B, 1),
            self::USER_INACTIVE => $this->makeUser(self::USER_INACTIVE, 0),
        ];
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

    public function test_owner_gets_order_and_deposit_leaderboards_for_requested_range(): void
    {
        $this->seedLeaderboardData();

        $this->actingAs($this->owner, 'admin');

        $request = $this->makeRequest('/admin/hall-of-fame', [
            'start' => '2099-03-10',
            'end' => '2099-03-20',
        ], $this->owner);

        $response = app(HallOfFameController::class)->index($request);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('admin/hall-of-fame/Index', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertSame('2099-03-10', $props['start'] ?? null);
        $this->assertSame('2099-03-20', $props['end'] ?? null);
        $this->assertSame('2099-03-10', $props['filters']['start'] ?? null);
        $this->assertSame('2099-03-20', $props['filters']['end'] ?? null);

        $order = $props['order'] ?? [];
        $this->assertIsArray($order);
        $this->assertCount(2, $order);
        $this->assertSame(self::USER_A, $order[0]['username'] ?? null);
        $this->assertSame(3000.0, (float) ($order[0]['rupiah'] ?? 0));
        $this->assertSame(2, $order[0]['total'] ?? null);
        $this->assertSame(self::USER_B, $order[1]['username'] ?? null);
        $this->assertSame(500.0, (float) ($order[1]['rupiah'] ?? 0));
        $this->assertSame(1, $order[1]['total'] ?? null);

        $deposit = $props['deposit'] ?? [];
        $this->assertIsArray($deposit);
        $this->assertCount(2, $deposit);
        $this->assertSame(self::USER_A, $deposit[0]['username'] ?? null);
        $this->assertSame(15000.0, (float) ($deposit[0]['rupiah'] ?? 0));
        $this->assertSame(2, $deposit[0]['total'] ?? null);
        $this->assertSame(self::USER_B, $deposit[1]['username'] ?? null);
        $this->assertSame(1500.0, (float) ($deposit[1]['rupiah'] ?? 0));
        $this->assertSame(1, $deposit[1]['total'] ?? null);

        foreach ([...$order, ...$deposit] as $row) {
            $this->assertIsString($row['username']);
            $this->assertIsNumeric($row['rupiah']);
            $this->assertIsInt($row['total']);
            $this->assertNotSame(self::USER_INACTIVE, $row['username'], 'User nonaktif tidak boleh masuk leaderboard.');
        }
    }

    public function test_default_range_and_invalid_dates_use_current_month_and_reversed_range_is_swapped(): void
    {
        $this->actingAs($this->owner, 'admin');

        $defaultStart = now()->format('Y-m-01');
        $defaultEnd = now()->format('Y-m-t');

        foreach ([[], ['start' => 'bukan-tanggal', 'end' => '2099-99-99']] as $query) {
            $request = $this->makeRequest('/admin/hall-of-fame', $query, $this->owner);
            $response = app(HallOfFameController::class)->index($request);

            $this->assertInstanceOf(InertiaResponse::class, $response);

            $payload = $response->toResponse($request)->getData(true);
            $props = $payload['props'] ?? [];

            $this->assertSame($defaultStart, $props['start'] ?? null);
            $this->assertSame($defaultEnd, $props['end'] ?? null);
            $this->assertSame($defaultStart, $props['filters']['start'] ?? null);
            $this->assertSame($defaultEnd, $props['filters']['end'] ?? null);
            $this->assertIsArray($props['order'] ?? null);
            $this->assertIsArray($props['deposit'] ?? null);
        }

        $reversed = $this->makeRequest('/admin/hall-of-fame', [
            'start' => '2099-03-20',
            'end' => '2099-03-10',
        ], $this->owner);
        $response = app(HallOfFameController::class)->index($reversed);
        $this->assertInstanceOf(InertiaResponse::class, $response);

        $props = $response->toResponse($reversed)->getData(true)['props'] ?? [];
        $this->assertSame('2099-03-10', $props['start'] ?? null);
        $this->assertSame('2099-03-20', $props['end'] ?? null);
    }

    public function test_non_owner_is_redirected_to_admin_with_error_flash(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $request = $this->makeRequest('/admin/hall-of-fame', [], $this->plainAdmin);

        $response = app(HallOfFameController::class)->index($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin', $response->getTargetUrl());

        $session = $response->getSession();
        $this->assertNotNull($session, 'Redirect non-owner harus membawa flash session.');
        $this->assertStringContainsString('Akses Tidak Sah!', (string) $session->get('responseError', ''));
    }

    public function test_admin_hall_of_fame_route_is_wired_for_owner(): void
    {
        if (! Route::has('admin.hall-of-fame.index')) {
            $this->markTestSkipped('Route admin.hall-of-fame.index belum diwiring mandor.');
        }

        $this->actingAs($this->owner, 'admin');

        $this->get('/admin/hall-of-fame')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/hall-of-fame/Index'));

        $this->get('/admin/user/hof')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/hall-of-fame/Index'));
    }

    private function seedLeaderboardData(): void
    {
        $apiId = (int) (DB::table('api')->value('id') ?? 1);
        $depositMethodId = (int) (DB::table('deposit_method')->value('id') ?? 1);

        $userA = $this->userIds[self::USER_A];
        $userB = $this->userIds[self::USER_B];
        $inactive = $this->userIds[self::USER_INACTIVE];

        // Pesanan sukses dalam rentang (termasuk batas awal & akhir hari).
        $this->insertOrder($userA, 1000, 'Success', '2099-03-10 00:00:00', $apiId);
        $this->insertOrder($userA, 2000, 'Success', '2099-03-20 23:59:59', $apiId);
        $this->insertOrder($userB, 500, 'Success', '2099-03-15 12:00:00', $apiId);

        // Tidak boleh terhitung: status gagal, di luar rentang, user nonaktif.
        $this->insertOrder($userA, 5000, 'Failed', '2099-03-15 12:00:00', $apiId);
        $this->insertOrder($userA, 7000, 'Success', '2099-03-21 00:00:00', $apiId);
        $this->insertOrder($inactive, 999999, 'Success', '2099-03-15 12:00:00', $apiId);

        // Deposit sukses dalam rentang.
        $this->insertDeposit($userA, 10000, 'Success', '2099-03-10 00:00:00', $depositMethodId);
        $this->insertDeposit($userA, 5000, 'Success', '2099-03-20 23:59:59', $depositMethodId);
        $this->insertDeposit($userB, 1500, 'Success', '2099-03-15 12:00:00', $depositMethodId);

        // Tidak boleh terhitung: status gagal, di luar rentang, user nonaktif.
        $this->insertDeposit($userA, 99999, 'Failed', '2099-03-15 12:00:00', $depositMethodId);
        $this->insertDeposit($userA, 80000, 'Success', '2099-03-09 23:59:59', $depositMethodId);
        $this->insertDeposit($inactive, 999999, 'Success', '2099-03-15 12:00:00', $depositMethodId);
    }

    private function insertOrder(int $userId, float $price, string $status, string $createdAt, int $apiId): void
    {
        DB::table('order_list')->insert([
            'user_id' => $userId,
            'service_id' => null,
            'service' => 'ZZ HOF Service',
            'target' => 'zz-hof-target',
            'quantity' => 1,
            'price' => $price,
            'profit' => 0,
            'status' => $status,
            'api_id' => $apiId,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function insertDeposit(int $userId, float $balance, string $status, string $createdAt, int $depositMethodId): void
    {
        DB::table('deposit')->insert([
            'user_id' => $userId,
            'deposit_method_id' => $depositMethodId,
            'amount' => $balance,
            'balance' => $balance,
            'status' => $status,
            'reference' => 'ZZHOF-'.Str::random(12),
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
            'full_name' => 'ZZ HOF Admin '.$level,
            'level' => $level,
        ]);

        return Admin::query()->where('username', $username)->firstOrFail();
    }

    private function makeUser(string $username, int $status): int
    {
        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ HOF '.$username,
            'email' => $username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => $status,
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
            ->whereIn('username', self::USERNAMES)
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        DB::table('admin')->whereIn('username', self::ADMIN_USERNAMES)->delete();
    }
}
