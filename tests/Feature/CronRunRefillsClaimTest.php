<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * Uji K-01: CronRunRefillsCommand tidak mengirim ulang baris Pending yang
 * sudah diproses, tidak me-reset api_refill_id/created_at, dan memakai
 * klaim atomik Pending -> Processing sebelum HTTP.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — setUp menolak jalan
 * di database lain. Data disposable berprefix `ZZ K01 refill ...` (user,
 * api + api_refill/api_request_param, order_list, refill_list) dibuat di
 * setUp dan dibersihkan total di tearDown, termasuk saat test gagal.
 * Seluruh panggilan HTTP di-fake deterministik (tidak ada jaringan nyata).
 */
class CronRunRefillsClaimTest extends TestCase
{
    private const USERNAME_PREFIX = 'ZZ K01 refill user ';

    private const API_NAME_PREFIX = 'ZZ K01 refill api ';

    private const SERVICE_NAME = 'ZZ K01 refill service';

    private const END_POINT = 'https://zz-k01-refill.test/api/refill';

    private const OLD_CREATED_AT = '2024-01-02 03:04:05';

    private ?User $testUser = null;

    private int $apiId = 0;

    private int $orderId = 0;

    private int $refillId = 0;

    private string $target = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('CronRunRefills claim tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'order_list', 'refill_list', 'api', 'api_refill', 'api_request_param'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('CronRunRefills claim tests require fp_test_dev table '.$table.'.');
            }
        }

        $this->cleanupDisposableData();

        $this->testUser = $this->makeTestUser();
        $this->apiId = $this->makeProvider();
        $this->makeProviderConfig($this->apiId);
        $this->orderId = $this->makeOrder();
        $this->refillId = $this->makeRefillRow();
    }

    protected function tearDown(): void
    {
        $remaining = null;

        try {
            if (env('DB_DATABASE') === 'fp_test_dev') {
                $this->cleanupDisposableData();

                try {
                    $remaining = [
                        'user' => DB::table('user')->where('username', 'like', self::USERNAME_PREFIX.'%')->count(),
                        'api' => DB::table('api')->where('name', 'like', self::API_NAME_PREFIX.'%')->count(),
                        'refill_list' => DB::table('refill_list')->where('service', self::SERVICE_NAME)->count(),
                        'order_list' => DB::table('order_list')->where('service', self::SERVICE_NAME)->count(),
                    ];
                } catch (Throwable) {
                    $remaining = null;
                }
            }
        } finally {
            $this->testUser = null;
            $this->apiId = 0;
            $this->orderId = 0;
            $this->refillId = 0;
            $this->target = '';

            try {
                if ($remaining !== null) {
                    foreach ($remaining as $table => $count) {
                        $this->assertSame(0, $count, 'Cleanup must leave zero ZZ K01 '.$table.' rows.');
                    }
                }
            } finally {
                parent::tearDown();
            }
        }
    }

    public function test_command_sends_once_and_does_not_reset_created_at_or_resend(): void
    {
        $httpCount = 0;

        Http::fake(function ($request) use (&$httpCount) {
            if ((string) $request->url() === self::END_POINT) {
                $httpCount++;

                return Http::response(['refill' => 'zz-k01-provider-1', 'status' => 'OK'], 200);
            }

            return Http::response(['error' => 'unexpected url in test'], 500);
        });

        $this->withinRollback(function () use (&$httpCount): void {
            $before = $this->refillRow();

            $exitCode = Artisan::call('flaz:cron-run-refills');
            $output = Artisan::output();

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame(1, $httpCount, 'Command harus mengirim tepat satu HTTP untuk baris disposable.');

            $row = $this->refillRow();

            $this->assertSame('Pending', (string) $row->status);
            $this->assertSame('zz-k01-provider-1', (string) $row->api_refill_id);
            $this->assertNotSame('0', (string) $row->api_refill_id);
            $this->assertStringContainsString('zz-k01-provider-1', (string) $row->api_log_refill);
            $this->assertNotSame('0', (string) $row->api_log_refill);
            $this->assertSame(self::OLD_CREATED_AT, (string) $row->created_at);
            $this->assertSame((string) $before->created_at, (string) $row->created_at);
            $this->assertSame((int) $before->user_id, (int) $row->user_id);
            $this->assertSame((int) $before->order_id, (int) $row->order_id);
            $this->assertSame((int) $before->api_id, (int) $row->api_id);
            $this->assertSame((string) $before->service, (string) $row->service);
            $this->assertSame((string) $before->target, (string) $row->target);

            $afterFirst = $row;

            $secondExitCode = Artisan::call('flaz:cron-run-refills');
            $secondOutput = Artisan::output();

            $this->assertSame(0, $secondExitCode, $secondOutput);
            $this->assertSame(1, $httpCount, 'Command kedua tidak boleh mengirim ulang baris yang sudah punya api_refill_id.');

            $afterSecond = $this->refillRow();

            $this->assertSame('Pending', (string) $afterSecond->status);
            $this->assertSame((string) $afterFirst->api_refill_id, (string) $afterSecond->api_refill_id);
            $this->assertSame((string) $afterFirst->api_log_refill, (string) $afterSecond->api_log_refill);
            $this->assertSame((string) $afterFirst->created_at, (string) $afterSecond->created_at);
            $this->assertSame((string) $afterFirst->updated_at, (string) $afterSecond->updated_at);
            $this->assertSame(self::OLD_CREATED_AT, (string) $afterSecond->created_at);
        });
    }

    public function test_pending_row_with_existing_provider_refill_id_is_not_selected_or_changed(): void
    {
        $httpCount = 0;

        Http::fake(function ($request) use (&$httpCount) {
            if ((string) $request->url() === self::END_POINT) {
                $httpCount++;

                return Http::response(['refill' => 'zz-k01-provider-unexpected'], 200);
            }

            return Http::response(['error' => 'unexpected url in test'], 500);
        });

        $this->withinRollback(function () use (&$httpCount): void {
            DB::table('refill_list')->where('id', $this->refillId)->update([
                'api_refill_id' => 'zz-existing',
                'api_log_refill' => 'zz-k01-existing-log',
            ]);

            $before = $this->refillRow();

            $exitCode = Artisan::call('flaz:cron-run-refills');
            $output = Artisan::output();

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame(0, $httpCount, 'Baris Pending yang sudah punya api_refill_id tidak boleh dikirim.');

            $after = $this->refillRow();

            $this->assertSame('Pending', (string) $after->status);
            $this->assertSame('zz-existing', (string) $after->api_refill_id);
            $this->assertSame('zz-k01-existing-log', (string) $after->api_log_refill);
            $this->assertSame(self::OLD_CREATED_AT, (string) $after->created_at);
            $this->assertSame((string) $before->created_at, (string) $after->created_at);
            $this->assertSame((string) $before->updated_at, (string) $after->updated_at);
        });
    }

    public function test_second_command_overlapping_during_http_does_not_resend_claimed_row(): void
    {
        $httpCount = 0;
        $nestedCalled = false;
        $nestedExit = null;
        $nestedOutput = '';

        Http::fake(function ($request) use (&$httpCount, &$nestedCalled, &$nestedExit, &$nestedOutput) {
            if ((string) $request->url() === self::END_POINT) {
                $httpCount++;

                if (! $nestedCalled) {
                    $nestedCalled = true;

                    // Simulasi proses/scheduler kedua berjalan saat proses
                    // pertama sedang menunggu respons HTTP provider.
                    $nestedExit = Artisan::call('flaz:cron-run-refills');
                    $nestedOutput = Artisan::output();
                }

                return Http::response(['refill' => 'zz-k01-provider-overlap'], 200);
            }

            return Http::response(['error' => 'unexpected url in test'], 500);
        });

        $this->withinRollback(function () use (&$httpCount, &$nestedCalled, &$nestedExit, &$nestedOutput): void {
            $exitCode = Artisan::call('flaz:cron-run-refills');
            $output = Artisan::output();

            $this->assertSame(0, $exitCode, $output);
            $this->assertTrue($nestedCalled, 'Command kedua harus dipanggil di dalam handler HTTP.');
            $this->assertSame(0, $nestedExit, (string) $nestedOutput);
            $this->assertSame(1, $httpCount, 'Proses kedua tidak boleh mengirim ulang baris yang sudah diklaim Processing.');

            $row = $this->refillRow();

            $this->assertSame('Pending', (string) $row->status);
            $this->assertSame('zz-k01-provider-overlap', (string) $row->api_refill_id);
            $this->assertSame(self::OLD_CREATED_AT, (string) $row->created_at);
        });
    }

    public function test_http_failure_marks_row_error_and_never_resends(): void
    {
        $httpCount = 0;

        Http::fake(function ($request) use (&$httpCount) {
            if ((string) $request->url() === self::END_POINT) {
                $httpCount++;

                return Http::response(['error' => 'provider down'], 500);
            }

            return Http::response(['error' => 'unexpected url in test'], 500);
        });

        $this->withinRollback(function () use (&$httpCount): void {
            $exitCode = Artisan::call('flaz:cron-run-refills');
            $output = Artisan::output();

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame(1, $httpCount);

            $row = $this->refillRow();

            $this->assertSame('Error', (string) $row->status);
            $this->assertSame('0', (string) $row->api_refill_id);
            $this->assertSame('0', (string) $row->api_log_refill);
            $this->assertSame(self::OLD_CREATED_AT, (string) $row->created_at);

            $secondExitCode = Artisan::call('flaz:cron-run-refills');
            $secondOutput = Artisan::output();

            $this->assertSame(0, $secondExitCode, $secondOutput);
            $this->assertSame(1, $httpCount, 'Baris Error tidak boleh dikirim ulang otomatis.');

            $after = $this->refillRow();

            $this->assertSame('Error', (string) $after->status);
            $this->assertSame((string) $row->api_refill_id, (string) $after->api_refill_id);
            $this->assertSame((string) $row->api_log_refill, (string) $after->api_log_refill);
            $this->assertSame((string) $row->created_at, (string) $after->created_at);
        });
    }

    public function test_preflight_endpoint_rejection_releases_claim_without_http(): void
    {
        $httpCount = 0;

        Http::fake(function ($request) use (&$httpCount) {
            if ((string) $request->url() === self::END_POINT) {
                $httpCount++;
            }

            return Http::response(['refill' => 'zz-k01-provider-unexpected'], 200);
        });

        $this->withinRollback(function () use (&$httpCount): void {
            DB::table('api_refill')->where('api_id', $this->apiId)->update([
                'end_point' => 'http://127.0.0.1/refill',
            ]);

            $exitCode = Artisan::call('flaz:cron-run-refills');
            $output = Artisan::output();

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame(0, $httpCount, 'Endpoint yang ditolak preflight tidak boleh menghasilkan HTTP.');

            $row = $this->refillRow();

            $this->assertSame('Pending', (string) $row->status);
            $this->assertSame('0', (string) $row->api_refill_id);
            $this->assertSame('0', (string) $row->api_log_refill);
            $this->assertSame(self::OLD_CREATED_AT, (string) $row->created_at);
        });
    }

    public function test_manual_provider_marks_success_without_http_and_keeps_created_at(): void
    {
        $httpCount = 0;

        Http::fake(function ($request) use (&$httpCount) {
            if ((string) $request->url() === self::END_POINT) {
                $httpCount++;
            }

            return Http::response(['error' => 'unexpected url in test'], 500);
        });

        $this->withinRollback(function () use (&$httpCount): void {
            DB::table('api')->where('id', $this->apiId)->update(['is_manual' => 1]);

            $exitCode = Artisan::call('flaz:cron-run-refills');
            $output = Artisan::output();

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame(0, $httpCount, 'Provider manual tidak boleh memanggil HTTP.');

            $row = $this->refillRow();

            $this->assertSame('Pending', (string) $row->status);
            $this->assertSame('1', (string) $row->api_refill_id);
            $this->assertSame('0', (string) $row->api_log_refill);
            $this->assertSame(self::OLD_CREATED_AT, (string) $row->created_at);

            $secondExitCode = Artisan::call('flaz:cron-run-refills');
            $secondOutput = Artisan::output();

            $this->assertSame(0, $secondExitCode, $secondOutput);
            $this->assertSame(0, $httpCount);

            $after = $this->refillRow();

            $this->assertSame('1', (string) $after->api_refill_id);
            $this->assertSame((string) $row->created_at, (string) $after->created_at);
        });
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function withinRollback(callable $callback): void
    {
        DB::beginTransaction();

        try {
            $callback();
        } finally {
            DB::rollBack();
        }
    }

    private function refillRow(): object
    {
        $row = DB::table('refill_list')->where('id', $this->refillId)->first();
        $this->assertNotNull($row, 'Baris refill disposable harus tetap ada.');

        return $row;
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();
        $suffix = Str::lower(Str::random(8));
        $username = self::USERNAME_PREFIX.$suffix;

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('k01-refill-claim-test-password'),
            'full_name' => 'ZZ K01 Refill Claim Test',
            'email' => 'zz-k01-'.$suffix.'@example.test',
            'balance' => 1000000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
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

    private function makeProvider(): int
    {
        return (int) DB::table('api')->insertGetId([
            'name' => self::API_NAME_PREFIX.Str::lower(Str::random(8)),
            'api_id' => 'zz-k01-'.Str::lower(Str::random(8)),
            'api_key' => 'zz-k01-key-'.Str::lower(Str::random(8)),
            'secret_key' => Str::random(16),
            'is_manual' => 0,
            'status' => 1,
        ]);
    }

    private function makeProviderConfig(int $apiId): void
    {
        DB::table('api_refill')->insert([
            'api_id' => $apiId,
            'end_point' => self::END_POINT,
            'success_response' => '{}',
            'method' => 'POST',
            'refill_id_key' => 'refill',
        ]);

        DB::table('api_request_param')->insert([
            'param_key' => 'order_id',
            'param_value' => 'order_id',
            'param_type' => 'table_column',
            'api_type' => 'refill',
            'api_id' => $apiId,
        ]);

        DB::table('api_request_param')->insert([
            'param_key' => 'api_key',
            'param_value' => '@@provider_default:api_key@@',
            'param_type' => 'custom',
            'api_type' => 'refill',
            'api_id' => $apiId,
        ]);
    }

    private function makeOrder(): int
    {
        $now = now()->toDateTimeString();
        $suffix = Str::lower(Str::random(8));
        $this->target = 'ZZ K01 target '.$suffix;

        return (int) DB::table('order_list')->insertGetId([
            'user_id' => $this->testUser->id,
            'service_id' => null,
            'service' => self::SERVICE_NAME,
            'target' => $this->target,
            'quantity' => 100,
            'price' => 0,
            'profit' => 0,
            'status' => 'Success',
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 0,
            'total_refund' => 0,
            'api_id' => $this->apiId,
            'api_order_id' => 'ZZ K01 order '.$suffix,
            'ip_address' => '127.0.0.1',
            'next_refill' => now()->addDay()->toDateTimeString(),
            'next_cancel' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function makeRefillRow(): int
    {
        return (int) DB::table('refill_list')->insertGetId([
            'api_id' => $this->apiId,
            'user_id' => $this->testUser->id,
            'order_id' => $this->orderId,
            'service' => self::SERVICE_NAME,
            'target' => $this->target,
            'status' => 'Pending',
            'api_refill_id' => '0',
            'api_log_refill' => '0',
            'created_at' => self::OLD_CREATED_AT,
            'updated_at' => self::OLD_CREATED_AT,
        ]);
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')->where('username', 'like', self::USERNAME_PREFIX.'%')->pluck('id');

        if ($userIds->isNotEmpty()) {
            DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        $apiIds = DB::table('api')->where('name', 'like', self::API_NAME_PREFIX.'%')->pluck('id');

        if ($apiIds->isNotEmpty()) {
            DB::table('api_request_param')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_refill')->whereIn('api_id', $apiIds)->delete();
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }

        // Jaring pengaman tambahan untuk baris disposable yang yatim.
        $orderIds = DB::table('order_list')->where('service', self::SERVICE_NAME)->pluck('id');

        if ($orderIds->isNotEmpty()) {
            DB::table('refill_list')->whereIn('order_id', $orderIds)->delete();
            DB::table('order_list')->whereIn('id', $orderIds)->delete();
        }

        DB::table('refill_list')->where('service', self::SERVICE_NAME)->delete();
    }
}
