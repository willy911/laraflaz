<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DepositController;
use App\Http\Controllers\Admin\DepositMethodController;
use App\Http\Controllers\Admin\LogBalanceUsageController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\TicketController;
use App\Models\Admin;
use App\Models\OrderList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji modul admin orders/deposits/tickets (batch 7b) dengan panggilan
 * controller langsung. WAJIB DB_DATABASE=fp_test_dev — test hanya membuat
 * baris disposable berprefix `zz_`/`ZZ Batch7b` dan selalu membersihkannya
 * di tearDown, termasuk saat test gagal.
 */
class AdminOrdersDepositsTicketsTest extends TestCase
{
    private const ADMIN_USERNAME = 'zz_admin_batch7b';

    private const USER_USERNAME = 'zz_batch7b_user';

    private const METHOD_NAME = 'ZZ Batch7b Method';

    private const USER_START_BALANCE = 1000.0;

    private const DEPOSIT_BALANCE = 9900.0;

    private const API_NAME_PREFIX = 'zz_batch7b_api_';

    private const CANCEL_END_POINT = 'https://zz-batch7b.test/api/cancel';

    private const REFILL_END_POINT = 'https://zz-batch7b.test/api/refill';

    private ?Admin $admin = null;

    private int $userId = 0;

    private int $methodId = 0;

    private int $depositId = 0;

    private string $depositReference = '';

    private int $orderId = 0;

    private int $manualApiId = 0;

