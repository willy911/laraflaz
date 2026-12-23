<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\User;
use App\Support\LegacyCrypto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji endpoint API TULIS legacy (order/cancel/refill/status_refill/
 * deposit/deposit_methods/deposit_status).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — tidak pernah menulis
 * ke database lain. Setiap test membuat user disposable `zz_apiwrite_test*`
 * beserta seluruh jejak tulisnya dan membersihkannya di tearDown
 * (log_balance_usage, refill_list, cancel_list, order_list, deposit, user,
 * api + api_cancel/api_refill/api_request_param disposable).
 *
 * Catatan: route /api/* untuk endpoint tulis diwiring oleh mandor, jadi
 * test ini bisa gagal 404 sampai wiring selesai. Provider/gateway
 * dipanggil aktif dengan respons HTTP di-fake deterministik.
 */
class LegacyApiWriteTest extends TestCase
{
    private const USERNAME_PREFIX = 'zz_apiwrite_test';

    private const API_NAME_PREFIX = 'zz_apiwrite_test_api_';

    private const CANCEL_FAILED = 'Gagal Melakukan Permintaan cancel (Waktu cancel Sebelumnya Belum Selesai)';

    private const REFILL_FAILED = 'Gagal Melakukan Permintaan Refill (Waktu Refill Sebelumnya Belum Selesai)';

    private ?User $testUser = null;

    private string $secretKey = '';

    private int $fakeSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Legacy API write tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach ([
            'user',
            'order_list',
            'cancel_list',
            'refill_list',
            'deposit',
            'service',
            'api',
            'api_cancel',
            'api_refill',
            'api_request_param',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Legacy API write tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        $this->fakeSequence = 0;

        // Provider/gateway dipanggil aktif: semua respons di-fake deterministik.
        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, 'flazpay.id')) {
                return Http::response([
                    'status' => true,
                    'data' => ['unique_code' => 'zz-dep-'.Str::lower(Str::random(8))],
                ], 200);
            }

            $this->fakeSequence++;

