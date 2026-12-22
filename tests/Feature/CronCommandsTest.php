<?php

namespace Tests\Feature;

use App\Console\Commands\Cron\CronSyncOrderStatusCommand;
use App\Models\LogBalanceUsage;
use App\Models\OrderList;
use App\Models\Service;
use App\Models\ServiceStatsCache;
use App\Models\User;
use App\Services\Cron\ProviderParamBuilder;
use App\Services\Order\OrderPlacementService;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Uji perintah cronjob hasil porting cronjob/* CI.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — setUp menolak jalan
 * di database lain. Seluruh pemanggilan command dengan respons HTTP
 * deterministik (Http::fake) dibungkus satu transaksi lalu ROLLBACK
 * sehingga efek samping DB-lokal (refund, stats) tidak menetap. Dua
 * skenario DB-lokal (RefundOrders + RefreshStats) memakai data disposable
 * yang selalu dibersihkan di tearDown, termasuk saat test gagal.
 *
 * Data disposable: user 'zz_cron_refund_test', order ber-user tsb, dan
 * service 'zz_cron_stats_<random>' — semuanya dihapus pada tearDown.
 */
class CronCommandsTest extends TestCase
{
    private const TEST_USERNAME = 'zz_cron_refund_test';

    private const STATS_SERVICE_PREFIX = 'zz_cron_stats_';

    private const STATUS_API_ID = 990001;

    private const STATUS_ENDPOINT = 'https://zz-cron-status.test/status';

    private const STATUS_DUP_API_ID = 990002;

    private const STATUS_DUP_ENDPOINT = 'https://zz-cron-status-dup.test/status';

    /** @var list<string> */
    private const ALL_COMMANDS = [
        'flaz:cron-dana-balance',
        'flaz:cron-deposit-run',
        'flaz:cron-sync-services',
        'flaz:cron-sync-mutations',
        'flaz:cron-sync-order-status',
        'flaz:cron-refund-orders',
        'flaz:cron-run-refills',
        'flaz:cron-sync-refill-status',
        'flaz:cron-refresh-stats',
        'flaz:cron-backfill-stats',
    ];

    private ?User $testUser = null;

    private int $fakeSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Cron command tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->fakeSequence = 0;