    private int $ticketId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin orders/deposits/tickets tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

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
            parent::tearDown();
        }
    }

    public function test_deposit_confirm_credits_balance_exactly_once(): void
    {
        $this->actingAs($this->admin, 'admin');

        $this->assertSame(0, $this->depositLogCount());
        $this->assertSame(self::USER_START_BALANCE, $this->userBalance());

        app(DepositController::class)->confirm($this->adminRequest("/admin/deposit/{$this->depositId}/confirm"), $this->depositId);

        $this->assertSame('Success', (string) DB::table('deposit')->where('id', $this->depositId)->value('status'));
        $this->assertSame(self::USER_START_BALANCE + self::DEPOSIT_BALANCE, $this->userBalance());
        $this->assertSame(1, $this->depositLogCount());

        $log = DB::table('log_balance_usage')
            ->where('user_id', $this->userId)
            ->where('category', 'deposit')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame(self::DEPOSIT_BALANCE, (float) $log->amount);
        $this->assertSame(self::USER_START_BALANCE, (float) $log->beginning_balance);
        $this->assertSame(self::USER_START_BALANCE + self::DEPOSIT_BALANCE, (float) $log->last_balance);

        // Konfirmasi kedua pada deposit yang sudah final: tanpa kredit ganda.
        app(DepositController::class)->confirm($this->adminRequest("/admin/deposit/{$this->depositId}/confirm"), $this->depositId);

        $this->assertSame('Success', (string) DB::table('deposit')->where('id', $this->depositId)->value('status'));
        $this->assertSame(self::USER_START_BALANCE + self::DEPOSIT_BALANCE, $this->userBalance());
        $this->assertSame(1, $this->depositLogCount());
    }

    public function test_deposit_status_json_confirm_is_idempotent_and_rejects_final_transition(): void
    {
        $this->actingAs($this->admin, 'admin');

        $controller = app(DepositController::class);

        $response = $controller->updateStatus(
            $this->adminJsonRequest("/admin/deposit/{$this->depositId}/status", ['status' => 'Success']),
            $this->depositId
        );

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'status' => true,
            'message' => 'Konfirmasi deposit berhasil! Deposit #'.$this->depositId.' Success.',
        ], $response->getData(true));

        $this->assertSame('Success', (string) DB::table('deposit')->where('id', $this->depositId)->value('status'));
        $this->assertSame(self::USER_START_BALANCE + self::DEPOSIT_BALANCE, $this->userBalance());
        $this->assertSame(1, $this->depositLogCount());

        // Panggilan kedua dengan status sama: sukses idempoten tanpa kredit ganda.
        $repeat = $controller->updateStatus(
            $this->adminJsonRequest("/admin/deposit/{$this->depositId}/status", ['status' => 'Success']),
            $this->depositId
        );

        $this->assertInstanceOf(JsonResponse::class, $repeat);
        $this->assertSame(200, $repeat->getStatusCode());
        $this->assertSame([
            'status' => true,
            'message' => 'Deposit #'.$this->depositId.' sudah Success; tidak ada perubahan.',
        ], $repeat->getData(true));
        $this->assertSame(self::USER_START_BALANCE + self::DEPOSIT_BALANCE, $this->userBalance());
        $this->assertSame(1, $this->depositLogCount());

        // Success -> Canceled pada deposit final ditolak 422 dan status tetap Success.
        $reject = $controller->updateStatus(
            $this->adminJsonRequest("/admin/deposit/{$this->depositId}/status", ['status' => 'Canceled']),
            $this->depositId
        );

        $this->assertInstanceOf(JsonResponse::class, $reject);
        $this->assertSame(422, $reject->getStatusCode());
        $this->assertSame([
            'status' => false,
            'message' => 'Deposit #'.$this->depositId.' sudah final (Success) dan tidak bisa diubah.',
        ], $reject->getData(true));
        $this->assertSame('Success', (string) DB::table('deposit')->where('id', $this->depositId)->value('status'));
        $this->assertSame(1, $this->depositLogCount());
    }

    public function test_deposit_status_json_cancel_without_balance_change_and_rejects_reactivation(): void
    {
        $this->actingAs($this->admin, 'admin');

        $controller = app(DepositController::class);

        $response = $controller->updateStatus(
            $this->adminJsonRequest("/admin/deposit/{$this->depositId}/status", ['status' => 'Canceled']),
            $this->depositId
        );

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'status' => true,
            'message' => 'Deposit #'.$this->depositId.' berhasil dibatalkan.',
        ], $response->getData(true));

        $this->assertSame('Canceled', (string) DB::table('deposit')->where('id', $this->depositId)->value('status'));
        $this->assertSame(self::USER_START_BALANCE, $this->userBalance());
        $this->assertSame(0, $this->depositLogCount());

        // Canceled -> Success ditolak 422; saldo tetap dan tanpa log.
        $reject = $controller->updateStatus(
            $this->adminJsonRequest("/admin/deposit/{$this->depositId}/status", ['status' => 'Success']),
            $this->depositId
        );

        $this->assertInstanceOf(JsonResponse::class, $reject);
        $this->assertSame(422, $reject->getStatusCode());
        $this->assertSame([
            'status' => false,
            'message' => 'Deposit #'.$this->depositId.' sudah final (Canceled) dan tidak bisa diubah.',
        ], $reject->getData(true));
        $this->assertSame('Canceled', (string) DB::table('deposit')->where('id', $this->depositId)->value('status'));
        $this->assertSame(self::USER_START_BALANCE, $this->userBalance());
        $this->assertSame(0, $this->depositLogCount());
    }

    public function test_deposit_status_non_json_request_keeps_redirect_and_flash(): void
    {
        $this->actingAs($this->admin, 'admin');

        $response = app(DepositController::class)->updateStatus(
            $this->adminRequest("/admin/deposit/{$this->depositId}/status", ['status' => 'Pending']),
            $this->depositId
        );

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(
            'Deposit #'.$this->depositId.' tetap Pending.',
            $response->getSession()?->get('responseSuccess')
        );
        $this->assertNull($response->getSession()?->get('responseError'));
        $this->assertSame('Pending', (string) DB::table('deposit')->where('id', $this->depositId)->value('status'));
    }

    public function test_force_refill_and_force_cancel_use_manual_provider_without_http(): void
    {
        $this->actingAs($this->admin, 'admin');
        Http::fake();

        $controller = app(OrderController::class);

        $this->assertSame(0, (int) DB::table('refill_list')->where('order_id', $this->orderId)->count());
        $this->assertSame(0, (int) DB::table('cancel_list')->where('order_id', $this->orderId)->count());

        // next_refill disposable diset jauh di masa depan: force_* admin ala CI
        // memang tidak punya gerbang waktu, jadi tetap harus berhasil (bypass).
        $refillResponse = $controller->forceRefill(
            $this->adminRequest("/admin/order/{$this->orderId}/force-refill"),
            $this->orderId
        );

        $this->assertInstanceOf(RedirectResponse::class, $refillResponse);
        $this->assertSame(
            'Force refill berhasil diproses.',
            $refillResponse->getSession()?->get('responseSuccess')
        );
        $this->assertNull($refillResponse->getSession()?->get('responseError'));

        $refill = DB::table('refill_list')->where('order_id', $this->orderId)->first();
        $this->assertNotNull($refill, 'Force refill harus membuat baris refill_list.');
        $this->assertSame($this->userId, (int) $refill->user_id);
        $this->assertSame($this->manualApiId, (int) $refill->api_id);
        $this->assertSame('0', (string) $refill->api_refill_id);
        $this->assertSame('0', (string) $refill->api_log_refill);

        if (Schema::hasColumn('refill_list', 'status')) {
            $this->assertSame('Pending', (string) $refill->status);
        }

        $this->assertNextAdvancedToTomorrow('next_refill');

        // Force cancel hanya untuk status non-final: order terpisah Pending.
        $cancelOrderId = $this->makeForceOrder(
            $this->manualApiId,
            'Pending',
            'zz-b7b-manual-cancel-'.Str::lower(Str::random(6)),
            [
                'next_refill' => now()->addDays(30)->toDateTimeString(),
                'next_cancel' => now()->addDays(30)->toDateTimeString(),
            ]
        );

        $cancelResponse = $controller->forceCancel(
            $this->adminRequest("/admin/order/{$cancelOrderId}/force-cancel"),
            $cancelOrderId
        );

        $this->assertInstanceOf(RedirectResponse::class, $cancelResponse);
        $this->assertSame(
            'Force cancel berhasil diproses.',
            $cancelResponse->getSession()?->get('responseSuccess')
        );
        $this->assertNull($cancelResponse->getSession()?->get('responseError'));

        $cancel = DB::table('cancel_list')->where('order_id', $cancelOrderId)->first();
        $this->assertNotNull($cancel, 'Force cancel harus membuat baris cancel_list.');
        $this->assertSame($this->userId, (int) $cancel->user_id);
        $this->assertSame($this->manualApiId, (int) $cancel->api_id);
        $this->assertSame('0', (string) $cancel->api_cancel_id);
        $this->assertSame('0', (string) $cancel->api_log_cancel);
        $this->assertFalse(Schema::hasColumn('cancel_list', 'status'), 'cancel_list memang tanpa kolom status di skema.');

        $this->assertNextAdvancedToTomorrow('next_cancel', $cancelOrderId);

        // Provider manual: nol HTTP.
        Http::assertNothingSent();
    }

    public function test_force_refill_and_force_cancel_call_non_manual_provider_for_eligible_statuses(): void
    {
        $this->actingAs($this->admin, 'admin');

        $apiId = $this->createApiFixture(manual: false);
        $providerApiKey = (string) DB::table('api')->where('id', $apiId)->value('api_key');

        $sent = [];
        $providerSequence = 0;
        $expectedRefillIds = [];
        $expectedCancelIds = [];
        $expectedRefillBodies = [];
        $expectedCancelBodies = [];

        Http::fake(function ($request) use (
            &$sent,
            &$providerSequence,
            &$expectedRefillIds,
            &$expectedCancelIds,
            &$expectedRefillBodies,
            &$expectedCancelBodies
        ) {
            $url = (string) $request->url();
            $providerSequence++;

            $sent[] = [
                'url' => $url,
                'method' => $request->method(),
                'is_form' => $request->isForm(),
                'data' => $request->data(),
            ];

            if (str_contains($url, '/refill')) {
                $id = 'zz-b7b-ref-'.$providerSequence;
                $body = json_encode(['refill' => $id, 'padding' => str_repeat('x', 150)]);
                $expectedRefillIds[] = $id;
                $expectedRefillBodies[] = $body;

                return Http::response($body, 200, ['Content-Type' => 'application/json']);
            }

            if (str_contains($url, '/cancel')) {
                $id = 'zz-b7b-can-'.$providerSequence;
                $body = json_encode(['cancel' => $id, 'padding' => str_repeat('x', 150)]);
                $expectedCancelIds[] = $id;
                $expectedCancelBodies[] = $body;

                return Http::response($body, 200, ['Content-Type' => 'application/json']);
            }

            return Http::response(['error' => 'unexpected endpoint'], 404);
        });

        $controller = app(OrderController::class);

        // Force refill hanya sukses untuk Success/Completed; next_refill +30
        // hari tetap diabaikan (force hanya bypass gerbang waktu).
        $refillStatuses = ['Success', 'Completed'];

        foreach ($refillStatuses as $status) {
            $apiOrderId = 'zz-b7b-poid-'.Str::lower($status).'-'.Str::lower(Str::random(6));
            $orderId = $this->makeForceOrder($apiId, $status, $apiOrderId);

            $refillResponse = $controller->forceRefill(
                $this->adminRequest("/admin/order/{$orderId}/force-refill"),
                $orderId
            );

            $this->assertInstanceOf(RedirectResponse::class, $refillResponse);
            $this->assertSame(
                'Force refill berhasil diproses.',
                $refillResponse->getSession()?->get('responseSuccess'),
                "Force refill flash mismatch for status {$status}."
            );
            $this->assertNull($refillResponse->getSession()?->get('responseError'));

            $refillSent = $sent[array_key_last($sent)];
            $this->assertSame(self::REFILL_END_POINT, $refillSent['url']);
            $this->assertSame('POST', $refillSent['method']);
            $this->assertTrue($refillSent['is_form'], 'Provider request harus form-urlencoded.');
            $this->assertSame($apiOrderId, $refillSent['data']['order_id'] ?? null);
            $this->assertSame($providerApiKey, $refillSent['data']['api_key'] ?? null);

            $refill = DB::table('refill_list')->where('order_id', $orderId)->first();
            $this->assertNotNull($refill, "Force refill harus membuat refill_list untuk status {$status}.");
            $this->assertSame($this->userId, (int) $refill->user_id);
            $this->assertSame($apiId, (int) $refill->api_id);
            $this->assertSame(end($expectedRefillIds), (string) $refill->api_refill_id);
            $this->assertSame(
                mb_substr(end($expectedRefillBodies), 0, 100),
                (string) $refill->api_log_refill
            );

            if (Schema::hasColumn('refill_list', 'status')) {
                $this->assertSame('Pending', (string) $refill->status);
            }

            $this->assertNextAdvancedToTomorrow('next_refill', $orderId);
        }

        // Force cancel sukses untuk status non-final (next_cancel +30 hari
        // tetap dipanggil provider HTTP dan dimajukan).
        $cancelStatuses = ['Pending', 'Processing', 'In progress'];

        foreach ($cancelStatuses as $status) {
            $apiOrderId = 'zz-b7b-poid-can-'.Str::lower(str_replace(' ', '-', $status)).'-'.Str::lower(Str::random(6));
            $orderId = $this->makeForceOrder($apiId, $status, $apiOrderId);

            $cancelResponse = $controller->forceCancel(
                $this->adminRequest("/admin/order/{$orderId}/force-cancel"),
                $orderId
            );

            $this->assertInstanceOf(RedirectResponse::class, $cancelResponse);
            $this->assertSame(
                'Force cancel berhasil diproses.',
                $cancelResponse->getSession()?->get('responseSuccess'),
                "Force cancel flash mismatch for status {$status}."
            );
            $this->assertNull($cancelResponse->getSession()?->get('responseError'));

            $cancelSent = $sent[array_key_last($sent)];
            $this->assertSame(self::CANCEL_END_POINT, $cancelSent['url']);
            $this->assertSame('POST', $cancelSent['method']);
            $this->assertTrue($cancelSent['is_form'], 'Provider request harus form-urlencoded.');
            $this->assertSame($apiOrderId, $cancelSent['data']['order_id'] ?? null);
            $this->assertSame($providerApiKey, $cancelSent['data']['api_key'] ?? null);

            $cancel = DB::table('cancel_list')->where('order_id', $orderId)->first();
            $this->assertNotNull($cancel, "Force cancel harus membuat cancel_list untuk status {$status}.");
            $this->assertSame($this->userId, (int) $cancel->user_id);
            $this->assertSame($apiId, (int) $cancel->api_id);
            $this->assertSame(end($expectedCancelIds), (string) $cancel->api_cancel_id);
            $this->assertSame(
                mb_substr(end($expectedCancelBodies), 0, 100),
                (string) $cancel->api_log_cancel
            );

            $this->assertNextAdvancedToTomorrow('next_cancel', $orderId);
        }

        $expectedRequests = count($refillStatuses) + count($cancelStatuses);
        $this->assertSame($expectedRequests, count($sent));
        Http::assertSentCount($expectedRequests);
    }

    public function test_force_refill_and_force_cancel_reject_ineligible_status_and_refunded_without_http(): void
    {
        $this->actingAs($this->admin, 'admin');
        Http::fake();

        $apiId = $this->createApiFixture(manual: false);
        $controller = app(OrderController::class);

        $refillCases = [
            ['status' => 'Error', 'is_refund' => 0],
            ['status' => 'Partial', 'is_refund' => 0],
            ['status' => 'Pending', 'is_refund' => 0],
            ['status' => 'Canceled', 'is_refund' => 0],
            ['status' => 'Success', 'is_refund' => 1],
            ['status' => 'Completed', 'is_refund' => 1],
        ];

        foreach ($refillCases as $index => $case) {
            $beforeNext = '2030-01-03 00:00:00';
            $orderId = $this->makeForceOrder(
                $apiId,
                $case['status'],
                'zz-b7b-rej-ref-'.$index.'-'.Str::lower(Str::random(6)),
                [
                    'is_refund' => $case['is_refund'],
                    'next_refill' => $beforeNext,
                ]
            );

            $response = $controller->forceRefill(
                $this->adminRequest("/admin/order/{$orderId}/force-refill"),
                $orderId
            );

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertSame(
                'Force refill gagal diproses.',
                $response->getSession()?->get('responseError'),
                "Force refill harus ditolak untuk status {$case['status']} is_refund={$case['is_refund']}."
            );
            $this->assertNull($response->getSession()?->get('responseSuccess'));
            $this->assertSame(0, (int) DB::table('refill_list')->where('order_id', $orderId)->count());
            $this->assertSame(
                $beforeNext,
                (string) DB::table('order_list')->where('id', $orderId)->value('next_refill')
            );
        }

        $cancelCases = [
            ['status' => 'Success', 'is_refund' => 0],
            ['status' => 'Completed', 'is_refund' => 0],
            ['status' => 'Error', 'is_refund' => 0],
            ['status' => 'Partial', 'is_refund' => 0],
            ['status' => 'Canceled', 'is_refund' => 0],
            ['status' => 'Cancelled', 'is_refund' => 0],
            ['status' => 'Pending', 'is_refund' => 1],
        ];

        foreach ($cancelCases as $index => $case) {
            $beforeNext = '2030-01-04 00:00:00';
            $orderId = $this->makeForceOrder(
                $apiId,
                $case['status'],
                'zz-b7b-rej-can-'.$index.'-'.Str::lower(Str::random(6)),
                [
                    'is_refund' => $case['is_refund'],
                    'next_cancel' => $beforeNext,
                ]
            );

            $response = $controller->forceCancel(
                $this->adminRequest("/admin/order/{$orderId}/force-cancel"),
                $orderId
            );

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertSame(
                'Force cancel gagal diproses.',
                $response->getSession()?->get('responseError'),
                "Force cancel harus ditolak untuk status {$case['status']} is_refund={$case['is_refund']}."
            );
            $this->assertNull($response->getSession()?->get('responseSuccess'));
            $this->assertSame(0, (int) DB::table('cancel_list')->where('order_id', $orderId)->count());
            $this->assertSame(
                $beforeNext,
                (string) DB::table('order_list')->where('id', $orderId)->value('next_cancel')
            );
        }

        Http::assertNothingSent();
    }

    public function test_force_refill_and_force_cancel_rollback_and_flash_error_when_provider_fails(): void
    {
        $this->actingAs($this->admin, 'admin');

        $apiId = $this->createApiFixture(manual: false);
        $originalNextRefill = '2030-01-01 00:00:00';
        $originalNextCancel = '2030-01-02 00:00:00';

        $orderId = $this->makeForceOrder($apiId, 'Success', 'zz-b7b-fail-ref-'.Str::lower(Str::random(8)), [
            'next_refill' => $originalNextRefill,
        ]);
        $cancelOrderId = $this->makeForceOrder($apiId, 'Pending', 'zz-b7b-fail-can-'.Str::lower(Str::random(8)), [
            'next_cancel' => $originalNextCancel,
        ]);

        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, '/refill')) {
                return Http::response('provider down', 500);
            }

            if (str_contains($url, '/cancel')) {
                // JSON valid tanpa key id provider -> harus dianggap gagal.
                return Http::response(json_encode(['message' => 'no id returned']), 200, [
                    'Content-Type' => 'application/json',
                ]);
            }

            return Http::response(['error' => 'unexpected endpoint'], 404);
        });

        $controller = app(OrderController::class);

        $refillResponse = $controller->forceRefill(
            $this->adminRequest("/admin/order/{$orderId}/force-refill"),
            $orderId
        );

        $this->assertInstanceOf(RedirectResponse::class, $refillResponse);
        $this->assertSame(
            'Force refill gagal diproses.',
            $refillResponse->getSession()?->get('responseError')
        );
        $this->assertNull($refillResponse->getSession()?->get('responseSuccess'));
        $this->assertSame(0, (int) DB::table('refill_list')->where('order_id', $orderId)->count());
        $this->assertSame(
            $originalNextRefill,
            (string) DB::table('order_list')->where('id', $orderId)->value('next_refill'),
            'Provider gagal: next_refill harus di-rollback.'
        );

        $cancelResponse = $controller->forceCancel(
            $this->adminRequest("/admin/order/{$cancelOrderId}/force-cancel"),
            $cancelOrderId
        );

        $this->assertInstanceOf(RedirectResponse::class, $cancelResponse);
        $this->assertSame(
            'Force cancel gagal diproses.',
            $cancelResponse->getSession()?->get('responseError')
        );
        $this->assertNull($cancelResponse->getSession()?->get('responseSuccess'));
        $this->assertSame(0, (int) DB::table('cancel_list')->where('order_id', $cancelOrderId)->count());
        $this->assertSame(
            $originalNextCancel,
            (string) DB::table('order_list')->where('id', $cancelOrderId)->value('next_cancel'),
            'Provider gagal: next_cancel harus di-rollback.'
        );
        $this->assertSame(
            $originalNextRefill,
            (string) DB::table('order_list')->where('id', $orderId)->value('next_refill')
        );

        Http::assertSentCount(2);
    }

    public function test_force_cancel_strips_four_byte_emoji_from_cancel_list(): void
    {
        $this->actingAs($this->admin, 'admin');
        Http::fake();

        // Mojibake UTF-8 yang dibaca sebagai Windows-1252: setelah repairName()
        // menjadi emoji 4-byte (🚀) yang ditolak kolom utf8mb3 cancel_list.
        $serviceMojibake = mb_convert_encoding('ZZ Batch7b 🚀 Service', 'UTF-8', 'Windows-1252');
        $targetMojibake = mb_convert_encoding('https://example.test/zz-batch7b-🚀-target', 'UTF-8', 'Windows-1252');

        DB::table('order_list')->where('id', $this->orderId)->update([
            'status' => 'Pending',
            'service' => $serviceMojibake,
            'target' => $targetMojibake,
        ]);

        $order = OrderList::query()->findOrFail($this->orderId);
        $this->assertStringContainsString('🚀', (string) $order->service, 'Accessor harus memulihkan emoji dari mojibake.');

        app(OrderController::class)->forceCancel(
            $this->adminRequest("/admin/order/{$this->orderId}/force-cancel"),
            $this->orderId
        );

        $cancel = DB::table('cancel_list')->where('order_id', $this->orderId)->first();
        $this->assertNotNull($cancel, 'Force cancel harus membuat baris cancel_list walau ada emoji 4-byte.');

        foreach (['service', 'target', 'api_cancel_id', 'api_log_cancel'] as $column) {
            $raw = (string) $cancel->{$column};
            $this->assertTrue(mb_check_encoding($raw, 'UTF-8'), "cancel_list.{$column} harus UTF-8 valid.");
            $this->assertSame(
                0,
                preg_match('/[\x{10000}-\x{10FFFF}]/u', $raw),
                "cancel_list.{$column} tidak boleh mengandung code point > U+FFFF."
            );
        }

        $this->assertStringContainsString('ZZ Batch7b', (string) $cancel->service);
        $this->assertStringContainsString('Service', (string) $cancel->service);
        $this->assertStringContainsString('zz-batch7b', (string) $cancel->target);
        $this->assertSame('0', (string) $cancel->api_cancel_id);
        $this->assertSame('0', (string) $cancel->api_log_cancel);
        $this->assertNextAdvancedToTomorrow('next_cancel');
        Http::assertNothingSent();
    }

    public function test_ticket_admin_reply_sets_responded_status_and_saves_reply(): void
    {
        $this->actingAs($this->admin, 'admin');

        $this->assertSame('User Reply', (string) DB::table('ticket')->where('id', $this->ticketId)->value('status'));

        app(TicketController::class)->reply(
            $this->adminRequest("/admin/ticket/{$this->ticketId}/reply", ['message' => 'Halo <b>zz</b> balasan admin batch7b.']),
            $this->ticketId
        );

        $reply = DB::table('ticket_reply')
            ->where('ticket_id', $this->ticketId)
            ->where('sender', 'admin')
            ->latest('id')
            ->first();

        $this->assertNotNull($reply, 'Balasan admin harus tersimpan di ticket_reply.');
        $this->assertSame('Halo zz balasan admin batch7b.', (string) $reply->msg);

        $ticket = DB::table('ticket')->where('id', $this->ticketId)->first();
        $this->assertSame('Responded', (string) $ticket->status);
        $this->assertSame(0, (int) $ticket->is_read_user);
        $this->assertSame(1, (int) $ticket->is_read_admin);
    }

    public function test_deposit_method_toggle_status_flips_disposable_method(): void
    {
        $this->actingAs($this->admin, 'admin');

        $controller = app(DepositMethodController::class);

        $this->assertSame(1, (int) DB::table('deposit_method')->where('id', $this->methodId)->value('status'));

        $controller->toggleStatus($this->adminRequest("/admin/deposit-method/{$this->methodId}/toggle-status"), $this->methodId);
        $this->assertSame(0, (int) DB::table('deposit_method')->where('id', $this->methodId)->value('status'));

        $controller->toggleStatus($this->adminRequest("/admin/deposit-method/{$this->methodId}/toggle-status"), $this->methodId);
        $this->assertSame(1, (int) DB::table('deposit_method')->where('id', $this->methodId)->value('status'));

        // Semantik eksplisit ala CI status(): status 0/1 langsung dipakai.
        $controller->toggleStatus(
            $this->adminRequest("/admin/deposit-method/{$this->methodId}/toggle-status", ['status' => '0']),
            $this->methodId
        );
        $this->assertSame(0, (int) DB::table('deposit_method')->where('id', $this->methodId)->value('status'));
    }

    public function test_balance_log_index_filters_by_disposable_user(): void
    {
        $this->actingAs($this->admin, 'admin');

        $logId = (int) DB::table('log_balance_usage')->insertGetId([
            'user_id' => $this->userId,
            'type' => 'plus',
            'category' => 'zz_batch7b',
            'amount' => 123.0,
            'beginning_balance' => self::USER_START_BALANCE,
            'last_balance' => self::USER_START_BALANCE + 123.0,
            'description' => 'ZZ Batch7b disposable log.',
            'created_at' => now()->toDateTimeString(),
        ]);

        $request = Request::create('/admin/balance-log', 'GET', ['user_id' => (string) $this->userId], [], [], ['HTTP_X_INERTIA' => 'true']);
        $payload = app(LogBalanceUsageController::class)->index($request)->toResponse($request)->getData(true);

        $this->assertSame('admin/balance-logs/Index', $payload['component'] ?? null);
        $ids = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $payload['props']['logs']['data'] ?? []);
        $this->assertContains($logId, $ids);
    }

    private function adminRequest(string $uri, array $params = [], string $method = 'POST'): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->setUserResolver(fn ($guard = null) => $this->admin);

        return $request;
    }

    private function adminJsonRequest(string $uri, array $params = [], string $method = 'POST'): Request
    {
        $request = Request::create($uri, $method, $params, [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);
        $request->setUserResolver(fn ($guard = null) => $this->admin);

        return $request;
    }

    private function userBalance(): float
    {
        return (float) DB::table('user')->where('id', $this->userId)->value('balance');
    }

    private function depositLogCount(): int
    {
        return (int) DB::table('log_balance_usage')
            ->where('user_id', $this->userId)
            ->where('category', 'deposit')
            ->count();
    }

    private function assertNextAdvancedToTomorrow(string $column, ?int $orderId = null): void
    {
        $orderId ??= $this->orderId;
        $next = DB::table('order_list')->where('id', $orderId)->value($column);
        $this->assertNotNull($next, "order_list.{$column} harus terisi setelah force_*.");

        $timestamp = strtotime((string) $next);
        $this->assertNotFalse($timestamp);
        // Maju +1 hari dari sekarang (bypass): bukan nilai disposable +30 hari.
        $this->assertGreaterThan(now()->timestamp, $timestamp);
        $this->assertLessThanOrEqual(now()->addDays(2)->timestamp, $timestamp);
    }

    private function makeDisposableRows(): void
    {
        $now = now()->toDateTimeString();

        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Batch7b Test',
            'level' => 'owner',
        ]);
        $this->admin = Admin::query()->where('username', self::ADMIN_USERNAME)->first();
        $this->assertNotNull($this->admin, 'Disposable admin harus terbentuk.');

        $this->userId = (int) DB::table('user')->insertGetId([
            'username' => self::USER_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Batch7b User',
            'email' => self::USER_USERNAME.'@test.local',
            'balance' => self::USER_START_BALANCE,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->methodId = (int) DB::table('deposit_method')->insertGetId([
            'name' => self::METHOD_NAME,
            'type' => 'manual',
            'category' => 'bank',
            'rate' => 1.0,
            'description' => 'ZZ Batch7b disposable method.',
            'min_deposit' => 10000.0,
            'payment_gateway' => null,
            'payment_gateway_code' => null,
            'status' => 1,
            'image' => null,
        ]);

        $this->depositReference = 'ZZ-BATCH7B-'.Str::upper(Str::random(20));

        $this->depositId = (int) DB::table('deposit')->insertGetId([
            'user_id' => $this->userId,
            'deposit_method_id' => $this->methodId,
            'amount' => 10000.0,
            'balance' => self::DEPOSIT_BALANCE,
            'status' => 'Pending',
            'phone_number' => '080000000000',
            'reference' => $this->depositReference,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->manualApiId = $this->createApiFixture(manual: true);

        $this->orderId = (int) DB::table('order_list')->insertGetId([
            'user_id' => $this->userId,
            'service_id' => null,
            'service' => 'ZZ Batch7b Service',
            'target' => 'https://example.test/zz-batch7b-target',
            'quantity' => 100,
            'price' => 5000.0,
            'profit' => 0.0,
            'status' => 'Success',
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0.0,
            'api_id' => $this->manualApiId,
            'next_refill' => now()->addDays(30)->toDateTimeString(),
            'next_cancel' => now()->addDays(30)->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->ticketId = (int) DB::table('ticket')->insertGetId([
            'user_id' => $this->userId,
            'type' => 'order',
            'subject' => 'ZZ Batch7b disposable ticket',
            'status' => 'User Reply',
            'is_read_admin' => 0,
            'is_read_user' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function cleanupDisposableRows(): void
    {
        $userIds = DB::table('user')->where('username', self::USER_USERNAME)->pluck('id')->all();
        $methodIds = DB::table('deposit_method')->where('name', self::METHOD_NAME)->pluck('id')->all();

        if ($userIds !== []) {
            $ticketIds = DB::table('ticket')->whereIn('user_id', $userIds)->pluck('id')->all();

            if ($ticketIds !== []) {
                DB::table('ticket_reply')->whereIn('ticket_id', $ticketIds)->delete();
            }

            DB::table('ticket')->whereIn('user_id', $userIds)->delete();
            DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
            DB::table('cancel_list')->whereIn('user_id', $userIds)->delete();
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        if ($methodIds !== []) {
            DB::table('deposit_methode_param')->whereIn('methode_id', $methodIds)->delete();
            DB::table('deposit')->whereIn('deposit_method_id', $methodIds)->delete();
            DB::table('deposit_method')->whereIn('id', $methodIds)->delete();
        }

        if ($this->depositReference !== '') {
            DB::table('deposit')->where('reference', $this->depositReference)->delete();
        }

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();

        $apiIds = DB::table('api')
            ->where('name', 'like', self::API_NAME_PREFIX.'%')
            ->pluck('id')
            ->all();

        if ($apiIds !== []) {
            DB::table('api_request_param')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_cancel')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_refill')->whereIn('api_id', $apiIds)->delete();
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }
    }

    private function createApiFixture(bool $manual): int
    {
        $apiId = (int) DB::table('api')->insertGetId([
            'name' => self::API_NAME_PREFIX.($manual ? 'manual_' : 'remote_').Str::lower(Str::random(8)),
            'api_id' => 'zz-b7b-api-'.Str::lower(Str::random(8)),
            'api_key' => 'zz-b7b-key-'.Str::lower(Str::random(8)),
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
            DB::table('api_request_param')->insert([
                'param_key' => 'api_key',
                'param_value' => '@@provider_default:api_key@@',
                'param_type' => 'custom',
                'api_type' => $type,
                'api_id' => $apiId,
            ]);
        }

        return $apiId;
    }

    private function makeForceOrder(int $apiId, string $status, string $apiOrderId, array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return (int) DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $this->userId,
            'service_id' => null,
            'service' => 'ZZ Batch7b Service',
            'target' => 'https://example.test/zz-batch7b-target',
            'quantity' => 100,
            'price' => 5000.0,
            'profit' => 0.0,
            'status' => $status,
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0.0,
            'api_id' => $apiId,
            'api_order_id' => $apiOrderId,
            'next_refill' => now()->addDays(30)->toDateTimeString(),
            'next_cancel' => now()->addDays(30)->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }
}