            return Http::response([
                'order' => 'zz-ord-'.$this->fakeSequence,
                'refill' => 'zz-ref-'.$this->fakeSequence,
                'cancel' => 'zz-can-'.$this->fakeSequence,
                'status' => 'Completed',
                'start_count' => 10,
                'remains' => 0,
            ], 200);
        });

        $this->cleanupDisposableData();
        $this->testUser = $this->makeTestUser();
        $this->secretKey = LegacyCrypto::encrypt((string) $this->testUser->id);
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } finally {
            $this->testUser = null;
            $this->secretKey = '';
            parent::tearDown();
        }
    }

    public function test_order_creates_order_and_debits_balance(): void
    {
        $service = $this->placeableService();

        if (! $service) {
            $this->markTestSkipped('fp_test_dev has no active API service with positive price.');
        }

        $quantity = $this->quantityFor($service);
        $balanceBefore = (float) $this->testUser->balance;

        $response = $this->post('/api/order', $this->payload([
            'service' => $service->id,
            'target' => 'https://example.test/zz-apiwrite',
            'quantity' => $quantity,
        ]));

        $response->assertStatus(200)
            ->assertJsonPath('status', true);

        $orderId = (int) $response->json('data.id');
        $this->assertGreaterThan(0, $orderId);

        $this->assertDatabaseHas('order_list', [
            'id' => $orderId,
            'user_id' => $this->testUser->id,
            'service_id' => $service->id,
        ]);

        $balanceAfter = (float) DB::table('user')->where('id', $this->testUser->id)->value('balance');
        $this->assertLessThan($balanceBefore, $balanceAfter, 'Balance must decrease after placing an order.');

        $this->assertEqualsWithDelta($balanceAfter, (float) $response->json('data.last_balance'), 0.01);
        $this->assertEqualsWithDelta($balanceBefore, (float) $response->json('data.beginning_balance'), 0.01);

        $order = DB::table('order_list')->where('id', $orderId)->first();
        $this->assertStringStartsWith('zz-ord-', (string) $order->api_order_id);
        $this->assertSame((int) $service->api_id, (int) $order->api_id);

        $endPoint = DB::table('api_order')->where('api_id', (int) $service->api_id)->value('end_point');
        $this->assertNotEmpty($endPoint);
        Http::assertSent(fn ($request) => $request->url() === $endPoint);
        Http::assertSentCount(1);
    }

    public function test_cancel_and_refill_create_pending_requests(): void
    {
        $service = $this->placeableService();

        if (! $service) {
            $this->markTestSkipped('fp_test_dev has no active API service with positive price.');
        }

        $orderId = $this->placeOrder($service);
        $past = now()->subDay()->toDateTimeString();

        DB::table('order_list')->where('id', $orderId)->update([
            'is_cancel' => 1,
            'is_refill' => 1,
            'status' => 'Pending',
            'next_cancel' => $past,
        ]);

        $cancel = $this->post('/api/cancel', $this->payload(['id' => $orderId]));
        $cancel->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.order_id', $orderId);

        $cancelId = (int) $cancel->json('data.cancel_id');
        $this->assertGreaterThan(0, $cancelId);
        $this->assertDatabaseHas('cancel_list', [
            'id' => $cancelId,
            'user_id' => $this->testUser->id,
            'order_id' => $orderId,
        ]);
        $cancelRow = DB::table('cancel_list')->where('id', $cancelId)->first();
        $this->assertStringStartsWith('zz-can-', (string) $cancelRow->api_cancel_id);
        $this->assertStringContainsString('zz-can-', (string) $cancelRow->api_log_cancel);
        $this->assertNextCooldownAdvanced('next_cancel', $orderId);

        DB::table('order_list')->where('id', $orderId)->update([
            'status' => 'Success',
            'next_refill' => $past,
        ]);

        $refill = $this->post('/api/refill', $this->payload(['id' => $orderId]));
        $refill->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.order_id', $orderId);

        $refillId = (int) $refill->json('data.refill_id');
        $this->assertGreaterThan(0, $refillId);
        $this->assertDatabaseHas('refill_list', [
            'id' => $refillId,
            'user_id' => $this->testUser->id,
            'order_id' => $orderId,
            'status' => 'Pending',
        ]);
        $refillRow = DB::table('refill_list')->where('id', $refillId)->first();
        $this->assertStringStartsWith('zz-ref-', (string) $refillRow->api_refill_id);
        $this->assertStringContainsString('zz-ref-', (string) $refillRow->api_log_refill);
        $this->assertNextCooldownAdvanced('next_refill', $orderId);

        // status_refill membaca baris refill yang baru dibuat.
        $this->post('/api/status_refill', $this->payload(['id' => $refillId]))
            ->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.status', 'Pending');

        $cancelEndPoint = DB::table('api_cancel')->where('api_id', (int) $service->api_id)->value('end_point');
        $refillEndPoint = DB::table('api_refill')->where('api_id', (int) $service->api_id)->value('end_point');
        $this->assertNotEmpty($cancelEndPoint);
        $this->assertNotEmpty($refillEndPoint);
        Http::assertSent(fn ($request) => $request->url() === $cancelEndPoint);
        Http::assertSent(fn ($request) => $request->url() === $refillEndPoint);
        Http::assertSentCount(3);
    }

    public function test_cancel_rejects_disabled_flag_and_active_cooldown(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $future = now()->addHour()->toDateTimeString();

        // Gerbang: flag layanan, status non-final, is_refund=0, lalu cooldown.
        $cases = [
            ['status' => 'Pending', 'is_cancel' => 0, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Success', 'is_cancel' => 0, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Success', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Completed', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Error', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Partial', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Pending', 'is_cancel' => 1, 'is_refund' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Pending', 'is_cancel' => 1, 'next_cancel' => $future, 'message' => self::CANCEL_FAILED],
            ['status' => 'Success', 'is_cancel' => 1, 'next_cancel' => $future, 'message' => 'Pesanan tidak dapat dibatalkan.'],
        ];

        foreach ($cases as $case) {
            $message = $case['message'];
            $nextCancel = $case['next_cancel'];
            unset($case['message']);

            $orderId = $this->createOrderRow($case);

            $this->post('/api/cancel', $this->payload(['id' => $orderId]))
                ->assertStatus(200)
                ->assertJsonPath('status', false)
                ->assertJsonPath('data', $message);

            $this->assertSame(0, DB::table('cancel_list')->where('order_id', $orderId)->count());
            $this->assertSame(
                $nextCancel,
                (string) DB::table('order_list')->where('id', $orderId)->value('next_cancel')
            );
        }

        Http::assertNothingSent();
    }

    public function test_refill_rejects_disabled_flag_and_active_cooldown(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $future = now()->addHour()->toDateTimeString();

        // Gerbang: flag layanan, status Success/Completed, is_refund=0, lalu cooldown.
        $cases = [
            ['status' => 'Success', 'is_refill' => 0, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Pending', 'is_refill' => 0, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Pending', 'is_refill' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Processing', 'is_refill' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Error', 'is_refill' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Partial', 'is_refill' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Success', 'is_refill' => 1, 'is_refund' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Success', 'is_refill' => 1, 'next_refill' => $future, 'message' => self::REFILL_FAILED],
            ['status' => 'Pending', 'is_refill' => 1, 'next_refill' => $future, 'message' => 'Refill belum bisa digunakan.'],
        ];

        foreach ($cases as $case) {
            $message = $case['message'];
            $nextRefill = $case['next_refill'];
            unset($case['message']);

            $orderId = $this->createOrderRow($case);

            $this->post('/api/refill', $this->payload(['id' => $orderId]))
                ->assertStatus(200)
                ->assertJsonPath('status', false)
                ->assertJsonPath('data', $message);

            $this->assertSame(0, DB::table('refill_list')->where('order_id', $orderId)->count());
            $this->assertSame(
                $nextRefill,
                (string) DB::table('order_list')->where('id', $orderId)->value('next_refill')
            );
        }

        Http::assertNothingSent();
    }

    public function test_cancel_allows_non_final_statuses_and_rejects_final_or_refunded(): void
    {
        $apiId = $this->createManualApiFixture();
        $past = now()->subDay()->toDateTimeString();

        $allowedStatuses = ['Pending', 'Processing', 'In progress', '', 'Queued'];

        foreach ($allowedStatuses as $status) {
            $orderId = $this->createOrderRow([
                'status' => $status,
                'is_cancel' => 1,
                'next_cancel' => $past,
                'api_id' => $apiId,
            ]);

            $response = $this->post('/api/cancel', $this->payload(['id' => $orderId]));

            $response->assertStatus(200)
                ->assertJsonPath('status', true)
                ->assertJsonPath('data.order_id', $orderId);

            $cancelId = (int) $response->json('data.cancel_id');
            $this->assertGreaterThan(0, $cancelId);

            $row = DB::table('cancel_list')->where('id', $cancelId)->first();
            $this->assertNotNull($row);
            $this->assertSame($this->testUser->id, (int) $row->user_id);
            $this->assertSame($orderId, (int) $row->order_id);
            $this->assertSame($apiId, (int) $row->api_id);
            $this->assertSame('0', (string) $row->api_cancel_id);
            $this->assertSame('0', (string) $row->api_log_cancel);
            $this->assertNextCooldownAdvanced('next_cancel', $orderId);
        }

        $rejectedCases = [
            ['status' => 'Success', 'is_cancel' => 1, 'is_refund' => 0],
            ['status' => 'Completed', 'is_cancel' => 1, 'is_refund' => 0],
            ['status' => '  sUcCeSs ', 'is_cancel' => 1, 'is_refund' => 0],
            ['status' => 'Error', 'is_cancel' => 1, 'is_refund' => 0],
            ['status' => 'Partial', 'is_cancel' => 1, 'is_refund' => 0],
            ['status' => 'Canceled', 'is_cancel' => 1, 'is_refund' => 0],
            ['status' => 'Cancelled', 'is_cancel' => 1, 'is_refund' => 0],
            ['status' => 'Pending', 'is_cancel' => 1, 'is_refund' => 1],
        ];

        foreach ($rejectedCases as $case) {
            $orderId = $this->createOrderRow(array_merge($case, [
                'next_cancel' => $past,
                'api_id' => $apiId,
            ]));

            $this->post('/api/cancel', $this->payload(['id' => $orderId]))
                ->assertStatus(200)
                ->assertJsonPath('status', false)
                ->assertJsonPath('data', 'Pesanan tidak dapat dibatalkan.');

            $this->assertSame(0, DB::table('cancel_list')->where('order_id', $orderId)->count());
            $this->assertSame(
                $past,
                (string) DB::table('order_list')->where('id', $orderId)->value('next_cancel')
            );
        }

        // Provider manual: tanpa HTTP sama sekali.
        Http::assertNothingSent();
    }

    public function test_refill_allows_success_completed_and_rejects_other_status_or_refunded(): void
    {
        $apiId = $this->createManualApiFixture();
        $past = now()->subDay()->toDateTimeString();

        $allowedStatuses = ['Success', 'Completed', '  sUcCeSs '];

        foreach ($allowedStatuses as $status) {
            $orderId = $this->createOrderRow([
                'status' => $status,
                'is_refill' => 1,
                'next_refill' => $past,
                'api_id' => $apiId,
            ]);

            $response = $this->post('/api/refill', $this->payload(['id' => $orderId]));

            $response->assertStatus(200)
                ->assertJsonPath('status', true)
                ->assertJsonPath('data.order_id', $orderId);

            $refillId = (int) $response->json('data.refill_id');
            $this->assertGreaterThan(0, $refillId);

            $row = DB::table('refill_list')->where('id', $refillId)->first();
            $this->assertNotNull($row);
            $this->assertSame($this->testUser->id, (int) $row->user_id);
            $this->assertSame($orderId, (int) $row->order_id);
            $this->assertSame($apiId, (int) $row->api_id);

            if (Schema::hasColumn('refill_list', 'status')) {
                $this->assertSame('Pending', (string) $row->status);
            }

            $this->assertSame('0', (string) $row->api_refill_id);
            $this->assertSame('0', (string) $row->api_log_refill);
            $this->assertNextCooldownAdvanced('next_refill', $orderId);
        }

        $rejectedCases = [
            ['status' => 'Pending', 'is_refill' => 1, 'is_refund' => 0],
            ['status' => 'Processing', 'is_refill' => 1, 'is_refund' => 0],
            ['status' => 'In progress', 'is_refill' => 1, 'is_refund' => 0],
            ['status' => 'Error', 'is_refill' => 1, 'is_refund' => 0],
            ['status' => 'Partial', 'is_refill' => 1, 'is_refund' => 0],
            ['status' => 'Canceled', 'is_refill' => 1, 'is_refund' => 0],
            ['status' => 'Success', 'is_refill' => 1, 'is_refund' => 1],
        ];

        foreach ($rejectedCases as $case) {
            $orderId = $this->createOrderRow(array_merge($case, [
                'next_refill' => $past,
                'api_id' => $apiId,
            ]));

            $this->post('/api/refill', $this->payload(['id' => $orderId]))
                ->assertStatus(200)
                ->assertJsonPath('status', false)
                ->assertJsonPath('data', 'Refill belum bisa digunakan.');

            $this->assertSame(0, DB::table('refill_list')->where('order_id', $orderId)->count());
            $this->assertSame(
                $past,
                (string) DB::table('order_list')->where('id', $orderId)->value('next_refill')
            );
        }

        // Provider manual: tanpa HTTP sama sekali.
        Http::assertNothingSent();
    }

    public function test_status_refill_reports_pending(): void
    {
        $orderId = $this->createOrderRow();

        $now = now()->toDateTimeString();
        $refillId = DB::table('refill_list')->insertGetId([
            'user_id' => $this->testUser->id,
            'order_id' => $orderId,
            'api_id' => 0,
            'service' => 'zz api write service',
            'target' => 'https://example.test/zz-apiwrite',
            'status' => 'Pending',
            'api_refill_id' => 0,
            'api_log_refill' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->post('/api/status_refill', $this->payload(['id' => $refillId]))
            ->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.status', 'Pending');
    }

    public function test_deposit_methods_returns_list(): void
    {
        $response = $this->post('/api/deposit_methods', $this->payload());

        $response->assertStatus(200)
            ->assertJsonPath('status', true);

        $this->assertIsArray($response->json('data'));
    }

    public function test_deposit_creates_pending_deposit(): void
    {
        $method = $this->activeNonDirectMethod();

        if (! $method) {
            $this->markTestSkipped('fp_test_dev has no active non-direct deposit method.');
        }

        $amount = max((float) $method->min_deposit, 10000.0);

        $response = $this->post('/api/deposit', $this->payload([
            'method' => $method->id,
            'amount' => $amount,
            'phone_number' => '081200000000',
        ]));

        $response->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.status', 'Pending');

        $depositId = (int) $response->json('data.id');
        $this->assertGreaterThan(0, $depositId);

        $this->assertDatabaseHas('deposit', [
            'id' => $depositId,
            'user_id' => $this->testUser->id,
            'deposit_method_id' => $method->id,
            'status' => 'Pending',
        ]);

        $deposit = DB::table('deposit')->where('id', $depositId)->first();
        $this->assertStringStartsWith('zz-dep-', (string) $deposit->reference);
        $decoded = json_decode((string) $deposit->payment_gateway_response, true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['status'] ?? false);

        Http::assertSent(fn ($request) => $request->url() === 'https://flazpay.id/snap/v1/request/create');
        Http::assertSentCount(1);
    }

    public function test_wrong_api_key_is_rejected(): void
    {
        $response = $this->post('/api/order', [
            'secret_key' => $this->secretKey,
            'api_key' => 'zz-invalid-api-key',
            'service' => 1,
            'target' => 'https://example.test/zz-apiwrite',
            'quantity' => 1,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', false)
            ->assertJsonPath('data', 'Api key salah');

        $this->assertSame('Api key salah', $response->json('data'));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'secret_key' => $this->secretKey,
            'api_key' => (string) $this->testUser->api_key,
        ], $overrides);
    }

    private function placeableService(): ?Service
    {
        return Service::query()
            ->where('status', 1)
            ->where('api', 1)
            ->where('type', '!=', 'Custom Comments')
            ->where('price', '>', 0)
            ->where('min', '>', 0)
            ->whereColumn('max', '>=', 'min')
            ->whereIn('api_id', function ($query) {
                $query->select('api.id')
                    ->from('api')
                    ->join('api_order', 'api_order.api_id', '=', 'api.id')
                    ->where('api.is_manual', 0)
                    ->whereNotNull('api_order.end_point')
                    ->where('api_order.end_point', '<>', '');
            })
            ->orderBy('id')
            ->first();
    }

    private function quantityFor(Service $service): int
    {
        $quantity = (int) $service->min;

        return max(1, $quantity);
    }

    private function placeOrder(Service $service): int
    {
        $response = $this->post('/api/order', $this->payload([
            'service' => $service->id,
            'target' => 'https://example.test/zz-apiwrite',
            'quantity' => $this->quantityFor($service),
        ]));

        $response->assertStatus(200)->assertJsonPath('status', true);

        return (int) $response->json('data.id');
    }

    /**
     * Baris order minimal langsung ke DB (tanpa endpoint), untuk menguji
     * status_refill dan penolakan gerbang (flag/cooldown) secara terisolasi.
     * Default api_id 0 hanya aman untuk kasus yang berhenti sebelum provider;
     * kasus sukses wajib mengisi api_id provider disposable.
     */
    private function createOrderRow(array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $this->testUser->id,
            'service_id' => 0,
            'service' => 'zz api write service',
            'target' => 'https://example.test/zz-apiwrite',
            'quantity' => 1,
            'price' => 0,
            'profit' => 0,
            'status' => 'Pending',
            'is_api' => 1,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0,
            'api_id' => 0,
            'api_order_id' => 'local-zz',
            'ip_address' => '127.0.0.1',
            'next_refill' => null,
            'next_cancel' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function assertNextCooldownAdvanced(string $column, int $orderId): void
    {
        $value = DB::table('order_list')->where('id', $orderId)->value($column);
        $timestamp = strtotime((string) $value);
        $this->assertNotFalse($timestamp);
        $this->assertGreaterThanOrEqual(now()->timestamp + 1439 * 60, $timestamp);
        $this->assertLessThanOrEqual(now()->timestamp + 1441 * 60, $timestamp);
    }

    private function createManualApiFixture(): int
    {
        return (int) DB::table('api')->insertGetId([
            'name' => self::API_NAME_PREFIX . Str::lower(Str::random(8)),
            'api_id' => 'zz-apiwrite-' . Str::lower(Str::random(8)),
            'api_key' => Str::random(16),
            'secret_key' => Str::random(16),
            'is_manual' => 1,
            'status' => 1,
        ]);
    }

    private function activeNonDirectMethod(): ?object
    {
        return DB::table('deposit_method')
            ->where('status', 1)
            ->orderBy('id')
            ->get()
            ->first(function ($method) {
                return strtolower(trim((string) ($method->type ?? ''))) !== 'direct';
            });
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();
        $username = self::USERNAME_PREFIX . '_' . Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('api-write-test-password'),
            'full_name' => 'API Write Test',
            'email' => $username . '@example.test',
            'balance' => 1000000000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'whatsapp_number' => '081200000001',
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

    private function cleanupDisposableData(): void
    {
        $ids = DB::table('user')
            ->where('username', 'like', self::USERNAME_PREFIX . '%')
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            DB::table('log_balance_usage')->whereIn('user_id', $ids)->delete();
            DB::table('refill_list')->whereIn('user_id', $ids)->delete();
            DB::table('cancel_list')->whereIn('user_id', $ids)->delete();
            DB::table('order_list')->whereIn('user_id', $ids)->delete();
            DB::table('deposit')->whereIn('user_id', $ids)->delete();
            DB::table('user')->whereIn('id', $ids)->delete();
        }

        $apiIds = DB::table('api')
            ->where('name', 'like', self::API_NAME_PREFIX . '%')
            ->pluck('id');

        if ($apiIds->isNotEmpty()) {
            DB::table('api_request_param')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_cancel')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_refill')->whereIn('api_id', $apiIds)->delete();
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }
    }
}
