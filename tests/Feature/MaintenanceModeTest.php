<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Test maintenance mode: website_config is_website_under_maintenance on/off.
 *
 * Wajib berjalan di DB fp_test_dev. Nilai row maintenance disnapshot di setUp
 * dan selalu direstore di tearDown, termasuk bila row awalnya tidak ada.
 */
class MaintenanceModeTest extends TestCase
{
    private bool $snapshotTaken = false;

    /** @var array{id: int, value: ?string}|null */
    private ?array $maintenanceSnapshot = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Maintenance mode tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $row = DB::table('website_config')
            ->where('name', 'is_website_under_maintenance')
            ->orderBy('id')
            ->first(['id', 'value']);

        $this->maintenanceSnapshot = $row === null ? null : [
            'id' => (int) $row->id,
            'value' => $row->value === null ? null : (string) $row->value,
        ];
        $this->snapshotTaken = true;
    }

    protected function tearDown(): void
    {
        if ($this->snapshotTaken) {
            $this->restoreMaintenanceSnapshot();
        }

        parent::tearDown();
    }

    public function test_public_pages_are_accessible_when_maintenance_is_off(): void
    {
        $this->setMaintenance('off');
        $this->app['auth']->forgetGuards();

        $landing = $this->get('/');
        $this->assertNotSame(503, $landing->getStatusCode());
        $this->assertContains($landing->getStatusCode(), [200, 302]);

        $this->get('/login')->assertOk();
    }

    public function test_public_auth_and_user_pages_are_blocked_when_maintenance_is_on(): void
    {
        $this->setMaintenance('on');
        $this->app['auth']->forgetGuards();

        foreach (['/', '/login', '/register', '/forgot-password', '/price-list'] as $url) {
            $response = $this->get($url);
            $response->assertStatus(503);
            $response->assertSee('Website sedang dalam pemeliharaan.');
            $this->assertStringContainsString(
                'no-store',
                (string) $response->headers->get('Cache-Control'),
                $url.' harus mengirim Cache-Control: no-store.'
            );
        }

        $this->getJson('/')
            ->assertStatus(503)
            ->assertJson(['message' => 'Website sedang dalam pemeliharaan.']);

        $user = User::query()->orderBy('id')->first();
        if ($user) {
            $this->actingAs($user, 'web');

            $this->get('/dashboard')->assertStatus(503);
            $this->get('/')->assertStatus(503);

            $this->app['auth']->forgetGuards();
        }
    }

    public function test_admin_and_external_contract_paths_bypass_maintenance(): void
    {
        $this->setMaintenance('on');
        $this->app['auth']->forgetGuards();

        $this->get('/admin/login')->assertOk();
        $this->get('/admin')->assertRedirect('/admin/login');

        $priceList = $this->get('/request/service/price_list');
        $this->assertNotSame(503, $priceList->getStatusCode());

        $this->get('/up')->assertOk();
    }

    private function setMaintenance(string $value): void
    {
        $row = DB::table('website_config')
            ->where('name', 'is_website_under_maintenance')
            ->orderBy('id')
            ->first(['id']);

        if ($row !== null) {
            DB::table('website_config')->where('id', $row->id)->update(['value' => $value]);

            return;
        }

        DB::table('website_config')->insert([
            'name' => 'is_website_under_maintenance',
            'value' => $value,
        ]);
    }

    private function restoreMaintenanceSnapshot(): void
    {
        if ($this->maintenanceSnapshot === null) {
            DB::table('website_config')
                ->where('name', 'is_website_under_maintenance')
                ->delete();

            return;
        }

        $updated = DB::table('website_config')
            ->where('id', $this->maintenanceSnapshot['id'])
            ->update(['value' => $this->maintenanceSnapshot['value']]);

        if ($updated === 0) {
            DB::table('website_config')->insert([
                'id' => $this->maintenanceSnapshot['id'],
                'name' => 'is_website_under_maintenance',
                'value' => $this->maintenanceSnapshot['value'],
            ]);
        }
    }
}
