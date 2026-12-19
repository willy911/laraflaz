<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminUserController;
use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji keamanan modul akun admin: seluruh /admin/admin* wajib owner-only,
 * baik di level route (middleware admin.owner) maupun controller
 * (defense-in-depth guardOwner()).
 *
 * WAJIB DB_DATABASE=fp_test_dev — test membuat admin disposable berawalan
 * "zz_adminguard_" (plus akun yang dibuat lewat route berawalan "zzadmgrd_")
 * dan selalu membersihkannya di setUp/tearDown, termasuk saat test gagal.
 */
class AdminAccountSecurityTest extends TestCase
{
    private const OWNER_ERROR = 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.';

    private const OWNER_USERNAME = 'zz_adminguard_owner';

    private const STAFF_USERNAME = 'zz_adminguard_staff';

    private const VICTIM_USERNAME = 'zz_adminguard_victim';

    private Admin $owner;

    private Admin $staff;

    private Admin $victim;

    private string $ownerPasswordHash;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin account security tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->ownerPasswordHash = Hash::make('OwnerPass123');

        DB::table('admin')->insert([
            [
                'username' => self::OWNER_USERNAME,
                'password' => $this->ownerPasswordHash,
                'full_name' => 'ZZ Adminguard Owner',
                'level' => 'owner',
            ],
            [
                'username' => self::STAFF_USERNAME,
                'password' => Hash::make('StaffPass123'),
                'full_name' => 'ZZ Adminguard Staff',
                'level' => 'admin',
            ],
            [
                'username' => self::VICTIM_USERNAME,
                'password' => Hash::make('VictimPass123'),
                'full_name' => 'ZZ Adminguard Victim',
                'level' => 'admin',
            ],
        ]);

        $this->owner = Admin::query()->where('username', self::OWNER_USERNAME)->firstOrFail();
        $this->staff = Admin::query()->where('username', self::STAFF_USERNAME)->firstOrFail();
        $this->victim = Admin::query()->where('username', self::VICTIM_USERNAME)->firstOrFail();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_non_owner_is_redirected_from_admin_account_pages(): void
    {
        $this->actingAs($this->staff, 'admin');

        foreach ([
            '/admin/admin',
            '/admin/admin/create',
            '/admin/admin/'.$this->owner->id.'/edit',
        ] as $url) {
            $response = $this->get($url);
            $response->assertRedirect('/admin');
            $response->assertSessionHas('responseError', self::OWNER_ERROR);
            $response->assertDontSee(self::OWNER_USERNAME);
        }

        // Request JSON juga harus ditolak 403 dengan pesan yang sama.
        $this->getJson('/admin/admin')
            ->assertForbidden()
            ->assertJson(['message' => self::OWNER_ERROR]);

        $this->assertSame(
            3,
            DB::table('admin')->where('username', 'like', 'zz_adminguard_%')->count(),
            'Non-owner page requests must not add or remove admin rows.'
        );

        $ownerAfter = DB::table('admin')->where('id', $this->owner->id)->first();
        $this->assertNotNull($ownerAfter);
        $this->assertSame(self::OWNER_USERNAME, $ownerAfter->username);
        $this->assertSame('owner', $ownerAfter->level);
        $this->assertSame($this->ownerPasswordHash, $ownerAfter->password);
    }

    public function test_non_owner_cannot_create_admin_account_via_route(): void
    {
        $this->actingAs($this->staff, 'admin');

        $payload = [
            'username' => 'zzadmgrd_c1',
            'full_name' => 'ZZ Adminguard Created',
            'password' => 'SecretPass123',
            'level' => 'owner',
        ];

        $response = $this->post('/admin/admin', $payload);
        $response->assertRedirect('/admin');
        $response->assertSessionHas('responseError', self::OWNER_ERROR);

        $this->assertFalse(
            DB::table('admin')->where('username', 'zzadmgrd_c1')->exists(),
            'Non-owner must not be able to create an admin account.'
        );

        $this->postJson('/admin/admin', $payload)
            ->assertForbidden()
            ->assertJson(['message' => self::OWNER_ERROR]);

        $this->assertFalse(
            DB::table('admin')->where('username', 'zzadmgrd_c1')->exists(),
            'Non-owner JSON create must not write an admin row.'
        );
    }

