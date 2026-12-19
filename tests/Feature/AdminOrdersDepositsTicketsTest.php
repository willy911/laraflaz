<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DepositController;
use App\Http\Controllers\Admin\DepositMethodController;
use App\Http\Controllers\Admin\LogBalanceUsageController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\TicketController;
use App\Models\Admin;
use App\Models\OrderList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

    private ?Admin $admin = null;

    private int $userId = 0;

    private int $methodId = 0;

    private int $depositId = 0;

    private string $depositReference = '';

    private int $orderId = 0;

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

    public function test_force_refill_and_force_cancel_create_pending_rows_in_local_mode(): void
    {
        $this->actingAs($this->admin, 'admin');

        $controller = app(OrderController::class);

        $this->assertSame(0, (int) DB::table('refill_list')->where('order_id', $this->orderId)->count());
        $this->assertSame(0, (int) DB::table('cancel_list')->where('order_id', $this->orderId)->count());

        // next_refill disposable diset jauh di masa depan: force_* admin ala CI
        // memang tidak punya gerbang waktu, jadi tetap harus berhasil (bypass).
        $controller->forceRefill($this->adminRequest("/admin/order/{$this->orderId}/force-refill"), $this->orderId);

        $refill = DB::table('refill_list')->where('order_id', $this->orderId)->first();
        $this->assertNotNull($refill, 'Force refill harus membuat baris refill_list.');
        $this->assertSame($this->userId, (int) $refill->user_id);
        $this->assertSame('0', (string) $refill->api_refill_id);

        if (Schema::hasColumn('refill_list', 'status')) {
            $this->assertSame('Pending', (string) $refill->status);
        }

        $this->assertNextAdvancedToTomorrow('next_refill');

        $controller->forceCancel($this->adminRequest("/admin/order/{$this->orderId}/force-cancel"), $this->orderId);

        $cancel = DB::table('cancel_list')->where('order_id', $this->orderId)->first();
        $this->assertNotNull($cancel, 'Force cancel harus membuat baris cancel_list.');
        $this->assertSame($this->userId, (int) $cancel->user_id);
        $this->assertSame('0', (string) $cancel->api_cancel_id);
        $this->assertFalse(Schema::hasColumn('cancel_list', 'status'), 'cancel_list memang tanpa kolom status di skema.');

        $this->assertNextAdvancedToTomorrow('next_cancel');
    }

    public function test_force_cancel_strips_four_byte_emoji_from_cancel_list(): void
    {
        $this->actingAs($this->admin, 'admin');

        // Mojibake UTF-8 yang dibaca sebagai Windows-1252: setelah repairName()
        // menjadi emoji 4-byte (🚀) yang ditolak kolom utf8mb3 cancel_list.
        $serviceMojibake = mb_convert_encoding('ZZ Batch7b 🚀 Service', 'UTF-8', 'Windows-1252');
        $targetMojibake = mb_convert_encoding('https://example.test/zz-batch7b-🚀-target', 'UTF-8', 'Windows-1252');

        DB::table('order_list')->where('id', $this->orderId)->update([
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

    private function assertNextAdvancedToTomorrow(string $column): void
    {
        $next = DB::table('order_list')->where('id', $this->orderId)->value($column);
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
            'api_id' => 0,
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
    }
}
