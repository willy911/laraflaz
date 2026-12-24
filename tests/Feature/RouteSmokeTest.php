<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Smoke test integrasi route (mandor).
 *
 * Memastikan setiap route yang sudah diwiring benar-benar sampai ke controller
 * dan merender komponen Inertia yang ada. Test ini hanya GET halaman tanpa
 * menulis data aplikasi; satu-satunya mutasi adalah website_config sementara
 * untuk gate Hall of Fame/Monitoring yang selalu di-restore di finally.
 */
class RouteSmokeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Route smoke tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_guest_pages_return_ok(): void
    {
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->component('guest/Landing'));
        $this->get('/services')->assertNotFound();
        $this->get('/price-list')->assertOk()->assertInertia(fn (Assert $page) => $page->component('guest/PriceList'));

        $service = Service::query()->where('status', 1)->orderBy('id')->first();
        $this->assertNotNull($service, 'Butuh minimal satu service aktif untuk smoke test.');

        $this->get('/services/'.$service->id)->assertNotFound();
        $this->get('/services/'.$service->id.'/description')->assertNotFound();

        $slug = DB::table('page')->value('slug');
        if ($slug) {
            $this->get('/page/'.$slug)->assertOk()->assertInertia(fn (Assert $page) => $page->component('guest/Page'));
        }

        $this->get('/api/documentation')->assertOk()->assertInertia(fn (Assert $page) => $page->component('guest/ApiDocumentation'));
        $this->get('/api/documentationv2')->assertOk()->assertInertia(fn (Assert $page) => $page->component('guest/ApiDocumentation'));

        $username = DB::table('user')->where('status', 1)->value('username');
        if ($username) {
            $this->get('/register/'.$username)->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/register'));
        }
    }

    public function test_guest_is_redirected_from_protected_areas(): void
    {
        $this->get('/order')->assertRedirect('/login');
        $this->get('/user/settings')->assertRedirect('/login');
        $this->get('/staff/referral')->assertRedirect('/login');

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/user')->assertRedirect('/admin/login');
        $this->get('/admin/website-config')->assertRedirect('/admin/login');
        $this->get('/admin/banner')->assertRedirect('/admin/login');
    }

    public function test_childpanel_routes_are_removed(): void
    {
        $this->get('/childpanel')->assertNotFound();
        $this->post('/childpanel')->assertNotFound();
        $this->get('/admin/childpanel')->assertNotFound();
        $this->post('/admin/childpanel/1/status')->assertNotFound();
    }

    public function test_paydisini_routes_are_removed_and_flazpay_routes_exist(): void
    {
        // Route Paydisini sudah dihapus seluruhnya (tidak terdaftar).
        $this->assertFalse(Route::has('paydisini.callback'));
        $this->assertFalse(Route::has('notif.paydisini'));
        $this->assertFalse(Route::has('paydisini.create'));

        // Route pengganti FlazPay terdaftar.
        $this->assertTrue(Route::has('notif.flazpay'));
        $this->assertTrue(Route::has('flazpay.create'));

        // Endpoint lama mengembalikan 404, bukan redirect auth.
        $this->post('/paydisini/callback')->assertNotFound();
        $this->post('/notif/paydisini')->assertNotFound();
        $this->post('/paydisini/create')->assertNotFound();
    }

    public function test_admin_pages_render_after_login(): void
    {
        $admin = Admin::query()->first();
        if (! $admin) {
            $this->markTestSkipped('Tidak ada baris admin di database untuk smoke test.');
        }

        $this->actingAs($admin, 'admin');

        $expectations = [
            '/admin' => 'admin/Dashboard',
            '/admin/user' => 'admin/users/Index',
            '/admin/user/create' => 'admin/users/Create',
            '/admin/admin' => 'admin/admins/Index',
            '/admin/admin/create' => 'admin/admins/Create',
            '/admin/service' => 'admin/services/Index',
            '/admin/service/create' => 'admin/services/Create',
            '/admin/service-category' => 'admin/service-categories/Index',
            '/admin/service-category/create' => 'admin/service-categories/Create',
            '/admin/order' => 'admin/orders/Index',
            '/admin/service-log' => 'guest/ServiceLog',
            '/admin/monitoring' => 'guest/Monitoring',
            '/admin/deposit' => 'admin/deposits/Index',
            '/admin/deposit-method' => 'admin/deposit-methods/Index',
            '/admin/deposit-method/create' => 'admin/deposit-methods/Create',
            '/admin/ticket' => 'admin/tickets/Index',
            '/admin/balance-log' => 'admin/balance-logs/Index',
            '/admin/api-providers' => 'admin/providers/index',
            '/admin/api-providers/create' => 'admin/providers/form',
            '/admin/website-config' => 'admin/settings/index',
            '/admin/banner' => 'admin/banners/Index',
            '/admin/banner/create' => 'admin/banners/Create',
            '/admin/page' => 'admin/pages/Index',
            '/admin/page/create' => 'admin/pages/Create',
            '/admin/info' => 'admin/infos/Index',
            '/admin/info/create' => 'admin/infos/Create',
            '/admin/auto-desc' => 'admin/auto-descs/Index',
            '/admin/auto-desc/create' => 'admin/auto-descs/Create',
            '/admin/replace-keyword' => 'admin/replace-keywords/Index',
            '/admin/replace-keyword/create' => 'admin/replace-keywords/Create',
            '/admin/service-recommended' => 'admin/service-recommended/Index',
            '/admin/service-recommended/create' => 'admin/service-recommended/Create',
            '/admin/custom-prices' => 'admin/custom-prices/Index',
            '/admin/custom-prices/create' => 'admin/custom-prices/Create',
            '/admin/bank-accounts' => 'admin/bank-accounts/Index',
            '/admin/bank-accounts/create' => 'admin/bank-accounts/Create',
            '/admin/api-cancel' => 'admin/api-cancel/Index',
            '/admin/api-cancel/create' => 'admin/api-cancel/Create',
            '/admin/api-order' => 'admin/api-order/Index',
            '/admin/api-order/create' => 'admin/api-order/Create',
            '/admin/api-profile' => 'admin/api-profile/Index',
            '/admin/api-profile/create' => 'admin/api-profile/Create',
            '/admin/api-refill' => 'admin/api-refill/Index',
            '/admin/api-refill/create' => 'admin/api-refill/Create',
            '/admin/api-refill-status' => 'admin/api-refill-status/Index',
            '/admin/api-refill-status/create' => 'admin/api-refill-status/Create',
            '/admin/api-service' => 'admin/api-service/Index',
            '/admin/api-service/create' => 'admin/api-service/Create',
            '/admin/api-status' => 'admin/api-status/Index',
            '/admin/api-status/create' => 'admin/api-status/Create',
            '/admin/bank-mutation' => 'admin/bank-mutations/Index',
            '/admin/login-admin-log' => 'admin/login-admin-logs/Index',
            '/admin/login-user-log' => 'admin/login-user-logs/Index',
            '/admin/register-log' => 'admin/register-logs/Index',
            '/admin/sms-log' => 'admin/sms-logs/Index',
            '/admin/refill' => 'admin/refills/Index',
            '/admin/referral' => 'admin/referrals/Index',
            '/admin/request-user' => 'admin/requests/Index',
            '/admin/hall-of-fame' => 'admin/hall-of-fame/Index',
            '/admin/user/hof' => 'admin/hall-of-fame/Index',
            '/admin/fetch-service/by-id' => 'admin/fetch-service/ById',
            '/admin/fetch-service/single' => 'admin/fetch-service/Single',
            '/admin/fetch-service/cat-on-cat' => 'admin/fetch-service/CatOnCat',
            '/admin/fetch-service/massal-by-category' => 'admin/fetch-service/MassalByCategory',
            '/admin/fetch-service/massal' => 'admin/fetch-service/Massal',
            '/admin/fetch-service/get-services' => 'admin/fetch-service/GetServices',
        ];

        foreach ($expectations as $url => $component) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url.' -> '.$response->headers->get('Location'));
            $response->assertInertia(fn (Assert $page) => $page->component($component));
        }
        $this->getJson('/admin/service-category/get-data')->assertOk()->assertJsonStructure(['data']);
        $this->getJson('/admin/service-recommended/service-list')->assertOk();

        // Route aksi massal & fetch harus terwiring: payload kosong = 422, bukan 404/405.
        foreach ([
            '/admin/service/bulk',
            '/admin/auto-desc/bulk-delete',
            '/admin/replace-keyword/bulk-delete',
            '/admin/service-recommended/bulk-delete',
            '/admin/service-category/bulk-delete',
        ] as $bulkUrl) {
            $this->postJson($bulkUrl, [])->assertStatus(422);
        }

        foreach ([
            '/admin/fetch-service/by-id/fetch',
            '/admin/fetch-service/single/categories',
            '/admin/fetch-service/single/services',
            '/admin/fetch-service/single/import',
            '/admin/fetch-service/cat-on-cat/categories',
            '/admin/fetch-service/cat-on-cat/import',
            '/admin/fetch-service/massal-by-category/categories',
            '/admin/fetch-service/massal-by-category/import',
            '/admin/fetch-service/massal/import',
            '/admin/fetch-service/get-services/fetch',
            '/admin/fetch-service/get-services/import',
        ] as $fetchUrl) {
            $this->postJson($fetchUrl, [])->assertStatus(422);
        }

        // Stub jujur: tabel sms_gateway/access/location tidak ada di skema legacy -> redirect + flash.
        $this->get('/admin/sms-gateways')->assertRedirect();
        $this->get('/admin/access')->assertRedirect();
        $this->get('/admin/location-users')->assertRedirect();
    }

    public function test_user_pages_render_after_login(): void
    {
        $user = User::query()->orderBy('id')->first();
        if (! $user) {
            $this->markTestSkipped('Tidak ada baris user di database untuk smoke test.');
        }

        $this->actingAs($user, 'web');

        $expectations = [
            '/dashboard' => 'user/dashboard',
            '/order' => 'user/order/single',
            '/order/history' => 'user/order/history',
            '/deposit/new' => 'user/deposit/new',
            '/deposit/history' => 'user/deposit/history',
            '/ticket' => 'user/ticket/index',
            '/ticket/create' => 'user/ticket/new',
            '/user/settings' => 'user/profile/index',
            '/staff/referral' => 'user/staff/referral',
            '/info' => 'guest/Info',
            '/hall-of-fame' => 'guest/HallOfFame',
            '/monitoring' => 'guest/Monitoring',
            '/order/refill-history' => 'user/order/refill-history',
            '/service-log' => 'guest/ServiceLog',
        ];

        $this->withWebsiteConfig(['hall_of_fame_show' => 'on', 'monitoring_show' => 'on'], function () use ($expectations): void {
            foreach ($expectations as $url => $component) {
                $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component($component));
            }

            // Route massal sudah digabung ke POST /order (order_mode=mass).
            $this->get('/order/massal')->assertNotFound();
        });

        // CI Auth::index: user yang sudah login membuka "/" diarahkan ke Dashboard.
        $this->get('/')->assertRedirect('/dashboard');
    }

    public function test_admin_monitoring_renders_when_public_feature_is_off(): void
    {
        $admin = Admin::query()->first();
        if (! $admin) {
            $this->markTestSkipped('Tidak ada baris admin di database untuk smoke test.');
        }

        $this->actingAs($admin, 'admin');

        $this->withWebsiteConfig(['monitoring_show' => 'off'], function (): void {
            $this->get('/admin/monitoring')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('guest/Monitoring')
                    ->where('enabled', false)
                );
        });
    }

    public function test_feature_gated_pages_return_not_found_when_disabled(): void
    {
        $user = User::query()->orderBy('id')->first();
        if (! $user) {
            $this->markTestSkipped('Tidak ada baris user di database untuk smoke test.');
        }

        $this->actingAs($user, 'web');

        $this->withWebsiteConfig(['hall_of_fame_show' => 'off', 'monitoring_show' => 'off'], function (): void {
            $this->get('/hall-of-fame')->assertNotFound();
            $this->get('/monitoring')->assertNotFound();
        });
    }

    /**
     * Set website_config sementara lalu restore nilai lama di finally.
     *
     * @param array<string, string> $values
     */
    private function withWebsiteConfig(array $values, callable $callback): mixed
    {
        $original = [];

        foreach (array_keys($values) as $name) {
            $row = DB::table('website_config')
                ->where('name', $name)
                ->orderBy('id')
                ->first(['id', 'value']);

            $original[$name] = $row === null
                ? null
                : [
                    'id' => (int) $row->id,
                    'value' => $row->value === null ? null : (string) $row->value,
                ];
        }

        try {
            foreach ($values as $name => $value) {
                $existing = DB::table('website_config')
                    ->where('name', $name)
                    ->orderBy('id')
                    ->first(['id']);

                if ($existing !== null) {
                    DB::table('website_config')->where('id', $existing->id)->update(['value' => $value]);
                } else {
                    DB::table('website_config')->insert(['name' => $name, 'value' => $value]);
                }
            }

            return $callback();
        } finally {
            foreach ($original as $name => $snapshot) {
                if ($snapshot === null) {
                    DB::table('website_config')->where('name', $name)->delete();

                    continue;
                }

                DB::table('website_config')->where('name', $name)->update(['value' => $snapshot['value']]);

                if (! DB::table('website_config')->where('name', $name)->exists()) {
                    DB::table('website_config')->insert([
                        'id' => $snapshot['id'],
                        'name' => $name,
                        'value' => $snapshot['value'],
                    ]);
                }
            }
        }
    }
}