    public function test_non_owner_cannot_update_owner_or_elevate_admin_via_route(): void
    {
        $this->actingAs($this->staff, 'admin');

        $ownerBefore = DB::table('admin')->where('id', $this->owner->id)->first();
        $victimBefore = DB::table('admin')->where('id', $this->victim->id)->first();
        $this->assertNotNull($ownerBefore);
        $this->assertNotNull($victimBefore);

        // PATCH: coba turunkan level owner, ganti username, dan ganti password.
        $patchResponse = $this->patch('/admin/admin/'.$this->owner->id, [
            'username' => 'zzadmgrd_pwn',
            'full_name' => 'Pwned Owner',
            'password' => 'PwnedPass123',
            'level' => 'admin',
        ]);
        $patchResponse->assertRedirect('/admin');
        $patchResponse->assertSessionHas('responseError', self::OWNER_ERROR);

        $ownerAfter = DB::table('admin')->where('id', $this->owner->id)->first();
        $this->assertNotNull($ownerAfter);
        $this->assertSame($ownerBefore->username, $ownerAfter->username);
        $this->assertSame($ownerBefore->full_name, $ownerAfter->full_name);
        $this->assertSame('owner', $ownerAfter->level);
        $this->assertSame($ownerBefore->password, $ownerAfter->password);
        $this->assertTrue(Hash::check('OwnerPass123', $ownerAfter->password));

        // PUT: coba elevasi admin lain menjadi owner + ganti password.
        $putResponse = $this->put('/admin/admin/'.$this->victim->id, [
            'username' => self::VICTIM_USERNAME,
            'full_name' => 'Elevated Victim',
            'password' => 'PwnedPass123',
            'level' => 'owner',
        ]);
        $putResponse->assertRedirect('/admin');
        $putResponse->assertSessionHas('responseError', self::OWNER_ERROR);

        $victimAfter = DB::table('admin')->where('id', $this->victim->id)->first();
        $this->assertNotNull($victimAfter);
        $this->assertSame($victimBefore->username, $victimAfter->username);
        $this->assertSame($victimBefore->full_name, $victimAfter->full_name);
        $this->assertSame('admin', $victimAfter->level);
        $this->assertSame($victimBefore->password, $victimAfter->password);

        $this->patchJson('/admin/admin/'.$this->owner->id, [
            'username' => self::OWNER_USERNAME,
            'full_name' => 'Pwned Owner',
            'password' => 'PwnedPass123',
            'level' => 'admin',
        ])->assertForbidden()->assertJson(['message' => self::OWNER_ERROR]);

        $ownerAfterJson = DB::table('admin')->where('id', $this->owner->id)->first();
        $this->assertNotNull($ownerAfterJson);
        $this->assertSame($ownerBefore->password, $ownerAfterJson->password);
        $this->assertSame('owner', $ownerAfterJson->level);
    }

    public function test_non_owner_cannot_delete_admin_accounts_via_route(): void
    {
        $this->actingAs($this->staff, 'admin');

        foreach ([$this->owner->id, $this->victim->id] as $targetId) {
            $response = $this->delete('/admin/admin/'.$targetId);
            $response->assertRedirect('/admin');
            $response->assertSessionHas('responseError', self::OWNER_ERROR);

            $this->assertTrue(
                DB::table('admin')->where('id', $targetId)->exists(),
                'Non-owner delete must not remove the admin row.'
            );
        }

        $this->deleteJson('/admin/admin/'.$this->owner->id)
            ->assertForbidden()
            ->assertJson(['message' => self::OWNER_ERROR]);

        $this->assertTrue(DB::table('admin')->where('id', $this->owner->id)->exists());
    }

