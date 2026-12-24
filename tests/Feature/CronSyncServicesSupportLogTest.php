<?php

namespace Tests\Feature;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji service_log dukungan refill/cancel dari flaz:cron-sync-services
 * (paritas wuzzuser) beserta idempotensinya.
 *
 * WAJIB DB_DATABASE=fp_test_dev — setUp menolak jalan di database lain.
 * Data disposable: provider 'ZZ Sync Support Provider *' + api_service +
 * api_request_param + service 'ZZ Sync Support Service *' + service_log.
 * Semua dibersihkan di setUp + tearDown, termasuk bila test gagal.
 * HTTP provider di-fake ke endpoint .test (tidak ada jaringan nyata).
 * Selama command dijalankan, provider aktif lain dinonaktifkan sementara
 * di dalam transaksi yang selalu di-rollback.
 */
class CronSyncServicesSupportLogTest extends TestCase
{
    private const PROVIDER_PREFIX = 'ZZ Sync Support Provider';

    private const SERVICE_PREFIX = 'ZZ Sync Support Service';

    private const ENDPOINT = 'https://zz-sync-support.test/services';

    private const PROVIDER_SERVICE_KEY = '990777';

    /** @var list<string> */
    private const SUPPORT_UPDATE_TYPES = [
        'REFILL ENABLED',
        'REFILL DISABLED',
        'CANCEL ENABLED',
        'CANCEL DISABLED',
    ];

    private ?int $apiId = null;

