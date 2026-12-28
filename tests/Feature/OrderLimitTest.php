<?php

namespace Tests\Feature;

use App\Models\OrderList;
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
 * Uji penegakan setting website_config.limit_order pada penempatan order:
 *  - channel web dibatasi per user + target untuk status aktif
 *    Pending, Processing, In progress;
 *  - 'In progress' ikut dihitung (bug legacy yang hanya menghitung
 *    Pending/Processing);
 *  - status final (Success, Error, Partial) tidak dihitung;
 *  - target/user berbeda tidak saling memengaruhi;
 *  - limit_order 0/kosong/non-numerik menonaktifkan limit;
 *  - channel API tidak dibatasi (setara legacy CI);
 *  - retry idempotency mengembalikan order lama meski limit tercapai.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua fixture disposable berprefix
 * `zz_olimit_` (user/service/api) dan dibersihkan di setUp + tearDown.
 * Nilai website_config.limit_order asli disimpan dan di-restore di tearDown.
 */
class OrderLimitTest extends TestCase
{
    private const USER_PREFIX = 'zz_olimit_user_';

    private const SERVICE_PREFIX = 'zz_olimit_svc_';

    private const API_PREFIX = 'zz_olimit_api_';

    private const LIMIT_MESSAGE = 'Mohon menunggu sampai pesanan sebelumnya dengan target yang sama selesai diproses.';

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $serviceIds = [];

    /** @var list<int> */
    private array $apiIds = [];

    private bool $limitOrderCaptured = false;

    private bool $limitOrderRowExisted = false;