    public function test_controller_methods_reject_non_owner_directly(): void
    {
        $controller = app(AdminUserController::class);

        // index / create / edit: defense-in-depth tetap menolak tanpa middleware.
        $this->assertOwnerRedirect($controller->index(
            $this->directRequest($this->staff, 'GET', '/admin/admin')
        ));
        $this->assertOwnerRedirect($controller->create(
            $this->directRequest($this->staff, 'GET', '/admin/admin/create')
        ));
        $this->assertOwnerRedirect($controller->edit(
            $this->directRequest($this->staff, 'GET', '/admin/admin/'.$this->owner->id.'/edit'),
            (int) $this->owner->id
        ));

        // store: tidak boleh membuat row admin baru.
        $storeResponse = $controller->store($this->directRequest($this->staff, 'POST', '/admin/admin', [
            'username' => 'zzadmgrd_s1',
            'full_name' => 'ZZ Adminguard Direct Store',
            'password' => 'SecretPass123',
            'level' => 'owner',
        ]));
        $this->assertOwnerRedirect($storeResponse);
        $this->assertFalse(DB::table('admin')->where('username', 'zzadmgrd_s1')->exists());

        // update: row owner tidak boleh berubah.
        $ownerBefore = DB::table('admin')->where('id', $this->owner->id)->first();
        $this->assertNotNull($ownerBefore);

        $updateResponse = $controller->update(
            $this->directRequest($this->staff, 'PATCH', '/admin/admin/'.$this->owner->id, [
                'username' => 'zzadmgrd_pwn',
                'full_name' => 'Pwned Owner',
                'password' => 'PwnedPass123',
                'level' => 'admin',
            ]),
            (int) $this->owner->id
        );
        $this->assertOwnerRedirect($updateResponse);

        $ownerAfter = DB::table('admin')->where('id', $this->owner->id)->first();
        $this->assertNotNull($ownerAfter);
        $this->assertSame($ownerBefore->username, $ownerAfter->username);
        $this->assertSame($ownerBefore->full_name, $ownerAfter->full_name);
        $this->assertSame($ownerBefore->password, $ownerAfter->password);
        $this->assertSame('owner', $ownerAfter->level);

        // destroy: row admin lain tidak boleh terhapus.
        $destroyResponse = $controller->destroy(
            $this->directRequest($this->staff, 'DELETE', '/admin/admin/'.$this->victim->id),
            (int) $this->victim->id
        );
        $this->assertOwnerRedirect($destroyResponse);
        $this->assertTrue(DB::table('admin')->where('id', $this->victim->id)->exists());
    }

    public function test_owner_can_access_and_manage_admin_accounts(): void
    {
        $this->actingAs($this->owner, 'admin');

        $this->get('/admin/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/admins/Index'));

        $this->get('/admin/admin/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/admins/Create'));

        $createResponse = $this->post('/admin/admin', [
            'username' => 'zzadmgrd_ok1',
            'full_name' => 'ZZ Adminguard Created',
            'password' => 'CreatedPass123',
            'level' => 'admin',
        ]);
        $createResponse->assertRedirect('/admin/admin');
        $createResponse->assertSessionHas('responseSuccess');

        $created = DB::table('admin')->where('username', 'zzadmgrd_ok1')->first();
        $this->assertNotNull($created, 'Owner must be able to create an admin account.');
        $this->assertSame('admin', $created->level);
        $this->assertTrue(Hash::check('CreatedPass123', $created->password));

        $deleteResponse = $this->delete('/admin/admin/'.$created->id);
        $this->assertTrue($deleteResponse->isRedirect(), 'Owner delete must redirect back.');
        $deleteResponse->assertSessionHas('responseSuccess');

        $this->assertFalse(
            DB::table('admin')->where('id', $created->id)->exists(),
            'Owner must be able to delete another admin account.'
        );
    }

    private function directRequest(Admin $admin, string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->setUserResolver(fn (): Admin => $admin);

        return $request;
    }

    private function assertOwnerRedirect(mixed $response): void
    {
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin', $response->getTargetUrl());

        $session = $response->getSession();
        $this->assertNotNull($session);
        $this->assertSame(self::OWNER_ERROR, (string) $session->get('responseError', ''));
    }

    private function cleanupDisposableData(): void
    {
        DB::table('admin')
            ->where('username', 'like', 'zz_adminguard_%')
            ->orWhere('username', 'like', 'zzadmgrd_%')
            ->orWhere('full_name', 'like', 'ZZ Adminguard%')
            ->delete();
    }
}
