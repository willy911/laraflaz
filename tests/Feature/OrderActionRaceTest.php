<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Legacy\LegacyOrderActionException;
use App\Services\Legacy\OrderActionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * Uji atomisitas gerbang cancel/refill + klaim next_cancel/next_refill
 * (remediasi T9): lookup order, evaluasi kelayakan/waktu, klaim next_*,
 * panggilan provider, dan insert cancel_list/refill_list berada dalam satu
 * DB::transaction dengan baris order dikunci (lockForUpdate).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — data disposable
 * berprefix `zz_oarace_test` (user, api + api_cancel/api_refill/
 * api_request_param, order_list, cancel_list, refill_list) dibuat di setUp
 * dan dibersihkan total di tearDown (terverifikasi 0 sisa). Provider
 * dipanggil lewat Http::fake deterministik.
 */
class OrderActionRaceTest extends TestCase
{
    private const PREFIX = 'zz_oarace_test';

    private const CANCEL_END_POINT = 'https://zz-oarace.test/api/cancel';

    private const REFILL_END_POINT = 'https://zz-oarace.test/api/refill';

    private const CANCEL_FAILED = 'Gagal Melakukan Permintaan cancel (Waktu cancel Sebelumnya Belum Selesai)';

    private const REFILL_FAILED = 'Gagal Melakukan Permintaan Refill (Waktu Refill Sebelumnya Belum Selesai)';

    private const CANCEL_UNAVAILABLE = 'Pesanan tidak dapat dibatalkan.';

    private const REFILL_UNAVAILABLE = 'Refill belum bisa digunakan.';

    private ?User $testUser = null;

    private ?User $otherUser = null;

    private int $apiId = 0;

    private int $manualApiId = 0;

    private Carbon $frozenNow;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Order action race tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach ([
            'user',
            'order_list',
            'cancel_list',
            'refill_list',
            'api',
            'api_cancel',
            'api_refill',
            'api_request_param',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Order action race tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        $this->frozenNow = Carbon::now();
        Carbon::setTestNow($this->frozenNow);

        $this->cleanupTestData();
        $this->testUser = $this->makeTestUser('main');
        $this->otherUser = $this->makeTestUser('other');
        $this->apiId = $this->createApiFixture(manual: false);
        $this->manualApiId = $this->createApiFixture(manual: true);
    }

    protected function tearDown(): void
    {
        $remainingUsers = null;
        $remainingApis = null;

        try {
            $this->cleanupTestData();

            if (env('DB_DATABASE') === 'fp_test_dev') {
                try {
                    $remainingUsers = DB::table('user')
                        ->where('username', 'like', self::PREFIX . '%')
                        ->count();
                    $remainingApis = DB::table('api')
                        ->where('name', 'like', self::PREFIX . '%')
                        ->count();
                } catch (Throwable) {
                    $remainingUsers = null;
                    $remainingApis = null;
                }
            }
        } finally {
            $this->testUser = null;
            $this->otherUser = null;
            $this->apiId = 0;
            $this->manualApiId = 0;

            Carbon::setTestNow();

            if ($remainingUsers !== null) {
                $this->assertSame(0, $remainingUsers, 'Cleanup must leave zero zz_oarace_test users.');
            }

            if ($remainingApis !== null) {
                $this->assertSame(0, $remainingApis, 'Cleanup must leave zero zz_oarace_test api rows.');
            }

            parent::tearDown();
        }
    }

    public function test_cancel_claims_next_cancel_before_provider_http_and_commits_insert(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $orderId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_cancel' => 1,
            'next_cancel' => $past,
        ]);
        $expectedNext = now()->addMinutes(1440)->toDateTimeString();

