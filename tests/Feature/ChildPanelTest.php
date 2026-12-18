<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ChildPanelController as AdminChildPanelController;
use App\Http\Controllers\User\ChildPanelController as UserChildPanelController;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji childpanel user + admin dengan panggilan controller langsung.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test hanya membuat baris disposable
 * berprefix `zzcp_`/`zzchildpanel` pada tabel user/admin/child dan selalu
 * membersihkannya di tearDown, termasuk saat test gagal.
 *
 * Bukti skema (fp_test_dev, diverifikasi unit ini): tabel `child` nyata
 * terdiri dari id, user_id, domain, child_username, child_pass, status
 * (default 'Pending'), created_at, updated_at (NOT NULL, tanpa default).
 *
 * Batasan level: CI Childpanel konstruktor hanya mewajibkan login — tidak
 * ada pembatasan level user; gerbangnya saldo >= Rp 250.000. Test memverifikasi
 * user level Member dapat melihat miliknya dan membuat childpanel baru.
 * Di sisi admin, CI membatasi perubahan status ke level 'owner' saja.
 */
class ChildPanelTest extends TestCase
{
    private const USER_A = 'zzcp_user_a';

    private const USER_B = 'zzcp_user_b';

    private const ADMIN_OWNER = 'zzcp_owner';

    private const ADMIN_PLAIN = 'zzcp_admin';

    private const DOMAIN_A = 'zzchildpanel-a.example.test';

    private const DOMAIN_B = 'zzchildpanel-b.example.test';

    private const DOMAIN_STORE = 'zzchildpanel-store.example.test';

    private const SETUP_PRICE = 250000;

    private ?User $userA = null;

    private ?User $userB = null;

    private ?Admin $adminOwner = null;

    private ?Admin $adminPlain = null;

    private int $childAId = 0;

    private int $childBId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ChildPanel tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableRows();
        $this->makeDisposableRows();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableRows();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_user_index_only_shows_owned_childpanels(): void
    {
        $request = $this->userRequest('/childpanel', 'GET');

        $payload = app(UserChildPanelController::class)
            ->index($request)
            ->toResponse($request)
            ->getData(true);

        $this->assertSame('user/childpanel/index', $payload['component'] ?? null);

        $ids = array_map(
            static fn (array $row): int => (int) ($row['id'] ?? 0),
            $payload['props']['childpanels']['data'] ?? []
        );

        $this->assertContains($this->childAId, $ids);
        $this->assertNotContains($this->childBId, $ids);

        $domains = array_map(
            static fn (array $row): string => (string) ($row['domain'] ?? ''),
            $payload['props']['childpanels']['data'] ?? []
        );
        $this->assertContains(self::DOMAIN_A, $domains);
        $this->assertNotContains(self::DOMAIN_B, $domains);

        $this->assertArrayNotHasKey('child_pass', $payload['props']['childpanels']['data'][0] ?? []);
    }

    public function test_admin_index_and_show_see_all_rows_without_secrets(): void
    {
        $request = $this->adminRequest('/admin/childpanel', 'GET', [], $this->adminOwner);
        $indexPayload = app(AdminChildPanelController::class)
            ->index($request)
            ->toResponse($request)
            ->getData(true);

        $this->assertSame('admin/childpanels/Index', $indexPayload['component'] ?? null);

        $ids = array_map(
            static fn (array $row): int => (int) ($row['id'] ?? 0),
            $indexPayload['props']['childpanels']['data'] ?? []
        );

        $this->assertContains($this->childAId, $ids);
        $this->assertContains($this->childBId, $ids);
        $this->assertSame(['Pending', 'Activated'], $indexPayload['props']['statuses'] ?? null);

        $showRequest = $this->adminRequest("/admin/childpanel/{$this->childAId}", 'GET', [], $this->adminOwner);
        $showPayload = app(AdminChildPanelController::class)
            ->show($showRequest, $this->childAId)
            ->toResponse($showRequest)
            ->getData(true);

        $this->assertSame('admin/childpanels/Show', $showPayload['component'] ?? null);
        $this->assertSame($this->childAId, (int) ($showPayload['props']['childpanel']['id'] ?? 0));
        $this->assertSame(self::USER_A, $showPayload['props']['childpanel']['username'] ?? null);
        $this->assertArrayNotHasKey('child_pass', $showPayload['props']['childpanel'] ?? []);
    }

    public function test_owner_can_update_status_and_plain_admin_cannot(): void
    {
        // Admin level biasa: CI me-redirect ke /admin dengan flash error,
        // status baris disposable tidak berubah.
        $plainRequest = $this->adminRequest(
            "/admin/childpanel/{$this->childAId}/status",
            'POST',
            ['status' => 'Activated'],
            $this->adminPlain
        );

        $plainResult = app(AdminChildPanelController::class)->updateStatus($plainRequest, $this->childAId);
        $this->assertStringEndsWith('/admin', $plainResult->getTargetUrl());

        $this->assertSame('Pending', (string) DB::table('child')->where('id', $this->childAId)->value('status'));

        // Owner: status berubah sesuai CI ('Pending' -> 'Activated').
        $ownerRequest = $this->adminRequest(
            "/admin/childpanel/{$this->childAId}/status",
            'POST',
            ['status' => 'Activated'],
            $this->adminOwner
        );

        app(AdminChildPanelController::class)->updateStatus($ownerRequest, $this->childAId);

        $this->assertSame('Activated', (string) DB::table('child')->where('id', $this->childAId)->value('status'));
    }

