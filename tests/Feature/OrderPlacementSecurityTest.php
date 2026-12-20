<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LegacyApiWriteController;
use App\Models\Service;
use App\Models\User;
use App\Services\Order\OrderPlacementException;
use App\Services\Order\OrderPlacementService;
use App\Support\LegacyCrypto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji keamanan penempatan order (T8):
 *  - Order + debit saldo di-commit SEBELUM HTTP ke provider.
 *  - Kegagalan provider mengompensasi saldo + order tanpa kredit ganda.
 *  - idempotency_key mencegah duplikasi sukses & panggilan provider.
 *  - Provider manual memakai api_order_id panjang tak tertebak, tanpa HTTP.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua fixture disposable berprefix
 * zz_ops_* (user/service/proxy/api/api_order) dan dibersihkan di
 * setUp + tearDown; data legacy lain tidak disentuh.
 */
class OrderPlacementSecurityTest extends TestCase
{
    private const USER_PREFIX = 'zz_ops_user_';

    private const SERVICE_PREFIX = 'zz_ops_svc_';

    private const API_PREFIX = 'zz_ops_api_';

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $serviceIds = [];

    /** @var list<int> */
    private array $apiIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Order placement security tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'service', 'service_category', 'order_list', 'log_balance_usage', 'api', 'api_order'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Order placement security tests require the fp_test_dev '.$table.' table.');
            }
        }

        $this->cleanupAll();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupAll();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test.
        } finally {
            $this->userIds = [];
            $this->serviceIds = [];
            $this->apiIds = [];
            parent::tearDown();
        }
    }

    public function test_provider_is_called_only_after_order_and_debit_committed(): void
    {
        $user = $this->makeUser(100000.0);
        $apiId = $this->makeApi(false);
        $endPoint = 'https://provider.example.test/zz_ops_'.Str::lower(Str::random(8));
        $this->makeApiOrder($apiId, $endPoint, 'order');
        $service = $this->makeService($apiId, [
            'price' => 100000,
            'profit' => 40000,
            'min' => 1,
            'max' => 1000,
        ]);

        $quantity = 100;
        $expectedPrice = $quantity * ((float) $service->price / 1000);

        $inside = [];
        Http::fake(function ($request) use (&$inside, $user): mixed {
            $row = DB::table('order_list')->where('user_id', $user->id)->orderByDesc('id')->first();
            $inside = [
                'url' => (string) $request->url(),
                'order' => $row,
                'balance' => (float) DB::table('user')->where('id', $user->id)->value('balance'),
            ];

            return Http::response(['order' => 'zz_ops_provider_42'], 200);
        });

        $order = app(OrderPlacementService::class)->place($user, [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_ops_target',
            'quantity' => $quantity,
            'ip_address' => '127.0.0.1',
        ], 'api');

        // Saat HTTP provider dipanggil: order Pending sudah ada & saldo sudah terpotong.
        $this->assertSame($endPoint, $inside['url'] ?? null);
        $this->assertNotNull($inside['order'] ?? null, 'Order must exist before provider HTTP call.');
        $this->assertSame((int) $order->id, (int) $inside['order']->id);
        $this->assertSame('Pending', $inside['order']->status);
        $this->assertNull($inside['order']->api_order_id);
        $this->assertEqualsWithDelta(100000.0 - $expectedPrice, $inside['balance'], 0.001);

        Http::assertSentCount(1);

        $final = DB::table('order_list')->where('id', $order->id)->first();
        $this->assertNotNull($final);
        $this->assertSame('Pending', $final->status);
        $this->assertSame('zz_ops_provider_42', (string) $final->api_order_id);
        $this->assertStringContainsString('zz_ops_provider_42', (string) $final->api_log_order);
        $this->assertSame('zz_ops_provider_42', (string) $order->api_order_id);
        $this->assertSame($apiId, (int) $final->api_id);

        $balanceAfter = (float) DB::table('user')->where('id', $user->id)->value('balance');
        $this->assertEqualsWithDelta(100000.0 - $expectedPrice, $balanceAfter, 0.001);
    }

    public function test_provider_500_compensates_balance_and_order_without_double_credit(): void
    {
        $this->assertProviderFailureCompensated(function (): void {
            Http::fake(fn () => Http::response('provider error', 500));
        }, 500);
    }

    public function test_provider_exception_compensates_balance_and_order_without_double_credit(): void
    {
        $this->assertProviderFailureCompensated(function (): void {
            Http::fake(function (): never {
                throw new \RuntimeException('provider connection failed');
            });
        }, null);
    }

    public function test_idempotency_key_prevents_duplicate_order_and_provider_call(): void
    {
        $user = $this->makeUser(10000.0);
        $apiId = $this->makeApi(false);
        $endPoint = 'https://provider.example.test/zz_ops_idem_'.Str::lower(Str::random(8));
        $this->makeApiOrder($apiId, $endPoint, 'order');
        $service = $this->makeService($apiId, [
            'price' => 100000,
            'profit' => 40000,
            'min' => 1,
            'max' => 1000,
        ]);

        Http::fake(fn () => Http::response(['order' => 'zz_ops_idem_1'], 200));

        $key = 'zz-ops-idem-'.Str::random(16);
        $data = [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_ops_idem',
            'quantity' => 100,
            'ip_address' => '127.0.0.1',
            'idempotency_key' => $key,
        ];

        $servicePlacement = app(OrderPlacementService::class);
        $first = $servicePlacement->place($user, $data, 'api');
        $second = $servicePlacement->place($user, $data, 'api');

        $this->assertSame((int) $first->id, (int) $second->id);
        Http::assertSentCount(1);

        $this->assertSame(1, DB::table('order_list')->where('user_id', $user->id)->count());
        $this->assertSame(
            1,
            DB::table('log_balance_usage')
                ->where('user_id', $user->id)
                ->where('category', 'place order')
                ->count()
        );

        // Saldo awal tepat sebesar harga order: hanya boleh terpotong sekali.
        $balanceAfter = (float) DB::table('user')->where('id', $user->id)->value('balance');
        $this->assertEqualsWithDelta(0.0, $balanceAfter, 0.001);
    }

    public function test_idempotency_key_is_forwarded_by_single_order_api_controller(): void
    {
        $user = $this->makeUser(50000.0);
        $apiId = $this->makeApi(false);
        $endPoint = 'https://provider.example.test/zz_ops_ctl_'.Str::lower(Str::random(8));
        $this->makeApiOrder($apiId, $endPoint, 'order');
        $service = $this->makeService($apiId, [
            'price' => 100000,
            'profit' => 40000,
            'min' => 1,
            'max' => 1000,
        ]);

        Http::fake(fn () => Http::response(['order' => 'zz_ops_ctl_1'], 200));

        $controller = app(LegacyApiWriteController::class);
        $payload = [
            'secret_key' => LegacyCrypto::encrypt((string) $user->id),
            'api_key' => (string) $user->api_key,
            'service' => (int) $service->id,
            'target' => 'https://example.test/zz_ops_ctl',
            'quantity' => 100,
        ];
        $idempotencyKey = 'zz-ops-ctl-'.Str::random(16);

        $firstRequest = Request::create('/api/order', 'POST', $payload, [], [], [
            'HTTP_IDEMPOTENCY_KEY' => $idempotencyKey,
        ]);
        $secondRequest = Request::create('/api/order', 'POST', $payload, [], [], [
            'HTTP_IDEMPOTENCY_KEY' => $idempotencyKey,
        ]);

        $first = $controller->order($firstRequest);
        $second = $controller->order($secondRequest);

        $this->assertTrue($first->getData(true)['status']);
        $this->assertTrue($second->getData(true)['status']);
        $this->assertSame((int) $first->getData(true)['data']['id'], (int) $second->getData(true)['data']['id']);
        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('order_list')->where('user_id', $user->id)->count());
    }

    public function test_manual_provider_uses_unpredictable_local_order_id_without_http(): void
    {
        $user = $this->makeUser(100000.0);
        $apiId = $this->makeApi(true);
        $service = $this->makeService($apiId, [
            'price' => 100000,
            'profit' => 40000,
            'min' => 1,
            'max' => 1000,
        ]);

        Http::fake();

        $order = app(OrderPlacementService::class)->place($user, [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_ops_manual',
            'quantity' => 100,
            'ip_address' => '127.0.0.1',
        ], 'api');

        Http::assertNothingSent();

        $row = DB::table('order_list')->where('id', $order->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->api_log_order);

        $apiOrderId = (string) $row->api_order_id;
        $this->assertGreaterThanOrEqual(16, strlen($apiOrderId));
        $this->assertDoesNotMatchRegularExpression('/^\d{4}$/', $apiOrderId);
        $this->assertStringStartsWith('MAN-', $apiOrderId);

        $balanceAfter = (float) DB::table('user')->where('id', $user->id)->value('balance');
        $this->assertEqualsWithDelta(90000.0, $balanceAfter, 0.001);
    }

    /**
     * Skenario provider gagal setelah reserve: saldo kembali, order Error +
     * refund, log minus + plus, tanpa kredit ganda.
     */
    private function assertProviderFailureCompensated(callable $fakeProvider, ?int $expectedStatus): void
    {
        $user = $this->makeUser(100000.0);
        $apiId = $this->makeApi(false);
        $endPoint = 'https://provider.example.test/zz_ops_fail_'.Str::lower(Str::random(8));
        $this->makeApiOrder($apiId, $endPoint, 'order');
        $service = $this->makeService($apiId, [
            'price' => 100000,
            'profit' => 40000,
            'min' => 1,
            'max' => 1000,
        ]);

        $fakeProvider();

        $expectedPrice = 100 * ((float) $service->price / 1000);

        try {
            app(OrderPlacementService::class)->place($user, [
                'service_id' => (int) $service->id,
                'target' => 'https://example.test/zz_ops_fail',
                'quantity' => 100,
                'ip_address' => '127.0.0.1',
            ], 'api');
            $this->fail('Expected OrderPlacementException when provider fails.');
        } catch (OrderPlacementException $e) {
            $this->assertSame('Layanan sedang mengalami gangguan', $e->getMessage());

            if ($expectedStatus === null) {
                $this->assertNotNull($e->getPrevious(), 'Thrown provider exception should be preserved as previous.');
            }
        }

        // Callback fake yang melempar exception tidak tercatat sebagai request terkirim.
        Http::assertSentCount($expectedStatus === null ? 0 : 1);

        $order = DB::table('order_list')->where('user_id', $user->id)->first();
        $this->assertNotNull($order, 'Reserved order must still exist as compensated Error row.');
        $this->assertSame('Error', $order->status);
        $this->assertSame(1, (int) $order->is_refund);
        $this->assertEqualsWithDelta(0.0, (float) $order->price, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $order->profit, 0.001);
        $this->assertEqualsWithDelta($expectedPrice, (float) $order->total_refund, 0.001);
        $this->assertNull($order->api_order_id);

        $balanceAfter = (float) DB::table('user')->where('id', $user->id)->value('balance');
        $this->assertEqualsWithDelta(100000.0, $balanceAfter, 0.001, 'Balance must be restored exactly once.');

        $logs = DB::table('log_balance_usage')
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $logs, 'Exactly one debit log and one refund log are expected.');
        $this->assertSame('minus', $logs[0]->type);
        $this->assertSame('place order', $logs[0]->category);
        $this->assertEqualsWithDelta($expectedPrice, (float) $logs[0]->amount, 0.001);

        $this->assertSame('plus', $logs[1]->type);
        $this->assertSame('refund order', $logs[1]->category);
        $this->assertEqualsWithDelta($expectedPrice, (float) $logs[1]->amount, 0.001);
        $this->assertSame('Pengembalian dana pesanan #'.$order->id.'.', (string) $logs[1]->description);
        $this->assertEqualsWithDelta(100000.0, (float) $logs[1]->last_balance, 0.001);
    }

    private function makeUser(float $balance): User
    {
        $username = self::USER_PREFIX.Str::lower(Str::random(10));
        $now = now()->toDateTimeString();

        $id = DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(16)),
            'full_name' => 'ZZ Order Placement Security',
            'email' => $username.'@example.test',
            'balance' => $balance,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'verification_key' => Str::random(40),
            'is_verif' => 1,
            'pin' => 0,
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->userIds[] = (int) $id;

        return User::query()->findOrFail($id);
    }

    private function makeApi(bool $manual): int
    {
        $id = DB::table('api')->insertGetId([
            'name' => self::API_PREFIX.Str::lower(Str::random(10)),
            'api_id' => '',
            'api_key' => '',
            'secret_key' => '',
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_auto_update' => 1,
            'balance' => 0,
            'status' => 1,
            'is_manual' => $manual ? 1 : 0,
        ]);
        $this->apiIds[] = (int) $id;

        return (int) $id;
    }

    private function makeApiOrder(int $apiId, string $endPoint, string $orderIdKey): void
    {
        DB::table('api_order')->insert([
            'api_id' => $apiId,
            'end_point' => $endPoint,
            'success_response' => '',
            'method' => 'POST',
            'order_id_key' => $orderIdKey,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeService(int $apiId, array $overrides = []): Service
    {
        $categoryId = (int) DB::table('service_category')->orderBy('id')->value('id');
        $this->assertGreaterThan(0, $categoryId, 'fp_test_dev must have a service_category row.');

        $defaults = [
            'service_category_id' => $categoryId,
            'api_id' => $apiId,
            'api_service_id' => 0,
            'name' => self::SERVICE_PREFIX.Str::lower(Str::random(10)),
            'description' => 'ZZ order placement security test service',
            'price' => 100000,
            'profit' => 40000,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 1000,
            'status' => 1,
            'api' => 1,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 1,
            'type' => 'Default',
            'time' => '1 minute',
            'updated_at' => now(),
        ];

        $id = DB::table('service')->insertGetId(array_merge($defaults, $overrides));
        $this->serviceIds[] = (int) $id;

        return Service::query()->findOrFail($id);
    }

    private function cleanupAll(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::USER_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $serviceIds = DB::table('service')
            ->where('name', 'like', self::SERVICE_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $apiIds = DB::table('api')
            ->where('name', 'like', self::API_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $userIds = array_values(array_unique(array_merge($userIds, $this->userIds)));
        $serviceIds = array_values(array_unique(array_merge($serviceIds, $this->serviceIds)));
        $apiIds = array_values(array_unique(array_merge($apiIds, $this->apiIds)));

        if ($userIds !== []) {
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            DB::table('custom_price')->whereIn('user_id', $userIds)->delete();
        }

        if ($serviceIds !== []) {
            DB::table('order_list')->whereIn('service_id', $serviceIds)->delete();
            DB::table('custom_price')->whereIn('service_id', $serviceIds)->delete();
        }

        if ($apiIds !== []) {
            DB::table('api_order')->whereIn('api_id', $apiIds)->delete();
            DB::table('service')->whereIn('api_id', $apiIds)->delete();
        }

        if ($serviceIds !== []) {
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }

        if ($apiIds !== []) {
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }

        if ($userIds !== []) {
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        $this->userIds = [];
        $this->serviceIds = [];
        $this->apiIds = [];
    }
}