        $observedNext = null;
        $requestedUrl = null;
        $queries = [];

        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower((string) $query->sql);
        });

        Http::fake(function ($request) use ($orderId, &$observedNext, &$requestedUrl) {
            $requestedUrl = (string) $request->url();
            // Koneksi DB yang sama dengan transaksi service: nilai uncommitted
            // klaim next_cancel harus sudah terlihat saat HTTP terjadi.
            $observedNext = DB::table('order_list')->where('id', $orderId)->value('next_cancel');

            return Http::response(['cancel' => 'zz-oarace-can-1'], 200);
        });

        $result = app(OrderActionService::class)->requestCancel($this->testUser, $orderId);

        $this->assertSame(self::CANCEL_END_POINT, $requestedUrl);
        $this->assertSame($expectedNext, $observedNext, 'next_cancel harus sudah diklaim saat HTTP provider terjadi.');
        $this->assertNotFalse(strtotime((string) $observedNext));
        $this->assertGreaterThan(time(), strtotime((string) $observedNext), 'next_cancel saat HTTP harus di masa depan.');

        $this->assertSame(['cancel_id', 'order_id', 'msg'], array_keys($result));
        $this->assertSame($orderId, $result['order_id']);
        $this->assertGreaterThan(0, $result['cancel_id']);
        $this->assertSame('Berhasil melakukan permintaan cancel.', $result['msg']);

        $row = DB::table('cancel_list')->where('id', $result['cancel_id'])->first();
        $this->assertNotNull($row);
        $this->assertSame($this->testUser->id, (int) $row->user_id);
        $this->assertSame($orderId, (int) $row->order_id);
        $this->assertSame($this->apiId, (int) $row->api_id);
        $this->assertSame('zz-oarace-can-1', (string) $row->api_cancel_id);
        $this->assertSame($expectedNext, (string) DB::table('order_list')->where('id', $orderId)->value('next_cancel'));

        $lockQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'order_list') && str_contains($sql, 'for update')
        ));
        $this->assertNotEmpty($lockQueries, 'Lookup order harus memakai lockForUpdate.');

        Http::assertSentCount(1);
    }

    public function test_refill_claims_next_refill_before_provider_http_and_commits_insert(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $orderId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 1,
            'next_refill' => $past,
        ]);
        $expectedNext = now()->addMinutes(1440)->toDateTimeString();

        $observedNext = null;
        $requestedUrl = null;

        Http::fake(function ($request) use ($orderId, &$observedNext, &$requestedUrl) {
            $requestedUrl = (string) $request->url();
            $observedNext = DB::table('order_list')->where('id', $orderId)->value('next_refill');

            return Http::response(['refill' => 'zz-oarace-ref-1'], 200);
        });

        $result = app(OrderActionService::class)->requestRefill($this->testUser, $orderId);

        $this->assertSame(self::REFILL_END_POINT, $requestedUrl);
        $this->assertSame($expectedNext, $observedNext, 'next_refill harus sudah diklaim saat HTTP provider terjadi.');
        $this->assertNotFalse(strtotime((string) $observedNext));
        $this->assertGreaterThan(time(), strtotime((string) $observedNext), 'next_refill saat HTTP harus di masa depan.');

        $this->assertSame(['refill_id', 'order_id', 'msg'], array_keys($result));
        $this->assertSame($orderId, $result['order_id']);
        $this->assertGreaterThan(0, $result['refill_id']);
        $this->assertSame('Berhasil melakukan permintaan Refill.', $result['msg']);

        $row = DB::table('refill_list')->where('id', $result['refill_id'])->first();
        $this->assertNotNull($row);
        $this->assertSame($this->testUser->id, (int) $row->user_id);
        $this->assertSame($orderId, (int) $row->order_id);
        $this->assertSame($this->apiId, (int) $row->api_id);
        $this->assertSame('zz-oarace-ref-1', (string) $row->api_refill_id);
        $this->assertSame('Pending', (string) $row->status);
        $this->assertSame($expectedNext, (string) DB::table('order_list')->where('id', $orderId)->value('next_refill'));

        Http::assertSentCount(1);
    }

    public function test_provider_http_failure_rolls_back_claim_and_cancel_insert(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $orderId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_cancel' => 1,
            'next_cancel' => $past,
        ]);
        $expectedClaim = now()->addMinutes(1440)->toDateTimeString();

        $observedNext = null;
        Http::fake(function ($request) use ($orderId, &$observedNext) {
            $observedNext = DB::table('order_list')->where('id', $orderId)->value('next_cancel');

            return Http::response('provider error', 500);
        });

        $this->assertActionThrows(
            fn () => app(OrderActionService::class)->requestCancel($this->testUser, $orderId),
            self::CANCEL_FAILED
        );

        $this->assertSame($expectedClaim, $observedNext, 'Klaim next_cancel harus sudah terjadi sebelum HTTP gagal.');
        $this->assertSame(
            $past,
            (string) DB::table('order_list')->where('id', $orderId)->value('next_cancel'),
            'Rollback harus mengembalikan next_cancel ke nilai semula.'
        );
        $this->assertSame(0, DB::table('cancel_list')->where('order_id', $orderId)->count());
        Http::assertSentCount(1);
    }

    public function test_provider_invalid_response_rolls_back_claim_and_refill_insert(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $orderId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 1,
            'next_refill' => $past,
        ]);
        $expectedClaim = now()->addMinutes(1440)->toDateTimeString();

        $observedNext = null;
        Http::fake(function ($request) use ($orderId, &$observedNext) {
            $observedNext = DB::table('order_list')->where('id', $orderId)->value('next_refill');

            return Http::response('bukan json', 200);
        });

        $this->assertActionThrows(
            fn () => app(OrderActionService::class)->requestRefill($this->testUser, $orderId),
            self::REFILL_FAILED
        );

        $this->assertSame($expectedClaim, $observedNext, 'Klaim next_refill harus sudah terjadi sebelum respons gagal.');
        $this->assertSame(
            $past,
            (string) DB::table('order_list')->where('id', $orderId)->value('next_refill'),
            'Rollback harus mengembalikan next_refill ke nilai semula.'
        );
        $this->assertSame(0, DB::table('refill_list')->where('order_id', $orderId)->count());
        Http::assertSentCount(1);
    }

    public function test_rejected_cooldown_flag_and_ownership_gates_do_not_call_http_or_change_db(): void
    {
        Http::fake();
        $past = now()->subDay()->toDateTimeString();
        $future = now()->addHour()->toDateTimeString();

        // Gerbang: is_refund + status dievaluasi sebelum cooldown; flag
        // layanan tetap wajib. Status final/terminal ditolak tanpa HTTP.
        $cancelCases = [
            ['status' => 'Pending', 'is_cancel' => 1, 'next_cancel' => $future, 'message' => self::CANCEL_FAILED],
            ['status' => 'Success', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
            ['status' => 'Completed', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
            ['status' => 'Error', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
            ['status' => 'Partial', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
            ['status' => 'Canceled', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
            ['status' => 'Cancelled', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
            ['status' => 'Pending', 'is_cancel' => 1, 'is_refund' => 1, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
            ['status' => 'Pending', 'is_cancel' => 0, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
            ['status' => 'Success', 'is_cancel' => 0, 'next_cancel' => $past, 'message' => self::CANCEL_UNAVAILABLE],
        ];

        foreach ($cancelCases as $case) {
            $message = $case['message'];
            unset($case['message']);

            $orderId = $this->createOrderRow($this->testUser, $case);
            $before = DB::table('order_list')->where('id', $orderId)->first();

            $this->assertActionThrows(
                fn () => app(OrderActionService::class)->requestCancel($this->testUser, $orderId),
                $message
            );

            $after = DB::table('order_list')->where('id', $orderId)->first();
            $this->assertEquals($before, $after, 'Gerbang cancel menolak: baris order tidak boleh berubah.');
            $this->assertSame(0, DB::table('cancel_list')->where('order_id', $orderId)->count());
        }

        $refillCases = [
            ['status' => 'Success', 'is_refill' => 1, 'next_refill' => $future, 'message' => self::REFILL_FAILED],
            ['status' => 'Pending', 'is_refill' => 1, 'next_refill' => $past, 'message' => self::REFILL_UNAVAILABLE],
            ['status' => 'Pending', 'is_refill' => 1, 'next_refill' => $future, 'message' => self::REFILL_UNAVAILABLE],
            ['status' => 'Processing', 'is_refill' => 1, 'next_refill' => $past, 'message' => self::REFILL_UNAVAILABLE],
            ['status' => 'Error', 'is_refill' => 1, 'next_refill' => $past, 'message' => self::REFILL_UNAVAILABLE],
            ['status' => 'Partial', 'is_refill' => 1, 'next_refill' => $past, 'message' => self::REFILL_UNAVAILABLE],
            ['status' => 'Success', 'is_refill' => 1, 'is_refund' => 1, 'next_refill' => $past, 'message' => self::REFILL_UNAVAILABLE],
            ['status' => 'Success', 'is_refill' => 0, 'next_refill' => $past, 'message' => self::REFILL_UNAVAILABLE],
            ['status' => 'Pending', 'is_refill' => 0, 'next_refill' => $past, 'message' => self::REFILL_UNAVAILABLE],
        ];

        foreach ($refillCases as $case) {
            $message = $case['message'];
            unset($case['message']);

            $orderId = $this->createOrderRow($this->testUser, $case);
            $before = DB::table('order_list')->where('id', $orderId)->first();

            $this->assertActionThrows(
                fn () => app(OrderActionService::class)->requestRefill($this->testUser, $orderId),
                $message
            );

            $after = DB::table('order_list')->where('id', $orderId)->first();
            $this->assertEquals($before, $after, 'Gerbang refill menolak: baris order tidak boleh berubah.');
            $this->assertSame(0, DB::table('refill_list')->where('order_id', $orderId)->count());
        }

        // Order milik user lain: tidak ditemukan, DB tetap utuh.
        $foreignOrderId = $this->createOrderRow($this->otherUser, [
            'status' => 'Pending',
            'is_cancel' => 1,
            'is_refill' => 1,
            'next_cancel' => $past,
            'next_refill' => $past,
        ]);
        $beforeForeign = DB::table('order_list')->where('id', $foreignOrderId)->first();

        $this->assertActionThrows(
            fn () => app(OrderActionService::class)->requestCancel($this->testUser, $foreignOrderId),
            'Pesanan tidak ditemukan'
        );
        $this->assertActionThrows(
            fn () => app(OrderActionService::class)->requestRefill($this->testUser, $foreignOrderId),
            'Pesanan tidak ditemukan'
        );

        $this->assertEquals($beforeForeign, DB::table('order_list')->where('id', $foreignOrderId)->first());
        $this->assertSame(0, DB::table('cancel_list')->where('order_id', $foreignOrderId)->count());
        $this->assertSame(0, DB::table('refill_list')->where('order_id', $foreignOrderId)->count());

        Http::assertNothingSent();
    }

    public function test_second_request_after_claim_fails_time_gate_without_extra_http_or_insert(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $cancelOrderId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_cancel' => 1,
            'next_cancel' => $past,
        ]);
        $refillOrderId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 1,
            'next_refill' => $past,
        ]);

        $sequence = 0;
        Http::fake(function ($request) use (&$sequence) {
            $sequence++;

            return Http::response([
                'cancel' => 'zz-oarace-can-' . $sequence,
                'refill' => 'zz-oarace-ref-' . $sequence,
            ], 200);
        });

        $service = app(OrderActionService::class);
        $cancel = $service->requestCancel($this->testUser, $cancelOrderId);
        $refill = $service->requestRefill($this->testUser, $refillOrderId);

        $this->assertGreaterThan(0, $cancel['cancel_id']);
        $this->assertGreaterThan(0, $refill['refill_id']);

        // State order sudah terklaim; permintaan kedua ditolak gerbang waktu
        // (terbaca dari baris yang dikunci/terbaru), tanpa HTTP/insert tambahan.
        $this->assertActionThrows(
            fn () => $service->requestCancel($this->testUser, $cancelOrderId),
            self::CANCEL_FAILED
        );
        $this->assertActionThrows(
            fn () => $service->requestRefill($this->testUser, $refillOrderId),
            self::REFILL_FAILED
        );

        $this->assertSame(1, DB::table('cancel_list')->where('order_id', $cancelOrderId)->count());
        $this->assertSame(1, DB::table('refill_list')->where('order_id', $refillOrderId)->count());
        $this->assertSame(now()->addMinutes(1440)->toDateTimeString(), (string) DB::table('order_list')->where('id', $cancelOrderId)->value('next_cancel'));
        $this->assertSame(now()->addMinutes(1440)->toDateTimeString(), (string) DB::table('order_list')->where('id', $refillOrderId)->value('next_refill'));
        Http::assertSentCount(2);
    }

    public function test_manual_provider_claims_and_inserts_without_http(): void
    {
        Http::fake();
        $past = now()->subDay()->toDateTimeString();
        $expectedNext = now()->addMinutes(1440)->toDateTimeString();

        $cancelOrderId = $this->createOrderRow($this->testUser, [
            'api_id' => $this->manualApiId,
            'status' => 'Pending',
            'is_cancel' => 1,
            'next_cancel' => $past,
        ]);
        $refillOrderId = $this->createOrderRow($this->testUser, [
            'api_id' => $this->manualApiId,
            'status' => 'Success',
            'is_refill' => 1,
            'next_refill' => $past,
        ]);

        $service = app(OrderActionService::class);
        $cancel = $service->requestCancel($this->testUser, $cancelOrderId);
        $refill = $service->requestRefill($this->testUser, $refillOrderId);

        $cancelRow = DB::table('cancel_list')->where('id', $cancel['cancel_id'])->first();
        $this->assertNotNull($cancelRow);
        $this->assertSame(0, (int) $cancelRow->api_cancel_id);
        $this->assertSame(0, (int) $cancelRow->api_log_cancel);
        $this->assertSame($expectedNext, (string) DB::table('order_list')->where('id', $cancelOrderId)->value('next_cancel'));

        $refillRow = DB::table('refill_list')->where('id', $refill['refill_id'])->first();
        $this->assertNotNull($refillRow);
        $this->assertSame(0, (int) $refillRow->api_refill_id);
        $this->assertSame(0, (int) $refillRow->api_log_refill);
        $this->assertSame($expectedNext, (string) DB::table('order_list')->where('id', $refillOrderId)->value('next_refill'));

        Http::assertNothingSent();
    }

    private function assertActionThrows(callable $callback, string $expectedMessage): void
    {
        try {
            $callback();
        } catch (LegacyOrderActionException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());

            return;
        }

        $this->fail('Expected LegacyOrderActionException: ' . $expectedMessage);
    }

    private function createOrderRow(User $user, array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $user->id,
            'service_id' => 0,
            'service' => 'zz oarace service',
            'target' => 'https://example.test/' . self::PREFIX . '/' . Str::lower(Str::random(8)),
            'quantity' => 1,
            'price' => 0,
            'profit' => 0,
            'status' => 'Pending',
            'is_api' => 1,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0,
            'api_id' => $this->apiId,
            'api_order_id' => 'zz-oarace-' . Str::lower(Str::random(8)),
            'ip_address' => '127.0.0.1',
            'next_refill' => null,
            'next_cancel' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function createApiFixture(bool $manual): int
    {
        $apiId = (int) DB::table('api')->insertGetId([
            'name' => self::PREFIX . '_api_' . Str::lower(Str::random(8)),
            'api_id' => 'zz-oarace-' . Str::lower(Str::random(8)),
            'api_key' => Str::random(16),
            'secret_key' => Str::random(16),
            'is_manual' => $manual ? 1 : 0,
            'status' => 1,
        ]);

        if ($manual) {
            return $apiId;
        }

        DB::table('api_cancel')->insert([
            'api_id' => $apiId,
            'end_point' => self::CANCEL_END_POINT,
            'success_response' => '{}',
            'method' => 'POST',
            'cancel_id_key' => 'cancel',
        ]);
        DB::table('api_refill')->insert([
            'api_id' => $apiId,
            'end_point' => self::REFILL_END_POINT,
            'success_response' => '{}',
            'method' => 'POST',
            'refill_id_key' => 'refill',
        ]);

        foreach (['cancel', 'refill'] as $type) {
            DB::table('api_request_param')->insert([
                'param_key' => 'order_id',
                'param_value' => 'order_id',
                'param_type' => 'table_column',
                'api_type' => $type,
                'api_id' => $apiId,
            ]);
        }

        return $apiId;
    }

    private function makeTestUser(string $suffix): User
    {
        $now = now()->toDateTimeString();
        $username = self::PREFIX . '_' . $suffix . '_' . Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('order-action-race-test-password'),
            'full_name' => 'Order Action Race Test',
            'email' => $username . '@example.test',
            'balance' => 1000000000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'whatsapp_number' => '081200000004',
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

    private function cleanupTestData(): void
    {
        $apiIds = DB::table('api')
            ->where('name', 'like', self::PREFIX . '%')
            ->pluck('id');

        if ($apiIds->isNotEmpty()) {
            DB::table('api_request_param')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_cancel')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_refill')->whereIn('api_id', $apiIds)->delete();
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }

        $userIds = DB::table('user')
            ->where('username', 'like', self::PREFIX . '%')
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
        DB::table('cancel_list')->whereIn('user_id', $userIds)->delete();
        DB::table('order_list')->whereIn('user_id', $userIds)->delete();

        if (Schema::hasTable('log_balance_usage')) {
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        }

        DB::table('user')->whereIn('id', $userIds)->delete();
    }
}