    private ?int $serviceId = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Cron sync services support log tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();
        $this->makeFixture();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; hasil test tetap dilaporkan apa adanya.
        } finally {
            $this->apiId = null;
            $this->serviceId = null;
            parent::tearDown();
        }
    }

    public function test_refill_and_cancel_enabled_write_support_logs_and_are_idempotent(): void
    {
        $this->runSyncIsolated(function (): void {
            $this->fakeProvider(1, 1);

            $exitCode = Artisan::call('flaz:cron-sync-services');
            $output = Artisan::output();
            $this->assertSame(0, $exitCode, $output);

            $service = DB::table('service')->where('id', $this->serviceId)->first();
            $this->assertNotNull($service);
            $this->assertSame(1, (int) $service->is_refill);
            $this->assertSame(1, (int) $service->is_cancel);

            $logs = $this->supportLogs();
            $this->assertCount(2, $logs);
            $this->assertSame(2, $this->allLogsForService()->count());

            $refillLog = $logs->firstWhere('update_type', 'REFILL ENABLED');
            $this->assertNotNull($refillLog, 'Log REFILL ENABLED harus dibuat.');
            $this->assertSame((string) $this->serviceId, (string) $refillLog->service_id);
            $this->assertSame(self::SERVICE_PREFIX, $refillLog->name);
            $this->assertSame('REFILL AKTIF', $refillLog->type);
            $this->assertSame('Dari Tidak support Refill menjadi support Refill', $refillLog->note);
            $this->assertNotEmpty($refillLog->updated_at);

            $cancelLog = $logs->firstWhere('update_type', 'CANCEL ENABLED');
            $this->assertNotNull($cancelLog, 'Log CANCEL ENABLED harus dibuat.');
            $this->assertSame((string) $this->serviceId, (string) $cancelLog->service_id);
            $this->assertSame(self::SERVICE_PREFIX, $cancelLog->name);
            $this->assertSame('CANCEL AKTIF', $cancelLog->type);
            $this->assertSame('Dari Tidak support Cancel menjadi support Cancel', $cancelLog->note);
            $this->assertNotEmpty($cancelLog->updated_at);

            // Run kedua dengan respons provider sama: tidak ada log tambahan.
            $secondExit = Artisan::call('flaz:cron-sync-services');
            $secondOutput = Artisan::output();
            $this->assertSame(0, $secondExit, $secondOutput);
            $this->assertCount(2, $this->supportLogs());
            $this->assertSame(2, $this->allLogsForService()->count());
        });
    }

    public function test_refill_and_cancel_disabled_write_nonaktif_logs(): void
    {
        DB::table('service')->where('id', $this->serviceId)->update([
            'is_refill' => 1,
            'is_cancel' => 1,
        ]);

        $this->runSyncIsolated(function (): void {
            $this->fakeProvider(0, 0);

            $exitCode = Artisan::call('flaz:cron-sync-services');
            $output = Artisan::output();
            $this->assertSame(0, $exitCode, $output);

            $service = DB::table('service')->where('id', $this->serviceId)->first();
            $this->assertNotNull($service);
            $this->assertSame(0, (int) $service->is_refill);
            $this->assertSame(0, (int) $service->is_cancel);

            $logs = $this->supportLogs();
            $this->assertCount(2, $logs);
            $this->assertSame(2, $this->allLogsForService()->count());

            $refillLog = $logs->firstWhere('update_type', 'REFILL DISABLED');
            $this->assertNotNull($refillLog, 'Log REFILL DISABLED harus dibuat.');
            $this->assertSame('REFILL NONAKTIF', $refillLog->type);
            $this->assertSame('Dari support Refill menjadi Tidak support Refill', $refillLog->note);

            $cancelLog = $logs->firstWhere('update_type', 'CANCEL DISABLED');
            $this->assertNotNull($cancelLog, 'Log CANCEL DISABLED harus dibuat.');
            $this->assertSame('CANCEL NONAKTIF', $cancelLog->type);
            $this->assertSame('Dari support Cancel menjadi Tidak support Cancel', $cancelLog->note);
        });
    }

    /**
     * Jalankan callback di dalam transaksi yang selalu di-rollback, sambil
     * menonaktifkan provider auto-update lain agar command hanya menyentuh
     * fixture disposable.
     */
    private function runSyncIsolated(callable $callback): void
    {
        DB::beginTransaction();

        try {
            DB::table('api')
                ->where('id', '!=', $this->apiId)
                ->where('is_auto_update', 1)
                ->update(['is_auto_update' => 0]);

            $callback();
        } finally {
            DB::rollBack();
        }
    }

    private function makeFixture(): void
    {
        $now = now()->toDateTimeString();

        $this->apiId = (int) DB::table('api')->insertGetId([
            'name' => self::PROVIDER_PREFIX.' '.Str::random(6),
            'api_id' => 'zz-sync-support-api-id',
            'api_key' => 'zz-sync-support-api-key',
            'secret_key' => 'zz-sync-support-secret-key',
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_auto_update' => 1,
            'status' => 1,
        ]);

        DB::table('api_service')->insert([
            'api_id' => $this->apiId,
            'end_point' => self::ENDPOINT,
            'success_response' => '',
            'method' => 'POST',
            'data_service_key' => 'data',
            'service_id_key' => 'id',
            'service_type_key' => 'type',
            'category_key' => 'category',
            'service_name_key' => 'name',
            'description_key' => 'description',
            'min_key' => 'min',
            'max_key' => 'max',
            'price_key' => 'price',
            'refill_key' => 'refill',
            'cancel_key' => 'cancel',
        ]);

        DB::table('api_request_param')->insert([
            'api_id' => $this->apiId,
            'api_type' => 'service',
            'param_type' => 'custom',
            'param_key' => 'zz_sync_support_token',
            'param_value' => 'zz-sync-support-token',
        ]);

        $this->serviceId = (int) DB::table('service')->insertGetId([
            'service_category_id' => 0,
            'api_id' => $this->apiId,
            'api_service_id' => self::PROVIDER_SERVICE_KEY,
            'name' => self::SERVICE_PREFIX,
            'description' => 'ZZ Sync Support Desc',
            'price' => 10000,
            'profit' => 0,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 100,
            'status' => 1,
            'api' => 1,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 1,
            'type' => 'Default',
            'time' => 'Test Service',
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function providerItem(int $refill, int $cancel): array
    {
        return [
            'id' => self::PROVIDER_SERVICE_KEY,
            'name' => self::SERVICE_PREFIX,
            'category' => 'ZZ Sync Support Category',
            'description' => 'ZZ Sync Support Desc',
            'min' => 1,
            'max' => 100,
            'price' => 10000,
            'refill' => $refill,
            'cancel' => $cancel,
            'type' => 'Default',
        ];
    }

    private function fakeProvider(int $refill, int $cancel): void
    {
        Http::fake([
            self::ENDPOINT => Http::response(['data' => [$this->providerItem($refill, $cancel)]], 200),
        ]);
    }

    /**
     * @return Collection<int, object>
     */
    private function supportLogs(): Collection
    {
        return DB::table('service_log')
            ->where('service_id', (string) $this->serviceId)
            ->whereIn('update_type', self::SUPPORT_UPDATE_TYPES)
            ->orderBy('id')
            ->get();
    }

    private function allLogsForService(): Builder
    {
        return DB::table('service_log')->where('service_id', (string) $this->serviceId);
    }

    private function cleanupDisposableData(): void
    {
        $apiIds = DB::table('api')
            ->where('name', 'like', self::PROVIDER_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($this->apiId !== null && ! in_array($this->apiId, $apiIds, true)) {
            $apiIds[] = $this->apiId;
        }

        $serviceIds = DB::table('service')
            ->where('name', 'like', self::SERVICE_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($this->serviceId !== null && ! in_array($this->serviceId, $serviceIds, true)) {
            $serviceIds[] = $this->serviceId;
        }

        if ($apiIds !== []) {
            $byApi = DB::table('service')
                ->whereIn('api_id', $apiIds)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $serviceIds = array_values(array_unique(array_merge($serviceIds, $byApi)));
        }

        if ($serviceIds !== []) {
            DB::table('service_log')
                ->whereIn('service_id', array_map('strval', $serviceIds))
                ->delete();
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }

        if ($apiIds !== []) {
            DB::table('api_service')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_request_param')->whereIn('api_id', $apiIds)->delete();
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }
    }
}
