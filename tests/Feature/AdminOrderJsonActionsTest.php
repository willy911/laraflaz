<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\OrderController;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji respons JSON aksi tabel admin order (status, refund, force-refill,
 * force-cancel, destroy) untuk request fetch/AJAX.
 *
 * Request JSON murni -> HTTP 200 `{status:true,message}` atau HTTP 422/403
 * `{status:false,message}`. Request non-JSON/Inertia tetap redirect + flash
 * seperti perilaku lama.
 *
 * WAJIB DB_DATABASE=fp_test_dev — data disposable berprefix
 * `zz_adminorderjson` dibuat di setUp dan dibersihkan total di tearDown.
 */
class AdminOrderJsonActionsTest extends TestCase
{
    private const PREFIX = 'zz_adminorderjson';

    private const OWNER_USERNAME = 'zz_adminorderjson_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_adminorderjson_admin';

    private const OWNER_ERROR = 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.';

    private ?Admin $owner = null;

    private ?Admin $plainAdmin = null;

    private int $userId = 0;

    private int $apiId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin order JSON actions tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        Http::fake();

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
            $this->owner = null;
            $this->plainAdmin = null;
            $this->userId = 0;
            $this->apiId = 0;
            parent::tearDown();
        }
    }

    public function test_status_json_success_error_and_validation(): void
    {
        $this->actingAs($this->owner, 'admin');

        $orderId = $this->makeOrder(['status' => 'Pending']);

        $this->postJson("/admin/order/{$orderId}/status", ['status' => 'Processing'])
            ->assertOk()
            ->assertExactJson([
                'status' => true,
                'message' => 'Data #'.$orderId.' berhasil diubah.',
            ]);

        $this->assertSame('Processing', (string) DB::table('order_list')->where('id', $orderId)->value('status'));

        // Error/Partial ditolak sebagai error bisnis JSON 422.
        $this->postJson("/admin/order/{$orderId}/status", ['status' => 'Error'])
            ->assertStatus(422)
            ->assertExactJson([
                'status' => false,
                'message' => 'Status Error/Partial hanya dapat diubah melalui aksi Refund eksplisit.',
            ]);
        $this->assertSame('Processing', (string) DB::table('order_list')->where('id', $orderId)->value('status'));

        // Validasi Laravel tetap mengalir sebagai 422 JSON standar.
        $this->postJson("/admin/order/{$orderId}/status", ['status' => 'Bogus'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // Deteksi JSON via X-Requested-With (fetch tanpa Accept JSON eksplisit).
        $this->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => '*/*',
        ])->post("/admin/order/{$orderId}/status", ['status' => 'Success'])
            ->assertOk()
            ->assertExactJson([
                'status' => true,
                'message' => 'Data #'.$orderId.' berhasil diubah.',
            ]);
    }

    public function test_refund_json_success_and_business_error(): void
    {
        $this->actingAs($this->owner, 'admin');

        $successOrderId = $this->makeOrder(['status' => 'Success']);
        $this->postJson("/admin/order/{$successOrderId}/refund", ['status' => 'Error'])
            ->assertStatus(422)
            ->assertExactJson([
                'status' => false,
                'message' => 'Hanya pesanan berstatus Error atau Partial yang dapat direfund.',
            ]);

        $refundOrderId = $this->makeOrder([
            'status' => 'Error',
            'quantity' => 100,
            'price' => 5000.0,
            'profit' => 500.0,
            'is_refund' => 0,
            'remains' => 0,
        ]);

        $this->postJson("/admin/order/{$refundOrderId}/refund", ['status' => 'Error'])
            ->assertOk()
            ->assertExactJson([
                'status' => true,
                'message' => 'Refund order #'.$refundOrderId.' berhasil diproses.',
            ]);

        $this->assertSame(1, (int) DB::table('order_list')->where('id', $refundOrderId)->value('is_refund'));
        $this->assertSame(6000.0, (float) DB::table('user')->where('id', $this->userId)->value('balance'));

        // Refund kedua ditolak sebagai error bisnis JSON 422.
        $this->postJson("/admin/order/{$refundOrderId}/refund", ['status' => 'Error'])
            ->assertStatus(422)
            ->assertExactJson([
                'status' => false,
                'message' => 'Pesanan sudah direfund.',
            ]);
    }

    public function test_force_refill_and_force_cancel_json_success_and_business_error(): void
    {
        $this->actingAs($this->owner, 'admin');

        $refillOrderId = $this->makeOrder(['status' => 'Success', 'is_refill' => 1]);
        $this->postJson("/admin/order/{$refillOrderId}/force-refill")
            ->assertOk()
            ->assertExactJson([
                'status' => true,
                'message' => 'Force refill berhasil diproses.',
            ]);
        $this->assertSame(1, (int) DB::table('refill_list')->where('order_id', $refillOrderId)->count());

        $refillDisabledId = $this->makeOrder(['status' => 'Success', 'is_refill' => 0]);
        $this->postJson("/admin/order/{$refillDisabledId}/force-refill")
            ->assertStatus(422)
            ->assertExactJson([
                'status' => false,
                'message' => 'Layanan ini tidak mendukung refill.',
            ]);

        $cancelOrderId = $this->makeOrder(['status' => 'Pending', 'is_cancel' => 1]);
        $this->postJson("/admin/order/{$cancelOrderId}/force-cancel")
            ->assertOk()
            ->assertExactJson([
                'status' => true,
                'message' => 'Force cancel berhasil diproses.',
            ]);
        $this->assertSame(1, (int) DB::table('cancel_list')->where('order_id', $cancelOrderId)->count());

        $cancelDisabledId = $this->makeOrder(['status' => 'Pending', 'is_cancel' => 0]);
        $this->postJson("/admin/order/{$cancelDisabledId}/force-cancel")
            ->assertStatus(422)
            ->assertExactJson([
                'status' => false,
                'message' => 'Layanan ini tidak mendukung cancel.',
            ]);

        Http::assertNothingSent();
    }

    public function test_destroy_json_success_and_missing_model(): void
    {
        $this->actingAs($this->owner, 'admin');

        $orderId = $this->makeOrder();

        $this->deleteJson("/admin/order/{$orderId}")
            ->assertOk()
            ->assertExactJson([
                'status' => true,
                'message' => 'Data #'.$orderId.' berhasil dihapus.',
            ]);
        $this->assertSame(0, (int) DB::table('order_list')->where('id', $orderId)->count());

        $this->deleteJson('/admin/order/999999999')
            ->assertNotFound();
    }

    public function test_owner_denied_json_returns_403_with_status_false(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');

        $controller = app(OrderController::class);

        $cases = [
            ['updateStatus', 'POST', ['status' => 'Pending']],
            ['refund', 'POST', ['status' => 'Error']],
            ['forceRefill', 'POST', []],
            ['forceCancel', 'POST', []],
            ['destroy', 'DELETE', []],
        ];

        foreach ($cases as [$method, $httpMethod, $payload]) {
            $jsonRequest = Request::create("/admin/order/1/{$method}", $httpMethod, $payload);
            $jsonRequest->headers->set('Accept', 'application/json');
            $jsonRequest->setUserResolver(fn () => $this->plainAdmin);

            $jsonResponse = $controller->{$method}($jsonRequest, 1);

            $this->assertInstanceOf(JsonResponse::class, $jsonResponse, "{$method} harus membalas JSON untuk non-owner JSON.");
            $this->assertSame(403, $jsonResponse->getStatusCode());
            $this->assertSame(
                ['status' => false, 'message' => self::OWNER_ERROR],
                $jsonResponse->getData(true)
            );

            $webRequest = Request::create("/admin/order/1/{$method}", $httpMethod, $payload);
            $webRequest->setUserResolver(fn () => $this->plainAdmin);

            $webResponse = $controller->{$method}($webRequest, 1);

            $this->assertInstanceOf(RedirectResponse::class, $webResponse, "{$method} non-JSON tetap redirect.");
            $this->assertStringEndsWith('/admin', $webResponse->getTargetUrl());
            $this->assertSame(self::OWNER_ERROR, (string) $webResponse->getSession()?->get('responseError'));
        }
    }

    public function test_non_json_and_inertia_requests_keep_redirect_and_flash(): void
    {
        $this->actingAs($this->owner, 'admin');

        $statusOrderId = $this->makeOrder(['status' => 'Pending']);
        $this->post("/admin/order/{$statusOrderId}/status", ['status' => 'Processing'])
            ->assertRedirect('/admin/order')
            ->assertSessionHas('responseSuccess', 'Data #'.$statusOrderId.' berhasil diubah.');

        $this->post("/admin/order/{$statusOrderId}/status", ['status' => 'Error'])
            ->assertRedirect('/admin/order')
            ->assertSessionHas('responseError', 'Status Error/Partial hanya dapat diubah melalui aksi Refund eksplisit.');

        $refundDisabledId = $this->makeOrder(['status' => 'Success']);
        $this->post("/admin/order/{$refundDisabledId}/refund", ['status' => 'Error'])
            ->assertRedirect('/admin/order')
            ->assertSessionHas('responseError', 'Hanya pesanan berstatus Error atau Partial yang dapat direfund.');

        $refillOrderId = $this->makeOrder(['status' => 'Success', 'is_refill' => 1]);
        $this->post("/admin/order/{$refillOrderId}/force-refill")
            ->assertRedirect('/admin/order')
            ->assertSessionHas('responseSuccess', 'Force refill berhasil diproses.');

        $cancelOrderId = $this->makeOrder(['status' => 'Pending', 'is_cancel' => 1]);
        $this->post("/admin/order/{$cancelOrderId}/force-cancel")
            ->assertRedirect('/admin/order')
            ->assertSessionHas('responseSuccess', 'Force cancel berhasil diproses.');

        $destroyOrderId = $this->makeOrder();
        $this->delete("/admin/order/{$destroyOrderId}")
            ->assertRedirect('/admin/order')
            ->assertSessionHas('responseSuccess', 'Data #'.$destroyOrderId.' berhasil dihapus.');

        // Request Inertia (X-Inertia) tetap redirect + flash meski Accept JSON.
        $inertiaOrderId = $this->makeOrder(['status' => 'Pending']);
        $response = $this->withHeaders([
            'X-Inertia' => 'true',
            'Accept' => 'application/json',
        ])->post("/admin/order/{$inertiaOrderId}/status", ['status' => 'Processing']);

        $response->assertRedirect('/admin/order');
        $response->assertSessionHas('responseSuccess', 'Data #'.$inertiaOrderId.' berhasil diubah.');
        $this->assertSame('Processing', (string) DB::table('order_list')->where('id', $inertiaOrderId)->value('status'));
    }

    private function makeDisposableRows(): void
    {
        $now = now()->toDateTimeString();

        DB::table('admin')->insert([
            'username' => self::OWNER_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Order JSON Owner',
            'level' => 'owner',
        ]);
        DB::table('admin')->insert([
            'username' => self::PLAIN_ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Order JSON Admin',
            'level' => 'admin',
        ]);

        $this->owner = Admin::query()->where('username', self::OWNER_USERNAME)->firstOrFail();
        $this->plainAdmin = Admin::query()->where('username', self::PLAIN_ADMIN_USERNAME)->firstOrFail();

        $this->userId = (int) DB::table('user')->insertGetId([
            'username' => self::PREFIX.'_user',
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Order JSON User',
            'email' => self::PREFIX.'_user@test.local',
            'balance' => 1000.0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->apiId = (int) DB::table('api')->insertGetId([
            'name' => self::PREFIX.'_api_'.Str::lower(Str::random(8)),
            'api_id' => 'zz-adminorderjson-'.Str::lower(Str::random(8)),
            'api_key' => 'zz-adminorderjson-key-'.Str::lower(Str::random(8)),
            'secret_key' => Str::random(16),
            'is_manual' => 1,
            'status' => 1,
        ]);
    }

    private function makeOrder(array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return (int) DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $this->userId,
            'service_id' => null,
            'service' => 'ZZ Admin Order JSON Service',
            'target' => 'https://example.test/'.self::PREFIX.'/'.Str::lower(Str::random(8)),
            'quantity' => 100,
            'price' => 5000.0,
            'profit' => 0.0,
            'status' => 'Pending',
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0.0,
            'api_id' => $this->apiId,
            'api_order_id' => 'zz-adminorderjson-poid-'.Str::lower(Str::random(8)),
            'next_refill' => now()->addDays(30)->toDateTimeString(),
            'next_cancel' => now()->addDays(30)->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function cleanupDisposableRows(): void
    {
        $userIds = DB::table('user')->where('username', 'like', self::PREFIX.'_%')->pluck('id')->all();

        if ($userIds !== []) {
            DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
            DB::table('cancel_list')->whereIn('user_id', $userIds)->delete();
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        $apiIds = DB::table('api')->where('name', 'like', self::PREFIX.'_%')->pluck('id')->all();

        if ($apiIds !== []) {
            DB::table('api_request_param')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_cancel')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_refill')->whereIn('api_id', $apiIds)->delete();
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }

        DB::table('admin')
            ->whereIn('username', [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME])
            ->delete();
    }
}
