<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\User;
use App\Services\Order\OrderPlacementException;
use App\Services\Order\OrderPlacementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji validasi quantity order (S12):
 *  - quantity non-turunan wajib bilangan bulat positif (0/negatif/desimal/
 *    teks ditolak) dan dibatasi maksimum wajar 1.000.000.000;
 *  - layanan dengan max <= 0 ditolak (bukan tanpa batas);
 *  - quantity di atas max layanan ditolak;
 *  - Custom Comments dengan comments kosong ditolak (turunan 0);
 *  - Package web memakai max layanan dan mengabaikan input quantity;
 *  - controller store/storeMassal memvalidasi quantity dengan rule ketat.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua fixture disposable berprefix
 * `zz_oqv_` (user/service/api) dan dibersihkan di setUp + tearDown.
 */
class OrderQuantityValidationTest extends TestCase
{
    private const USER_PREFIX = 'zz_oqv_user_';

    private const SERVICE_PREFIX = 'zz_oqv_svc_';

    private const API_PREFIX = 'zz_oqv_api_';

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
            $this->markTestSkipped('Order quantity validation tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'service', 'service_category', 'order_list', 'log_balance_usage', 'api', 'api_order'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Order quantity validation tests require the fp_test_dev '.$table.' table.');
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

    public function test_service_rejects_zero_negative_decimal_and_non_integer_quantity(): void
    {
        $user = $this->makeUser(1000000.0);
        $service = $this->makeService($this->makeApi(true), [
            'min' => 0,
            'max' => 1000,
        ]);

        foreach ([0, -1, 1.5, '1.5', 'abc', '', null, '1e3', '+5', '0', ' 0 ', '2.0'] as $invalidQuantity) {
            $this->assertQuantityRejected(function () use ($user, $service, $invalidQuantity): void {
                app(OrderPlacementService::class)->place($user, [
                    'service_id' => (int) $service->id,
                    'target' => 'https://example.test/zz_oqv_invalid',
                    'quantity' => $invalidQuantity,
                    'ip_address' => '127.0.0.1',
                ], 'web');
            });
        }

        $this->assertSame(0, DB::table('order_list')->where('user_id', $user->id)->count());
        $this->assertEqualsWithDelta(1000000.0, (float) DB::table('user')->where('id', $user->id)->value('balance'), 0.001);
    }

    public function test_service_accepts_strict_positive_integer_int_and_digit_string(): void
    {
        $user = $this->makeUser(1000000.0);
        $service = $this->makeService($this->makeApi(true), [
            'min' => 1,
            'max' => 1000,
        ]);

        $placement = app(OrderPlacementService::class);

        $fromInt = $placement->place($user, [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_oqv_valid_int',
            'quantity' => 5,
            'ip_address' => '127.0.0.1',
        ], 'web');

        $fromString = $placement->place($user, [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_oqv_valid_string',
            'quantity' => '7',
            'ip_address' => '127.0.0.1',
        ], 'web');

        $this->assertSame(5, (int) $fromInt->quantity);
        $this->assertSame(7, (int) $fromString->quantity);
        $this->assertSame(2, DB::table('order_list')->where('user_id', $user->id)->count());
    }

    public function test_service_max_zero_is_rejected_for_web_and_api(): void
    {
        $user = $this->makeUser(1000000.0);
        $service = $this->makeService($this->makeApi(true), [
            'min' => 0,
            'max' => 0,
        ]);

        foreach (['web', 'api'] as $channel) {
            $this->assertQuantityRejected(function () use ($user, $service, $channel): void {
                app(OrderPlacementService::class)->place($user, [
                    'service_id' => (int) $service->id,
                    'target' => 'https://example.test/zz_oqv_max_zero',
                    'quantity' => 5,
                    'ip_address' => '127.0.0.1',
                ], $channel);
            });
        }

        $this->assertSame(0, DB::table('order_list')->where('user_id', $user->id)->count());
    }

    public function test_quantity_above_service_max_and_above_upper_bound_is_rejected(): void
    {
        $user = $this->makeUser(1000000.0);
        $apiId = $this->makeApi(true);
        $service = $this->makeService($apiId, [
            'min' => 1,
            'max' => 10,
        ]);

        $this->assertQuantityRejected(function () use ($user, $service): void {
            app(OrderPlacementService::class)->place($user, [
                'service_id' => (int) $service->id,
                'target' => 'https://example.test/zz_oqv_over_max',
                'quantity' => 11,
                'ip_address' => '127.0.0.1',
            ], 'web');
        });

        $hugeService = $this->makeService($apiId, [
            'min' => 1,
            'max' => 1500000000,
        ]);

        $this->assertQuantityRejected(function () use ($user, $hugeService): void {
            app(OrderPlacementService::class)->place($user, [
                'service_id' => (int) $hugeService->id,
                'target' => 'https://example.test/zz_oqv_over_bound',
                'quantity' => 1000000001,
                'ip_address' => '127.0.0.1',
            ], 'web');
        });

        $this->assertSame(0, DB::table('order_list')->where('user_id', $user->id)->count());

        $maxAllowed = app(OrderPlacementService::class)->place($user, [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_oqv_at_max',
            'quantity' => 10,
            'ip_address' => '127.0.0.1',
        ], 'web');

        $this->assertSame(10, (int) $maxAllowed->quantity);
    }

