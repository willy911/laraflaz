<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ApiCancelController;
use App\Http\Controllers\Admin\ApiOrderController;
use App\Http\Controllers\Admin\ApiRefillController;
use App\Http\Controllers\Admin\ApiRefillStatusController;
use App\Http\Controllers\Admin\BankAccountController;
use App\Http\Controllers\Admin\CustomPriceController;
use App\Http\Controllers\Admin\DirectDepositController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\RefillController;
use App\Http\Controllers\Admin\WebsiteConfigController;
use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Uji regresi gate owner modul admin sensitif (T1): route middleware
 * `admin.owner` + cek defensif controller (trait AuthorizesAdminOwner).
 *
 * Non-owner web -> redirect `/admin` + flash `responseError`; non-owner JSON
 * -> HTTP 403 {message}. WAJIB DB_DATABASE=fp_test_dev — test membuat dua
 * admin disposable berawalan "zz_owner_gate_" dan selalu membersihkannya di
 * setUp/tearDown, termasuk saat test gagal.
 */
class AdminOwnerGateTest extends TestCase
{
    private const OWNER_ERROR = 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.';

    private const OWNER_USERNAME = 'zz_owner_gate_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_owner_gate_admin';

    private Admin $owner;

    private Admin $plainAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin owner gate tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->owner = $this->makeAdmin(self::OWNER_USERNAME, 'owner', 'OwnerPass123');
        $this->plainAdmin = $this->makeAdmin(self::PLAIN_ADMIN_USERNAME, 'admin', 'AdminPass123');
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

    public function test_non_owner_is_redirected_from_owner_only_get_routes(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $urls = [
            '/admin/user',
            '/admin/service',
            '/admin/service-category',
            '/admin/order/report',
            '/admin/order/mass-edit',
            '/admin/deposit',
            '/admin/deposit/direct',
            '/admin/deposit-method',
            '/admin/balance-log',
            '/admin/api-providers',
            '/admin/custom-prices',
            '/admin/sms-gateways',
            '/admin/bank-accounts',
            '/admin/location-users',
            '/admin/access',
            '/admin/fetch-service/by-id',
            '/admin/website-config',
            '/admin/banner',
            '/admin/page',
            '/admin/info',
            '/admin/auto-desc',
            '/admin/replace-keyword',
            '/admin/service-recommended',
            '/admin/api-order',
            '/admin/api-profile',
            '/admin/api-service',
            '/admin/api-status',
            '/admin/api-cancel',
            '/admin/api-refill',
            '/admin/api-refill-status',
            '/admin/bank-mutation',
            '/admin/login-admin-log',
            '/admin/login-user-log',
            '/admin/register-log',
            '/admin/sms-log',
            '/admin/refill',
            '/admin/referral',
            '/admin/request-user',
        ];

        foreach ($urls as $url) {
            $response = $this->get($url);
            $response->assertRedirect('/admin');
            $response->assertSessionHas('responseError', self::OWNER_ERROR);
        }
    }

    public function test_non_owner_is_redirected_from_owner_only_write_routes(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $requests = [
            ['POST', '/admin/deposit/direct', []],
            ['POST', '/admin/website-config', []],
            ['POST', '/admin/website-config/smtp-test', []],
            ['POST', '/admin/website-config/cdn-test', []],
            ['POST', '/admin/order/1/status', ['status' => 'Pending']],
            ['POST', '/admin/refill/1/status', ['status' => 'Success']],
            ['POST', '/admin/api-order', []],
            ['PUT', '/admin/api-profile/1', []],
            ['POST', '/admin/api-cancel', []],
            ['POST', '/admin/api-refill', []],
            ['POST', '/admin/api-refill-status', []],
            ['PUT', '/admin/api-refill/1', []],
            ['POST', '/admin/bank-accounts', []],
            ['POST', '/admin/custom-prices', []],
            ['POST', '/admin/api-providers', []],
        ];

        foreach ($requests as [$method, $url, $payload]) {
            $response = $method === 'PUT'
                ? $this->put($url, $payload)
                : $this->post($url, $payload);

            $response->assertRedirect('/admin');
            $response->assertSessionHas('responseError', self::OWNER_ERROR);
        }
    }