    public function test_member_level_user_can_order_childpanel_per_ci(): void
    {
        $this->assertSame('Member', (string) $this->userA->level);

        $userAId = (int) $this->userA->id;
        $balanceBefore = (float) DB::table('user')->where('id', $userAId)->value('balance');

        $request = $this->userRequest('/childpanel', 'POST', [
            'domain' => strtoupper(self::DOMAIN_STORE),
            'child_username' => 'ZZStoreAdmin',
            'child_pass' => 'zz-secret-1',
            'child_pass2' => 'zz-secret-1',
        ]);

        app(UserChildPanelController::class)->store($request);

        $created = DB::table('child')->where('domain', self::DOMAIN_STORE)->first();
        $this->assertNotNull($created, 'Baris child baru harus tersimpan (domain di-lowercase seperti CI).');
        $this->assertSame($userAId, (int) $created->user_id);
        $this->assertSame('zzstoreadmin', (string) $created->child_username);
        $this->assertSame('Pending', (string) $created->status);
        $this->assertTrue(Hash::check('zz-secret-1', (string) $created->child_pass));

        $this->assertSame(
            $balanceBefore - self::SETUP_PRICE,
            (float) DB::table('user')->where('id', $userAId)->value('balance')
        );
    }

    public function test_user_with_insufficient_balance_cannot_order(): void
    {
        $balanceBefore = (float) DB::table('user')->where('id', $this->userB->id)->value('balance');
        $this->assertLessThan(self::SETUP_PRICE, $balanceBefore);

        $request = $this->userRequest('/childpanel', 'POST', [
            'domain' => 'zzchildpanel-poor.example.test',
            'child_username' => 'pooradmin',
            'child_pass' => 'zz-secret-2',
            'child_pass2' => 'zz-secret-2',
        ]);

        $request->setUserResolver(fn ($guard = null) => $this->userB);

        app(UserChildPanelController::class)->store($request);

        $this->assertSame(
            0,
            (int) DB::table('child')->where('domain', 'zzchildpanel-poor.example.test')->count()
        );
        $this->assertSame(
            $balanceBefore,
            (float) DB::table('user')->where('id', $this->userB->id)->value('balance')
        );
    }

    private function userRequest(string $uri, string $method = 'GET', array $params = []): Request
    {
        $request = Request::create($uri, $method, $params, [], [], ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn ($guard = null) => $this->userA);

        return $request;
    }

    private function adminRequest(string $uri, string $method, array $params, Admin $admin): Request
    {
        $request = Request::create($uri, $method, $params, [], [], ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn ($guard = null) => $admin);

        return $request;
    }

    private function makeDisposableRows(): void
    {
        $now = now()->toDateTimeString();

        DB::table('admin')->insert([
            ['username' => self::ADMIN_OWNER, 'password' => Hash::make(Str::random(32)), 'full_name' => 'ZZCP Owner', 'level' => 'owner'],
            ['username' => self::ADMIN_PLAIN, 'password' => Hash::make(Str::random(32)), 'full_name' => 'ZZCP Admin', 'level' => 'admin'],
        ]);

        $userIds = DB::table('user')->insert([
            [
                'username' => self::USER_A,
                'password' => Hash::make(Str::random(32)),
                'full_name' => 'ZZCP User A',
                'email' => self::USER_A.'@test.local',
                'balance' => 300000.0,
                'level' => 'Member',
                'status' => 1,
                'api_key' => Str::random(32),
                'whitelist_ip' => '',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'username' => self::USER_B,
                'password' => Hash::make(Str::random(32)),
                'full_name' => 'ZZCP User B',
                'email' => self::USER_B.'@test.local',
                'balance' => 1000.0,
                'level' => 'Member',
                'status' => 1,
                'api_key' => Str::random(32),
                'whitelist_ip' => '',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $this->assertNotFalse($userIds);
        $this->userA = User::query()->where('username', self::USER_A)->first();
        $this->userB = User::query()->where('username', self::USER_B)->first();
        $this->adminOwner = Admin::query()->where('username', self::ADMIN_OWNER)->first();
        $this->adminPlain = Admin::query()->where('username', self::ADMIN_PLAIN)->first();

        $this->assertNotNull($this->userA);
        $this->assertNotNull($this->userB);
        $this->assertNotNull($this->adminOwner);
        $this->assertNotNull($this->adminPlain);

        $this->childAId = (int) DB::table('child')->insertGetId([
            'user_id' => (int) $this->userA->id,
            'domain' => self::DOMAIN_A,
            'child_username' => 'zzadmin_a',
            'child_pass' => Hash::make('zz-secret-a'),
            'status' => 'Pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->childBId = (int) DB::table('child')->insertGetId([
            'user_id' => (int) $this->userB->id,
            'domain' => self::DOMAIN_B,
            'child_username' => 'zzadmin_b',
            'child_pass' => Hash::make('zz-secret-b'),
            'status' => 'Activated',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function cleanupDisposableRows(): void
    {
        $userIds = DB::table('user')
            ->whereIn('username', [self::USER_A, self::USER_B])
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('child')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        DB::table('child')->where('domain', 'like', 'zzchildpanel%')->delete();
        DB::table('admin')->whereIn('username', [self::ADMIN_OWNER, self::ADMIN_PLAIN])->delete();
    }
}