    private mixed $originalLimitOrder = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Order limit tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'service', 'service_category', 'order_list', 'log_balance_usage', 'api', 'api_order', 'website_config'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Order limit tests require the fp_test_dev '.$table.' table.');
            }
        }

        $this->cleanupAll();

        $row = DB::table('website_config')->where('name', 'limit_order')->first();
        $this->limitOrderRowExisted = $row !== null;
        $this->originalLimitOrder = $row?->value;
        $this->limitOrderCaptured = true;
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupAll();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test.
        }

        try {
            if ($this->limitOrderCaptured) {
                $this->restoreLimitOrder();
            }
        } catch (\Throwable) {
            // Restore best-effort; jangan tutupi hasil test.
        } finally {
            $this->userIds = [];
            $this->serviceIds = [];
            $this->apiIds = [];
            $this->limitOrderCaptured = false;
            parent::tearDown();
        }
    }

    public function test_web_orders_same_target_are_limited_to_limit_order(): void
    {
        $this->setLimitOrder('2');
        $user = $this->makeUser(100000.0);
        $service = $this->makeService($this->makeApi(true));
        $target = 'https://example.test/zz_olimit_same_target';

        $first = $this->placeOrder($user, $service, $target);
        $second = $this->placeOrder($user, $service, $target);

        $this->assertSame('Pending', $first->status);
        $this->assertSame('Pending', $second->status);

        $this->assertLimitRejected(function () use ($user, $service, $target): void {
            $this->placeOrder($user, $service, $target);
        });

        $orders = DB::table('order_list')->where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $orders);
        $this->assertSame('Pending', $orders[0]->status);
        $this->assertSame('Pending', $orders[1]->status);

        $expectedSpent = (float) $orders[0]->price + (float) $orders[1]->price;
        $balance = (float) DB::table('user')->where('id', $user->id)->value('balance');
        $this->assertEqualsWithDelta(100000.0 - $expectedSpent, $balance, 0.001);

        $this->assertSame(
            2,
            DB::table('log_balance_usage')
                ->where('user_id', $user->id)
                ->where('category', 'place order')
                ->count()
        );
        $this->assertSame(0, DB::table('log_balance_usage')->where('user_id', $user->id)->where('type', 'plus')->count());
    }

    public function test_in_progress_orders_count_toward_limit(): void
    {
        $this->setLimitOrder('2');
        $user = $this->makeUser(100000.0);
        $service = $this->makeService($this->makeApi(true));
        $target = 'https://example.test/zz_olimit_in_progress';

        $first = $this->placeOrder($user, $service, $target);
        $second = $this->placeOrder($user, $service, $target);

        // Regresi screenshot: order berubah menjadi 'In progress'.
        DB::table('order_list')->where('id', $first->id)->update(['status' => 'In progress']);
        DB::table('order_list')->where('id', $second->id)->update(['status' => 'In progress']);

        $this->assertLimitRejected(function () use ($user, $service, $target): void {
            $this->placeOrder($user, $service, $target);
        });

        $this->assertSame(2, DB::table('order_list')->where('user_id', $user->id)->count());
    }

    public function test_processing_orders_count_toward_limit(): void
    {
        $this->setLimitOrder('2');
        $user = $this->makeUser(100000.0);
        $service = $this->makeService($this->makeApi(true));
        $target = 'https://example.test/zz_olimit_processing';

        $first = $this->placeOrder($user, $service, $target);
        $second = $this->placeOrder($user, $service, $target);

        DB::table('order_list')->where('id', $first->id)->update(['status' => 'Processing']);
        DB::table('order_list')->where('id', $second->id)->update(['status' => 'In progress']);

        $this->assertLimitRejected(function () use ($user, $service, $target): void {
            $this->placeOrder($user, $service, $target);
        });

        $this->assertSame(2, DB::table('order_list')->where('user_id', $user->id)->count());
    }

    public function test_final_statuses_do_not_count_toward_limit(): void
    {
        $this->setLimitOrder('2');
        $user = $this->makeUser(100000.0);
        $service = $this->makeService($this->makeApi(true));
        $target = 'https://example.test/zz_olimit_final_status';

        foreach (['Success', 'Error', 'Partial'] as $status) {
            $order = $this->placeOrder($user, $service, $target);
            DB::table('order_list')->where('id', $order->id)->update(['status' => $status]);
        }

        // Tiga order final di atas tidak dihitung: dua order aktif masih boleh.
        $third = $this->placeOrder($user, $service, $target);
        $fourth = $this->placeOrder($user, $service, $target);

        $this->assertSame('Pending', $third->status);
        $this->assertSame('Pending', $fourth->status);

        $this->assertLimitRejected(function () use ($user, $service, $target): void {
            $this->placeOrder($user, $service, $target);
        });

        $this->assertSame(5, DB::table('order_list')->where('user_id', $user->id)->count());
    }

    public function test_different_target_or_user_does_not_count_toward_limit(): void
    {
        $this->setLimitOrder('2');
        $userA = $this->makeUser(100000.0);
        $userB = $this->makeUser(100000.0);
        $service = $this->makeService($this->makeApi(true));
        $targetA = 'https://example.test/zz_olimit_target_a';
        $targetB = 'https://example.test/zz_olimit_target_b';

        $this->placeOrder($userA, $service, $targetA);
        $this->placeOrder($userA, $service, $targetA);

        // Target berbeda milik user yang sama tetap boleh.
        $otherTargetOrder = $this->placeOrder($userA, $service, $targetB);
        $this->assertSame('Pending', $otherTargetOrder->status);

        // User berbeda untuk target yang sama tetap boleh.
        $otherUserOrder = $this->placeOrder($userB, $service, $targetA);
        $this->assertSame('Pending', $otherUserOrder->status);

        // Limit user A pada target A tetap berlaku.
        $this->assertLimitRejected(function () use ($userA, $service, $targetA): void {
            $this->placeOrder($userA, $service, $targetA);
        });
    }

    public function test_zero_empty_and_non_numeric_limit_order_disable_limit(): void
    {
        $user = $this->makeUser(100000.0);
        $service = $this->makeService($this->makeApi(true));

        foreach (['0', '', 'abc'] as $index => $value) {
            $this->setLimitOrder($value);
            $target = 'https://example.test/zz_olimit_disabled_'.$index;

            for ($i = 0; $i < 3; $i++) {
                $order = $this->placeOrder($user, $service, $target);
                $this->assertSame('Pending', $order->status);
            }

            $this->assertSame(
                3,
                DB::table('order_list')->where('user_id', $user->id)->where('target', $target)->count(),
                'limit_order='.var_export($value, true).' should disable the limit.'
            );
        }
    }

    public function test_api_channel_is_not_limited(): void
    {
        $this->setLimitOrder('2');
        $user = $this->makeUser(100000.0);
        $service = $this->makeService($this->makeApi(true));
        $target = 'https://example.test/zz_olimit_api_channel';

        for ($i = 0; $i < 3; $i++) {
            $order = $this->placeOrder($user, $service, $target, 'api');
            $this->assertSame('Pending', $order->status);
        }

        $this->assertSame(3, DB::table('order_list')->where('user_id', $user->id)->count());
    }

    public function test_idempotent_retry_returns_old_order_even_when_limit_reached(): void
    {
        $this->setLimitOrder('1');
        $user = $this->makeUser(100000.0);
        $service = $this->makeService($this->makeApi(true));
        $target = 'https://example.test/zz_olimit_idempotent';
        $key = 'zz-olimit-idem-'.Str::random(16);

        $data = [
            'service_id' => (int) $service->id,
            'target' => $target,
            'quantity' => 10,
            'ip_address' => '127.0.0.1',
            'idempotency_key' => $key,
        ];

        $first = app(OrderPlacementService::class)->place($user, $data, 'web');
        $second = app(OrderPlacementService::class)->place($user, $data, 'web');

        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame(1, DB::table('order_list')->where('user_id', $user->id)->count());
        $this->assertSame(
            1,
            DB::table('log_balance_usage')
                ->where('user_id', $user->id)
                ->where('category', 'place order')
                ->count()
        );
    }

    private function setLimitOrder(mixed $value): void
    {
        DB::table('website_config')->updateOrInsert(
            ['name' => 'limit_order'],
            ['value' => $value]
        );
    }

    private function restoreLimitOrder(): void
    {
        if ($this->limitOrderRowExisted) {
            DB::table('website_config')->where('name', 'limit_order')->update(['value' => $this->originalLimitOrder]);
        } else {
            DB::table('website_config')->where('name', 'limit_order')->delete();
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function placeOrder(User $user, Service $service, string $target, string $channel = 'web', array $extra = []): OrderList
    {
        return app(OrderPlacementService::class)->place($user, array_merge([
            'service_id' => (int) $service->id,
            'target' => $target,
            'quantity' => 10,
            'ip_address' => '127.0.0.1',
        ], $extra), $channel);
    }

    private function assertLimitRejected(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected OrderPlacementException for order limit.');
        } catch (OrderPlacementException $e) {
            $this->assertSame(self::LIMIT_MESSAGE, $e->getMessage());
        }
    }

    private function makeUser(float $balance): User
    {
        $username = self::USER_PREFIX.Str::lower(Str::random(10));
        $now = now()->toDateTimeString();

        $id = DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(16)),
            'full_name' => 'ZZ Order Limit',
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
            'description' => 'ZZ order limit test service',
            'price' => 100000,
            'profit' => 40000,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 100,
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