        $this->cleanupTestData();
        $this->testUser = $this->makeTestUser();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestData();
        } catch (\Throwable) {
            // Cleanup best-effort; hasil test tetap dilaporkan apa adanya.
        } finally {
            $this->testUser = null;
            parent::tearDown();
        }
    }

    public function test_all_cron_commands_exit_zero_with_faked_http(): void
    {
        $this->fakeSequence = 0;

        // Semua respons HTTP di-fake deterministik; tidak ada jaringan nyata.
        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, 'sfl.biz.id')) {
                return Http::response(['status' => 'zz-unmapped'], 200);
            }

            if (str_contains($url, 'flazpay.id') || str_contains($url, '/qris/') || str_contains($url, 'gomut')) {
                return Http::response(['success' => false, 'message' => 'zz-fake-skip'], 200);
            }

            if (str_contains($url, 'api.cekmutasi.co.id')) {
                return Http::response([], 200);
            }

            $this->fakeSequence++;

            return Http::response([
                'order' => 'zz-ord-'.$this->fakeSequence,
                'cancel' => 'zz-can-'.$this->fakeSequence,
                'refill' => 'zz-ref-'.$this->fakeSequence,
                'status' => 'ZZ_UNMAPPED',
                'start_count' => 0,
                'remains' => 0,
            ], 200);
        });

        DB::beginTransaction();

        try {
            // Cegah CronSyncServices menonaktifkan layanan nyata yang
            // is_auto_update=1 (respons service generik tidak memuat daftar
            // layanan provider); perubahan di-rollback di finally.
            DB::table('service')->where('is_auto_update', 1)->update(['is_auto_update' => 0]);

            // Batasi kerja command statistik ke jendela kosong: cursor
            // backfill dipindah ke service terakhir dan last_run_at = now,
            // sehingga tidak ada service nyata yang direkalkulasi.
            DB::table('service_stats_meta')->updateOrInsert(
                ['meta_key' => 'backfill_last_service_id'],
                ['meta_value' => (string) ((int) DB::table('service')->max('id')), 'updated_at' => now()->toDateTimeString()]
            );
            DB::table('service_stats_meta')->updateOrInsert(
                ['meta_key' => 'last_run_at'],
                ['meta_value' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]
            );

            foreach (self::ALL_COMMANDS as $command) {
                $exitCode = Artisan::call($command);
                $output = Artisan::output();

                $this->assertSame(
                    0,
                    $exitCode,
                    "Command {$command} harus exit 0.\nOutput:\n{$output}"
                );
                $this->assertStringNotContainsString(
                    'dinonaktifkan',
                    $output,
                    "Command {$command} tidak boleh melaporkan gate dinonaktifkan."
                );
            }

            Http::assertSent(fn ($request) => str_contains((string) $request->url(), 'sfl.biz.id/dana_userinfo.php'));
            Http::assertSent(fn ($request) => str_contains((string) $request->url(), 'flazpay.id/qris/gomut'));
            Http::assertSent(fn ($request) => str_contains((string) $request->url(), 'api.cekmutasi.co.id/v1/bank/search'));
            Http::assertSent(fn ($request) => str_contains((string) $request->url(), '/api/v2'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_refund_orders_refunds_error_order_with_balance_log(): void
    {
        $this->skipWhenOtherRefundCandidatesExist();

        $order = $this->makeOrder([
            'status' => 'Error',
            'price' => 5000,
            'profit' => 500,
            'quantity' => 100,
        ]);

        $exitCode = Artisan::call('flaz:cron-refund-orders');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);

        $order->refresh();
        $this->assertSame(1, (int) $order->is_refund);
        $this->assertSame(0.0, (float) $order->price);
        $this->assertSame(0.0, (float) $order->profit);

        $this->testUser->refresh();
        $this->assertSame(6000.0, (float) $this->testUser->balance);

        $log = LogBalanceUsage::query()
            ->where('user_id', $this->testUser->id)
            ->where('category', 'refund order')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('plus', $log->type);
        $this->assertSame(5000.0, (float) $log->amount);
        $this->assertSame(1000.0, (float) $log->beginning_balance);
        $this->assertSame(6000.0, (float) $log->last_balance);
        $this->assertSame('Pengembalian dana pesanan #'.$order->id.'.', $log->description);

        // Idempoten: run kedua tidak mengkredit lagi.
        $this->assertSame(0, Artisan::call('flaz:cron-refund-orders'));
        $this->testUser->refresh();
        $this->assertSame(6000.0, (float) $this->testUser->balance);
        $this->assertSame(
            1,
            LogBalanceUsage::query()
                ->where('user_id', $this->testUser->id)
                ->where('category', 'refund order')
                ->count()
        );
    }

    public function test_refund_orders_partial_uses_proportional_price_and_profit(): void
    {
        $this->skipWhenOtherRefundCandidatesExist();

        $order = $this->makeOrder([
            'status' => 'Partial',
            'price' => 5000,
            'profit' => 500,
            'quantity' => 100,
            'remains' => 40,
        ]);

        $this->assertSame(0, Artisan::call('flaz:cron-refund-orders'));

        $order->refresh();
        $this->assertSame(1, (int) $order->is_refund);
        // Refund price = 40/100 * 5000 = 2000; profit = 40/100 * 500 = 200.
        $this->assertSame(3000.0, (float) $order->price);
        $this->assertSame(300.0, (float) $order->profit);

        $this->testUser->refresh();
        $this->assertSame(3000.0, (float) $this->testUser->balance);
    }

    public function test_refresh_stats_rebuilds_cache_for_disposable_service(): void
    {
        $serviceId = $this->makeStatsService();

        // Satu order Success berdurasi 10 menit + satu order Error.
        $this->makeOrder([
            'service_id' => $serviceId,
            'status' => 'Success',
            'quantity' => 50,
            'created_at' => now()->subMinutes(10)->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);

        $this->makeOrder([
            'service_id' => $serviceId,
            'status' => 'Error',
            'quantity' => 10,
            'created_at' => now()->subMinutes(3)->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);

        // Persempit jendela refresh: hanya order disposable ini yang
        // updated_at-nya masuk [last_run_at - overlap, now].
        $originalLastRun = DB::table('service_stats_meta')->where('meta_key', 'last_run_at')->first();
        DB::table('service_stats_meta')->updateOrInsert(
            ['meta_key' => 'last_run_at'],
            ['meta_value' => now()->subDay()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]
        );

        DB::beginTransaction();

        try {
            $exitCode = Artisan::call('flaz:cron-refresh-stats');
            $output = Artisan::output();
            $this->assertSame(0, $exitCode, $output);

            $cache = ServiceStatsCache::query()->where('service_id', $serviceId)->first();

            $this->assertNotNull($cache, 'Cache statistik service disposable harus dibuat.');
            $this->assertSame(2, (int) $cache->total_orders);
            $this->assertSame(1, (int) $cache->success_count);
            $this->assertSame(1, (int) $cache->error_count);
            $this->assertSame(0, (int) $cache->pending_count);
            $this->assertSame('10 menit', $cache->average_time_text);

            $recent = json_decode((string) $cache->recent_success_json, true);
            $this->assertIsArray($recent);
            $this->assertCount(1, $recent);
            $this->assertSame(50, (int) $recent[0]['quantity']);
        } finally {
            DB::rollBack();

            if ($originalLastRun) {
                DB::table('service_stats_meta')->where('meta_key', 'last_run_at')->update([
                    'meta_value' => $originalLastRun->meta_value,
                    'updated_at' => $originalLastRun->updated_at,
                ]);
            } else {
                DB::table('service_stats_meta')->where('meta_key', 'last_run_at')->delete();
            }
        }
    }

    public function test_sync_order_status_normalizes_empty_and_numeric_strings(): void
    {
        $this->makeStatusProviderFixture();

        $order = $this->makeOrder([
            'status' => 'Pending',
            'api_id' => self::STATUS_API_ID,
            'api_order_id' => 'zz-cron-status-'.Str::random(8),
            'start_count' => 5,
            'remains' => 5,
        ]);

        Http::fake([
            self::STATUS_ENDPOINT => Http::response([
                'status' => 'Completed',
                'start_count' => '',
                'remains' => '200',
            ], 200),
        ]);

        $command = $this->makeStatusCommand();
        $method = new \ReflectionMethod(CronSyncOrderStatusCommand::class, 'processOne');
        $method->setAccessible(true);

        $statusCache = [];
        $args = [
            $order,
            $this->app->make(OrderPlacementService::class),
            $this->app->make(ProviderParamBuilder::class),
            &$statusCache,
        ];

        DB::beginTransaction();

        try {
            $method->invokeArgs($command, $args);

            $order->refresh();

            $this->assertSame('Success', $order->status);
            $this->assertNull($order->start_count);
            $this->assertSame(200, (int) $order->remains);
        } finally {
            DB::rollBack();
        }
    }

    public function test_sync_order_status_updates_only_selected_local_order_when_api_order_id_duplicated(): void
    {
        $this->makeStatusProviderFixture(self::STATUS_DUP_API_ID, self::STATUS_DUP_ENDPOINT);

        $sharedApiOrderId = 'zz-cron-dup-'.Str::random(8);

        $orderA = $this->makeOrder([
            'status' => 'Pending',
            'api_id' => self::STATUS_DUP_API_ID,
            'api_order_id' => $sharedApiOrderId,
            'start_count' => 0,
            'remains' => 0,
        ]);

        $orderB = $this->makeOrder([
            'status' => 'Pending',
            'api_id' => self::STATUS_DUP_API_ID,
            'api_order_id' => $sharedApiOrderId,
            'start_count' => 0,
            'remains' => 0,
        ]);

        Http::fake([
            self::STATUS_DUP_ENDPOINT => Http::response([
                'status' => 'Completed',
                'start_count' => 1,
                'remains' => 0,
            ], 200),
        ]);

        $command = $this->makeStatusCommand();
        $method = new \ReflectionMethod(CronSyncOrderStatusCommand::class, 'processOne');
        $method->setAccessible(true);

        $statusCache = [];
        $args = [
            $orderA,
            $this->app->make(OrderPlacementService::class),
            $this->app->make(ProviderParamBuilder::class),
            &$statusCache,
        ];

        DB::beginTransaction();

        try {
            $method->invokeArgs($command, $args);

            $orderA->refresh();
            $orderB->refresh();

            $this->assertSame('Success', $orderA->status);
            $this->assertSame('Pending', $orderB->status, 'Order dengan api_order_id sama tidak boleh ikut tertimpa.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_sync_order_status_refunds_error_order_once(): void
    {
        $this->makeStatusProviderFixture();

        $order = $this->makeOrder([
            'status' => 'Pending',
            'api_id' => self::STATUS_API_ID,
            'api_order_id' => 'zz-cron-status-'.Str::random(8),
            'price' => 5000,
            'profit' => 500,
            'quantity' => 100,
            'is_refund' => 0,
            'remains' => 0,
        ]);

        Http::fake([
            self::STATUS_ENDPOINT => Http::response([
                'status' => 'Error',
                'start_count' => 0,
                'remains' => 0,
            ], 200),
        ]);

        $command = $this->makeStatusCommand();
        $method = new \ReflectionMethod(CronSyncOrderStatusCommand::class, 'processOne');
        $method->setAccessible(true);

        $statusCache = [];
        $args = [
            $order,
            $this->app->make(OrderPlacementService::class),
            $this->app->make(ProviderParamBuilder::class),
            &$statusCache,
        ];

        DB::beginTransaction();

        try {
            $method->invokeArgs($command, $args);
            $method->invokeArgs($command, $args);

            $order->refresh();

            $this->assertSame('Error', $order->status);
            $this->assertSame(1, (int) $order->is_refund);
            $this->assertSame(0.0, (float) $order->price);
            $this->assertSame(0.0, (float) $order->profit);

            $this->testUser->refresh();
            $this->assertSame(6000.0, (float) $this->testUser->balance);

            $logs = LogBalanceUsage::query()
                ->where('user_id', $this->testUser->id)
                ->where('category', 'refund order')
                ->get();

            $this->assertCount(1, $logs, 'Refund tidak boleh dobel saat processOne dipanggil dua kali.');
            $this->assertSame(5000.0, (float) $logs->first()->amount);
        } finally {
            DB::rollBack();
        }
    }

    public function test_sync_order_status_refunds_partial_order_proportionally(): void
    {
        $this->makeStatusProviderFixture();

        $order = $this->makeOrder([
            'status' => 'Pending',
            'api_id' => self::STATUS_API_ID,
            'api_order_id' => 'zz-cron-status-'.Str::random(8),
            'price' => 5000,
            'profit' => 500,
            'quantity' => 100,
            'is_refund' => 0,
        ]);

        Http::fake([
            self::STATUS_ENDPOINT => Http::response([
                'status' => 'Partial',
                'start_count' => 60,
                'remains' => 40,
            ], 200),
        ]);

        $command = $this->makeStatusCommand();
        $method = new \ReflectionMethod(CronSyncOrderStatusCommand::class, 'processOne');
        $method->setAccessible(true);

        $statusCache = [];
        $args = [
            $order,
            $this->app->make(OrderPlacementService::class),
            $this->app->make(ProviderParamBuilder::class),
            &$statusCache,
        ];

        DB::beginTransaction();

        try {
            $method->invokeArgs($command, $args);

            $order->refresh();

            $this->assertSame('Partial', $order->status);
            $this->assertSame(1, (int) $order->is_refund);
            // Refund price = 40/100 * 5000 = 2000; profit = 40/100 * 500 = 200.
            $this->assertSame(3000.0, (float) $order->price);
            $this->assertSame(300.0, (float) $order->profit);

            $this->testUser->refresh();
            $this->assertSame(3000.0, (float) $this->testUser->balance);

            $logs = LogBalanceUsage::query()
                ->where('user_id', $this->testUser->id)
                ->where('category', 'refund order')
                ->get();

            $this->assertCount(1, $logs);
            $this->assertSame(2000.0, (float) $logs->first()->amount);
        } finally {
            DB::rollBack();
        }
    }

    public function test_nullable_int_normalizes_provider_values(): void
    {
        $command = $this->makeStatusCommand();
        $method = new \ReflectionMethod(CronSyncOrderStatusCommand::class, 'nullableInt');
        $method->setAccessible(true);

        $cases = [
            'empty string' => ['', null],
            'whitespace string' => ['   ', null],
            'numeric string' => ['150', 150],
            'padded numeric string' => [' 200 ', 200],
            'negative numeric string' => ['-5', null],
            'negative integer' => [-7, null],
            'negative float' => [-1.5, null],
            'negative thousands separator' => ['-12,345.67', null],
            'zero string' => ['0', 0],
            'thousands separator' => ['1,234', 1234],
            'multi thousands separator' => ['1,234,567', 1234567],
            'decimal string' => ['12.9', 12],
            'integer' => [42, 42],
            'float' => [10.9, 10],
            'true' => [true, null],
            'false' => [false, null],
            'null' => [null, null],
            'array' => [['1'], null],
            'object' => [(object) ['value' => 1], null],
            'non numeric string' => ['abc', null],
            'na string' => ['N/A', null],
            'nan float' => [NAN, null],
            'inf float' => [INF, null],
        ];

        foreach ($cases as $label => [$input, $expected]) {
            $this->assertSame(
                $expected,
                $method->invoke($command, $input),
                'Kasus '.$label.' tidak sesuai.'
            );
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function makeStatusCommand(): CronSyncOrderStatusCommand
    {
        $command = $this->app->make(CronSyncOrderStatusCommand::class);
        $command->setOutput(new OutputStyle(
            new ArrayInput([]),
            new BufferedOutput
        ));

        return $command;
    }

    private function makeStatusProviderFixture(
        int $apiId = self::STATUS_API_ID,
        string $endPoint = self::STATUS_ENDPOINT,
    ): void {
        DB::table('api_status')->insert([
            'api_id' => $apiId,
            'end_point' => $endPoint,
            'success_response' => 'Completed',
            'method' => 'POST',
            'status_key' => 'status',
            'start_count_key' => 'start_count',
            'remains_key' => 'remains',
        ]);

        DB::table('api_request_param')->insert([
            'param_key' => 'api',
            'param_value' => 'zz-key',
            'param_type' => 'custom',
            'api_type' => 'status',
            'api_id' => $apiId,
        ]);
    }

    private function skipWhenOtherRefundCandidatesExist(): void
    {
        $others = OrderList::query()
            ->where('is_refund', 0)
            ->whereIn('status', ['Error', 'Partial'])
            ->count();

        if ($others > 0) {
            $this->markTestSkipped('fp_test_dev berisi order Error/Partial lain; e2e refund tidak dijalankan agar tidak menyentuh data non-disposable.');
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(array $overrides = []): OrderList
    {
        $now = now()->toDateTimeString();

        $order = new OrderList;
        $order->forceFill(array_merge([
            'user_id' => $this->testUser->id,
            'service_id' => null,
            'service' => 'zz cron disposable',
            'target' => 'zz_cron_target',
            'quantity' => 100,
            'price' => 0,
            'profit' => 0,
            'status' => 'Error',
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'total_refund' => 0,
            'api_id' => 0,
            'api_order_id' => 'zz-local-'.Str::random(6),
            'ip_address' => '127.0.0.1',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
        $order->save();

        return $order;
    }

    private function makeStatsService(): int
    {
        $service = new Service;
        $service->forceFill([
            'service_category_id' => 0,
            'api_id' => 0,
            'api_service_id' => 0,
            'name' => self::STATS_SERVICE_PREFIX.Str::random(8),
            'description' => 'Service disposable untuk uji cron stats.',
            'price' => 1000,
            'profit' => 100,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 1000,
            'status' => 1,
            'api' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 0,
            'type' => 'Default',
            'time' => 'Test Service',
            'updated_at' => now()->toDateTimeString(),
        ]);
        $service->save();

        return (int) $service->id;
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();

        $user = new User;
        $user->forceFill([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make('cron-test-password'),
            'full_name' => 'Cron Test',
            'email' => self::TEST_USERNAME.'@example.test',
            'balance' => 1000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000001',
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);
        $user->save();

        return $user;
    }

    private function cleanupTestData(): void
    {
        $userIds = DB::table('user')->where('username', self::TEST_USERNAME)->pluck('id');

        if ($userIds->isNotEmpty()) {
            $orderIds = DB::table('order_list')->whereIn('user_id', $userIds)->pluck('id');

            if ($orderIds->isNotEmpty()) {
                DB::table('refill_list')->whereIn('order_id', $orderIds)->delete();
            }

            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        $serviceIds = DB::table('service')
            ->where('name', 'like', self::STATS_SERVICE_PREFIX.'%')
            ->pluck('id');

        if ($serviceIds->isNotEmpty()) {
            DB::table('service_stats_cache')->whereIn('service_id', $serviceIds)->delete();
            DB::table('order_list')->whereIn('service_id', $serviceIds)->delete();
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }

        DB::table('api_request_param')
            ->whereIn('api_id', [self::STATUS_API_ID, self::STATUS_DUP_API_ID])
            ->delete();
        DB::table('api_status')
            ->whereIn('api_id', [self::STATUS_API_ID, self::STATUS_DUP_API_ID])
            ->delete();
    }
}