    public function test_non_owner_json_request_is_forbidden_with_owner_error(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $this->getJson('/admin/bank-accounts')
            ->assertForbidden()
            ->assertJson(['message' => self::OWNER_ERROR]);
    }

    public function test_non_owner_can_still_access_legacy_non_owner_admin_pages(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        foreach ([
            '/admin',
            '/admin/order',
            '/admin/ticket',
            '/admin/deposit/report',
        ] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_owner_can_access_owner_only_pages(): void
    {
        $this->actingAs($this->owner, 'admin');

        $this->get('/admin/bank-accounts')->assertOk();
        $this->get('/admin/website-config')->assertOk();
        $this->get('/admin/api-cancel')->assertOk();
        $this->get('/admin/api-refill')->assertOk();
        $this->get('/admin/api-refill-status')->assertOk();
    }

    public function test_controller_methods_reject_non_owner_directly(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $this->assertOwnerRedirect(
            app(DirectDepositController::class)->store(
                Request::create('/admin/deposit/direct', 'POST', [])
            )
        );

        $this->assertOwnerRedirect(
            app(WebsiteConfigController::class)->index()
        );

        $this->assertOwnerRedirect(
            app(WebsiteConfigController::class)->update(
                Request::create('/admin/website-config', 'POST', [])
            )
        );

        $this->assertOwnerRedirect(
            app(WebsiteConfigController::class)->smtpTest(
                Request::create('/admin/website-config/smtp-test', 'POST')
            )
        );

        $this->assertOwnerRedirect(
            app(WebsiteConfigController::class)->cdnTest(
                Request::create('/admin/website-config/cdn-test', 'POST')
            )
        );

        $this->assertOwnerRedirect(
            app(BankAccountController::class)->index(
                Request::create('/admin/bank-accounts', 'GET')
            )
        );

        $this->assertOwnerRedirect(
            app(CustomPriceController::class)->index(
                Request::create('/admin/custom-prices', 'GET')
            )
        );

        $this->assertOwnerRedirect(
            app(RefillController::class)->index(
                Request::create('/admin/refill', 'GET')
            )
        );

        // Guard harus berjalan sebelum findOrFail; id 1 tidak perlu ada.
        $this->assertOwnerRedirect(
            app(OrderController::class)->updateStatus(
                Request::create('/admin/order/1/status', 'POST', ['status' => 'Pending']),
                1
            )
        );

        $this->assertOwnerRedirect(
            app(ApiOrderController::class)->index(
                Request::create('/admin/api-order', 'GET')
            )
        );

        $this->assertOwnerRedirect(
            app(ApiCancelController::class)->index(
                Request::create('/admin/api-cancel', 'GET')
            )
        );

        $this->assertOwnerRedirect(
            app(ApiRefillController::class)->index(
                Request::create('/admin/api-refill', 'GET')
            )
        );

        $this->assertOwnerRedirect(
            app(ApiRefillStatusController::class)->index(
                Request::create('/admin/api-refill-status', 'GET')
            )
        );
    }

    private function makeAdmin(string $username, string $level, string $password): Admin
    {
        DB::table('admin')->insert([
            'username' => $username,
            'password' => Hash::make($password),
            'full_name' => 'ZZ Owner Gate '.ucfirst($level),
            'level' => $level,
        ]);

        return Admin::query()->where('username', $username)->firstOrFail();
    }

    private function assertOwnerRedirect(mixed $response): void
    {
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin', $response->getTargetUrl());

        $session = $response->getSession();
        $this->assertNotNull($session, 'Redirect non-owner harus membawa flash session.');
        $this->assertSame(self::OWNER_ERROR, (string) $session->get('responseError', ''));
    }

    private function cleanupDisposableData(): void
    {
        DB::table('admin')
            ->whereIn('username', [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME])
            ->delete();
    }
}