    public function test_custom_comments_with_empty_comments_is_rejected(): void
    {
        $user = $this->makeUser(1000000.0);
        $service = $this->makeService($this->makeApi(true), [
            'type' => 'Custom Comments',
            'min' => 0,
            'max' => 100,
        ]);

        foreach (['', " \n \r\n ", null] as $emptyComments) {
            $this->assertQuantityRejected(function () use ($user, $service, $emptyComments): void {
                app(OrderPlacementService::class)->place($user, [
                    'service_id' => (int) $service->id,
                    'target' => 'https://example.test/zz_oqv_comments_empty',
                    'quantity' => 5,
                    'comments' => $emptyComments,
                    'ip_address' => '127.0.0.1',
                ], 'web');
            });
        }

        $this->assertSame(0, DB::table('order_list')->where('user_id', $user->id)->count());

        // Input quantity diabaikan; quantity turunan = jumlah baris non-kosong.
        $order = app(OrderPlacementService::class)->place($user, [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_oqv_comments_valid',
            'quantity' => 50,
            'comments' => "baris satu\n\nbaris dua",
            'ip_address' => '127.0.0.1',
        ], 'web');

        $this->assertSame(2, (int) $order->quantity);
    }

    public function test_package_web_uses_service_max_and_rejects_max_zero(): void
    {
        $user = $this->makeUser(1000000.0);
        $apiId = $this->makeApi(true);
        $package = $this->makeService($apiId, [
            'type' => 'Package',
            'min' => 1,
            'max' => 7,
        ]);

        $placement = app(OrderPlacementService::class);

        $order = $placement->place($user, [
            'service_id' => (int) $package->id,
            'target' => 'https://example.test/zz_oqv_package',
            'quantity' => 3,
            'ip_address' => '127.0.0.1',
        ], 'web');

        $this->assertSame(7, (int) $order->quantity);

        // Input quantity sembarang (di atas max) tetap tidak memengaruhi Package.
        $second = $placement->place($user, [
            'service_id' => (int) $package->id,
            'target' => 'https://example.test/zz_oqv_package_ignore',
            'quantity' => 999,
            'ip_address' => '127.0.0.1',
        ], 'web');

        $this->assertSame(7, (int) $second->quantity);

        $packageZero = $this->makeService($apiId, [
            'type' => 'Package',
            'min' => 0,
            'max' => 0,
        ]);

        $this->assertQuantityRejected(function () use ($placement, $user, $packageZero): void {
            $placement->place($user, [
                'service_id' => (int) $packageZero->id,
                'target' => 'https://example.test/zz_oqv_package_zero',
                'quantity' => 1,
                'ip_address' => '127.0.0.1',
            ], 'web');
        });
    }

    public function test_controller_store_validates_quantity_strictly(): void
    {
        $user = $this->makeUser(1000000.0);
        $service = $this->makeService($this->makeApi(true), [
            'min' => 1,
            'max' => 100,
        ]);

        foreach (['0', '-5', '1.5', 'abc', '1000000001'] as $invalidQuantity) {
            $response = $this->actingAs($user)->post('/order', [
                'service_id' => (int) $service->id,
                'target' => 'https://example.test/zz_oqv_controller_invalid',
                'quantity' => $invalidQuantity,
            ]);

            $response->assertSessionHasErrors('quantity');
        }

        $this->assertSame(0, DB::table('order_list')->where('user_id', $user->id)->count());

        // Lolos rule controller (<= 1e9) tetapi melebihi max layanan -> ditolak service.
        $overMax = $this->actingAs($user)->post('/order', [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_oqv_controller_over_max',
            'quantity' => '101',
        ]);

        $overMax->assertSessionHasErrors('service_id');
        $this->assertSame(0, DB::table('order_list')->where('user_id', $user->id)->count());

        $valid = $this->actingAs($user)->post('/order', [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_oqv_controller_valid',
            'quantity' => '5',
        ]);

        $order = DB::table('order_list')->where('user_id', $user->id)->first();
        $this->assertNotNull($order);
        $this->assertSame(5, (int) $order->quantity);
        $valid->assertRedirect('/order/history/'.$order->id);
    }

    public function test_controller_massal_validates_quantity_strictly(): void
    {
        $user = $this->makeUser(1000000.0);
        $service = $this->makeService($this->makeApi(true), [
            'min' => 1,
            'max' => 100,
        ]);

        foreach (['0', '-2', '2.5'] as $invalidQuantity) {
            $response = $this->actingAs($user)->post('/order', [
                'order_mode' => 'mass',
                'service_id' => (int) $service->id,
                'quantity' => $invalidQuantity,
                'targets' => ['https://example.test/zz_oqv_massal_invalid'],
            ]);

            $response->assertSessionHasErrors('quantity');
        }

        $this->assertSame(0, DB::table('order_list')->where('user_id', $user->id)->count());
    }

    private function assertQuantityRejected(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected OrderPlacementException for invalid quantity.');
        } catch (OrderPlacementException $e) {
            $this->assertSame('Jumlah pesanan tidak sesuai.', $e->getMessage());
        }
    }

    private function makeUser(float $balance): User
    {
        $username = self::USER_PREFIX.Str::lower(Str::random(10));
        $now = now()->toDateTimeString();

        $id = DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(16)),
            'full_name' => 'ZZ Order Quantity Validation',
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
            'description' => 'ZZ order quantity validation test service',
            'price' => 1000,
            'profit' => 400,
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
