<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Rest\V1\OrderController;
use App\Http\Controllers\Api\Rest\V1\ServiceController;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * Uji hardening REST API v1:
 *  - S9 : listing/show service hanya mengekspos service api = 1.
 *  - S11: order store selalu memakai IP request, bukan input klien.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — data disposable
 * berprefix `zz_api_hard` dibuat dan dibersihkan total di tearDown.
 */
class RestApiHardeningTest extends TestCase
{
    private const PREFIX = 'zz_api_hard';

    private ?User $testUser = null;

    /** @var array<int, int> */
    private array $orderIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('REST API hardening tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'service', 'service_category', 'order_list', 'api', 'log_balance_usage'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('REST API hardening tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        $this->cleanup();
        $this->testUser = $this->makeTestUser();
    }

    protected function tearDown(): void
    {
        $remaining = null;

        try {
            $this->cleanup();

            if (env('DB_DATABASE') === 'fp_test_dev') {
                try {
                    $remaining = DB::table('user')
                        ->where('username', 'like', self::PREFIX . '%')
                        ->count()
                        + DB::table('service')
                        ->where('name', 'like', self::PREFIX . '%')
                        ->count()
                        + DB::table('service_category')
                        ->where('name', 'like', self::PREFIX . '%')
                        ->count()
                        + DB::table('api')
                        ->where('name', 'like', self::PREFIX . '%')
                        ->count();
                } catch (Throwable) {
                    $remaining = null;
                }
            }
        } finally {
            $this->testUser = null;
            $this->orderIds = [];

            if ($remaining !== null) {
                $this->assertSame(0, $remaining, 'Cleanup must leave zero zz_api_hard rows.');
            }

            parent::tearDown();
        }
    }

    public function test_s9_services_index_and_show_only_expose_api_enabled_services(): void
    {
        $token = Str::lower(Str::random(8));
        $categoryId = $this->makeCategory($token);
        $apiId = $this->makeManualProvider($token);

        $nonApiServiceId = $this->makeService($categoryId, $apiId, $token . 'nonapi', 1, 0);
        $apiServiceId = $this->makeService($categoryId, $apiId, $token . 'api', 1, 1);

        $controller = app(ServiceController::class);

        $index = $controller->index($this->requestFor(
            $this->testUser,
            'GET',
            '/api/v1/services',
            ['search' => $token, 'per_page' => 100]
        ));

        $this->assertSame(200, $index->getStatusCode());
        $ids = array_column($this->decode($index)['data'] ?? [], 'id');

        $this->assertContains($apiServiceId, $ids);
        $this->assertNotContains($nonApiServiceId, $ids);

        $shownApi = $controller->show($this->requestFor($this->testUser), $apiServiceId);
        $this->assertSame(200, $shownApi->getStatusCode());
        $this->assertSame($apiServiceId, $this->decode($shownApi)['data']['id'] ?? null);

        $shownNonApi = $controller->show($this->requestFor($this->testUser), $nonApiServiceId);
        $this->assertSame(404, $shownNonApi->getStatusCode());
        $this->assertSame(['message' => 'Data tidak ditemukan.'], $this->decode($shownNonApi));
    }

    public function test_s11_order_store_ignores_client_ip_address_input(): void
    {
        $token = Str::lower(Str::random(8));
        $categoryId = $this->makeCategory($token);
        $apiId = $this->makeManualProvider($token);
        $serviceId = $this->makeService($categoryId, $apiId, $token . 'order', 1, 1);

        $requestIp = '198.51.100.23';
        $fakeClientIp = '203.0.113.9';

        $request = Request::create(
            '/api/v1/orders',
            'POST',
            [
                'service_id' => $serviceId,
                'target' => 'https://example.test/' . self::PREFIX . '-' . $token,
                'quantity' => 1,
                'ip_address' => $fakeClientIp,
            ],
            [],
            [],
            ['REMOTE_ADDR' => $requestIp]
        );
        $request->setUserResolver(fn () => $this->testUser);

        $response = app(OrderController::class)->store($request);

        $this->assertSame(201, $response->getStatusCode());

        $orderId = (int) ($this->decode($response)['data']['id'] ?? 0);
        $this->assertGreaterThan(0, $orderId);
        $this->orderIds[] = $orderId;

        $storedIp = DB::table('order_list')->where('id', $orderId)->value('ip_address');

        $this->assertSame($requestIp, $storedIp);
        $this->assertNotSame($fakeClientIp, $storedIp);
    }

    private function decode(JsonResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($decoded, 'Response must be a JSON object.');

        return $decoded;
    }

    private function requestFor(User $user, string $method = 'GET', string $uri = '/api/v1/hardening-test', array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function makeCategory(string $token): int
    {
        return (int) DB::table('service_category')->insertGetId([
            'slug' => self::PREFIX . '-' . $token . '-' . Str::lower(Str::random(6)),
            'name' => self::PREFIX . ' ' . $token,
        ]);
    }

    private function makeManualProvider(string $token): int
    {
        return (int) DB::table('api')->insertGetId([
            'name' => self::PREFIX . ' ' . $token . ' ' . Str::lower(Str::random(6)),
            'api_id' => self::PREFIX . '-' . $token,
            'api_key' => 'zz-api-key',
            'secret_key' => 'zz-secret-key',
            'status' => 1,
            'is_manual' => 1,
            'is_auto_update' => 0,
            'balance' => 0,
        ]);
    }

    private function makeService(int $categoryId, int $apiId, string $token, int $status, int $api): int
    {
        return (int) DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => $apiId,
            'api_service_id' => random_int(100000, 999999),
            'name' => self::PREFIX . ' ' . $token,
            'description' => 'disposable hardening test service',
            'price' => 1000,
            'profit' => 100,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 10,
            'status' => $status,
            'api' => $api,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 0,
            'type' => 'Default',
            'time' => 'New Service',
            'updated_at' => now()->toDateTimeString(),
        ]);
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();
        $username = self::PREFIX . '_' . Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('rest-api-hardening-test-password'),
            'full_name' => 'REST API Hardening Test',
            'email' => $username . '@example.test',
            'balance' => 1000000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'whatsapp_number' => '081200000003',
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

    private function cleanup(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::PREFIX . '%')
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        $serviceIds = DB::table('service')
            ->where('name', 'like', self::PREFIX . '%')
            ->pluck('id')
            ->all();

        if ($serviceIds !== []) {
            DB::table('order_list')->whereIn('service_id', $serviceIds)->delete();
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }

        DB::table('service_category')
            ->where('name', 'like', self::PREFIX . '%')
            ->delete();

        DB::table('api')
            ->where('name', 'like', self::PREFIX . '%')
            ->delete();
    }
}
