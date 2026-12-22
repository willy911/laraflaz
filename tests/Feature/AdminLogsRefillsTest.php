<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\LogBankMutationController;
use App\Http\Controllers\Admin\LogLoginAdminController;
use App\Http\Controllers\Admin\LogLoginUserController;
use App\Http\Controllers\Admin\LogRegisterUserController;
use App\Http\Controllers\Admin\LogSmsController;
use App\Http\Controllers\Admin\ReferralController;
use App\Http\Controllers\Admin\RefillController;
use App\Http\Controllers\Admin\RequestUserController;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Uji modul admin logs/refill/referral/request dengan panggilan controller
 * langsung. WAJIB DB_DATABASE=fp_test_dev — test hanya membuat baris
 * disposable berprefix `zz_`/`ZZ-LOGS` dan selalu membersihkannya di
 * tearDown, termasuk saat test gagal.
 */
class AdminLogsRefillsTest extends TestCase
{
    private const ADMIN_USERNAME = 'zz_admin_logs';

    private const USERNAME = 'zz_admin_logs_user';

    private const REFERRED_USERNAME = 'zz_admin_logs_ref';

    private const BANK_TRANSACTION_ID = 'ZZ-LOGS-BANK-001';

    private const SMS_ID = 'zz-logs-sms-1';

    private const SMS_PHONE = '081234567890';

    private const SMS_OTP = '123456';

    private ?Admin $admin = null;

    private int $userId = 0;

    private int $referredUserId = 0;

    private int $orderId = 0;

    private int $bankLogId = 0;

    private int $loginAdminLogId = 0;

    private int $loginUserLogId = 0;

    private int $registerLogId = 0;

    private int $smsLogId = 0;

    private int $refillId = 0;

    private int $refillDestroyId = 0;

    private int $referralId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin logs/refills tests require DB_DATABASE=fp_test_dev.');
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

    public function test_all_log_indexes_render_their_components(): void
    {
        $this->actingAs($this->admin, 'admin');

        // Mutasi bank: cari lewat transaction_id disposable.
        $request = $this->inertiaGet('/admin/bank-mutation', ['search' => self::BANK_TRANSACTION_ID]);
        $payload = app(LogBankMutationController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/bank-mutations/Index', $payload['component'] ?? null);
        $this->assertIsArray($payload['props']['logs'] ?? null);
        $this->assertContains($this->bankLogId, $this->rowIds($payload, 'logs'));

        // Login admin: cari lewat username admin disposable.
        $request = $this->inertiaGet('/admin/login-admin-log', ['search' => self::ADMIN_USERNAME]);
        $payload = app(LogLoginAdminController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/login-admin-logs/Index', $payload['component'] ?? null);
        $this->assertIsArray($payload['props']['logs'] ?? null);
        $this->assertContains($this->loginAdminLogId, $this->rowIds($payload, 'logs'));

        // Login user: filter user_id disposable.
        $request = $this->inertiaGet('/admin/login-user-log', ['user_id' => (string) $this->userId]);
        $payload = app(LogLoginUserController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/login-user-logs/Index', $payload['component'] ?? null);
        $this->assertIsArray($payload['props']['logs'] ?? null);
        $this->assertContains($this->loginUserLogId, $this->rowIds($payload, 'logs'));

        // Register user: filter user_id disposable.
        $request = $this->inertiaGet('/admin/register-log', ['user_id' => (string) $this->userId]);
        $payload = app(LogRegisterUserController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/register-logs/Index', $payload['component'] ?? null);
        $this->assertIsArray($payload['props']['logs'] ?? null);
        $this->assertContains($this->registerLogId, $this->rowIds($payload, 'logs'));

        // SMS: filter operator disposable + verifikasi masking server-side.
        $request = $this->inertiaGet('/admin/sms-log', ['operator' => 'ZZOP']);
        $payload = app(LogSmsController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/sms-logs/Index', $payload['component'] ?? null);
        $this->assertIsArray($payload['props']['logs'] ?? null);
        $this->assertContains($this->smsLogId, $this->rowIds($payload, 'logs'));

        $encoded = (string) json_encode($payload);
        $this->assertStringNotContainsString(self::SMS_OTP, $encoded, 'OTP pada log_sms tidak boleh bocor ke props.');
        $this->assertStringNotContainsString(self::SMS_PHONE, $encoded, 'Nomor telepon penuh tidak boleh bocor ke props.');
        $this->assertStringNotContainsString(self::SMS_ID, $encoded, 'sms_id tidak boleh dikirim ke props.');

        $smsRow = $payload['props']['logs']['data'][0] ?? [];
        $this->assertArrayNotHasKey('phone_number', $smsRow);
        $this->assertArrayNotHasKey('sms_id', $smsRow);
        $this->assertNotSame(self::SMS_OTP, (string) ($smsRow['code'] ?? ''));
    }

    public function test_refill_update_status_changes_refill_only_not_order(): void
    {
        $this->actingAs($this->admin, 'admin');

        $orderBefore = DB::table('order_list')->where('id', $this->orderId)->first();
        $this->assertNotNull($orderBefore);
        $this->assertSame('Pending', (string) DB::table('refill_list')->where('id', $this->refillId)->value('status'));

        // Status di luar daftar persis CI ditolak validasi, baris tak berubah.
        try {
            app(RefillController::class)->updateStatus(
                $this->adminRequest("/admin/refill/{$this->refillId}/status", ['status' => 'BukanStatus']),
                $this->refillId
            );
            $this->fail('Status tidak valid harus melempar ValidationException.');
        } catch (ValidationException) {
            // Diharapkan: 'BukanStatus' tidak ada di daftar CI.
        }
        $this->assertSame('Pending', (string) DB::table('refill_list')->where('id', $this->refillId)->value('status'));

        // 'Partial' valid menurut CI Refill::status() walau tidak ada di peta
        // tombol index CI.
        app(RefillController::class)->updateStatus(
            $this->adminRequest("/admin/refill/{$this->refillId}/status", ['status' => 'Partial']),
            $this->refillId
        );

        $this->assertSame('Partial', (string) DB::table('refill_list')->where('id', $this->refillId)->value('status'));

        // CI status() tidak menyentuh order_list sama sekali.
        $orderAfter = DB::table('order_list')->where('id', $this->orderId)->first();
        $this->assertSame((string) $orderBefore->status, (string) $orderAfter->status);
        $this->assertSame((string) $orderBefore->updated_at, (string) $orderAfter->updated_at);

        // show() (CI detail) me-render komponen detail dengan relasi aman.
        $request = $this->inertiaGet("/admin/refill/{$this->refillId}");
        $payload = app(RefillController::class)->show($request, $this->refillId)->toResponse($request)->getData(true);
        $this->assertSame('admin/refills/Show', $payload['component'] ?? null);
        $this->assertSame($this->refillId, (int) ($payload['props']['refill']['id'] ?? 0));
        $this->assertSame(self::USERNAME, (string) ($payload['props']['refill']['username'] ?? ''));

        // filter() CI: user yang ada diteruskan sebagai query filter index.
        $response = app(RefillController::class)->filter(
            $this->adminRequest('/admin/refill/filter', ['user_id' => (string) $this->userId])
        );
        $this->assertStringContainsString('user_id='.$this->userId, (string) $response->getTargetUrl());
    }

    public function test_refill_destroy_deletes_disposable_row(): void
    {
        $this->actingAs($this->admin, 'admin');

        $this->assertSame(1, (int) DB::table('refill_list')->where('id', $this->refillDestroyId)->count());

        app(RefillController::class)->destroy(
            $this->adminRequest("/admin/refill/{$this->refillDestroyId}", [], 'DELETE'),
            $this->refillDestroyId
        );

        $this->assertSame(0, (int) DB::table('refill_list')->where('id', $this->refillDestroyId)->count());
    }

    public function test_refill_index_search_matches_refill_id_and_order_id(): void
    {
        $this->actingAs($this->admin, 'admin');

        // Cari berdasarkan ID refill disposable.
        $request = $this->inertiaGet('/admin/refill', ['search' => (string) $this->refillId]);
        $payload = app(RefillController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/refills/Index', $payload['component'] ?? null);
        $this->assertSame((string) $this->refillId, (string) ($payload['props']['filters']['search'] ?? ''));

        $rows = $payload['props']['refills']['data'] ?? [];
        $this->assertContains($this->refillId, $this->rowIds($payload, 'refills'));
        $row = collect($rows)->firstWhere('id', $this->refillId);
        $this->assertNotNull($row, 'Baris refill harus ditemukan lewat pencarian ID refill.');
        $this->assertSame($this->orderId, (int) ($row['order_id'] ?? 0));

        // Cari berdasarkan ID order disposable: kedua refill milik order itu ikut.
        $request = $this->inertiaGet('/admin/refill', ['search' => (string) $this->orderId]);
        $payload = app(RefillController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/refills/Index', $payload['component'] ?? null);
        $this->assertContains($this->refillId, $this->rowIds($payload, 'refills'));
        $this->assertContains($this->refillDestroyId, $this->rowIds($payload, 'refills'));

        // Dukungan awalan '#': "#123" tetap mencocokkan numeric id/order_id.
        $request = $this->inertiaGet('/admin/refill', ['search' => '#'.$this->refillId]);
        $payload = app(RefillController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/refills/Index', $payload['component'] ?? null);
        $this->assertContains($this->refillId, $this->rowIds($payload, 'refills'));

        $request = $this->inertiaGet('/admin/refill', ['search' => '#'.$this->orderId]);
        $payload = app(RefillController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertContains($this->refillId, $this->rowIds($payload, 'refills'));
        $this->assertContains($this->refillDestroyId, $this->rowIds($payload, 'refills'));
    }

    public function test_refill_index_rows_whitelist_and_fallback(): void
    {
        $this->actingAs($this->admin, 'admin');

        $request = $this->inertiaGet('/admin/refill', ['rows' => '10']);
        $payload = app(RefillController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/refills/Index', $payload['component'] ?? null);
        $this->assertSame('10', (string) ($payload['props']['filters']['rows'] ?? ''));
        $this->assertSame(10, (int) ($payload['props']['refills']['per_page'] ?? 0));
        $this->assertSame([10, 15, 25, 50, 100], $payload['props']['rowsOptions'] ?? null);

        // Nilai di luar whitelist fallback ke default 15.
        $request = $this->inertiaGet('/admin/refill', ['rows' => '999']);
        $payload = app(RefillController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('admin/refills/Index', $payload['component'] ?? null);
        $this->assertSame('15', (string) ($payload['props']['filters']['rows'] ?? ''));
        $this->assertSame(15, (int) ($payload['props']['refills']['per_page'] ?? 0));
        $this->assertSame([10, 15, 25, 50, 100], $payload['props']['rowsOptions'] ?? null);

        // Non-numeric juga fallback 15.
        $request = $this->inertiaGet('/admin/refill', ['rows' => 'abc']);
        $payload = app(RefillController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertSame('15', (string) ($payload['props']['filters']['rows'] ?? ''));
        $this->assertSame(15, (int) ($payload['props']['refills']['per_page'] ?? 0));
    }

    public function test_referral_index_renders_disposable_row(): void
    {
        $this->actingAs($this->admin, 'admin');

        $request = $this->inertiaGet('/admin/referral', ['user_id' => (string) $this->userId]);
        $payload = app(ReferralController::class)->index($request)->toResponse($request)->getData(true);

        $this->assertSame('admin/referrals/Index', $payload['component'] ?? null);
        $this->assertIsArray($payload['props']['referrals'] ?? null);
        $this->assertContains($this->referralId, $this->rowIds($payload, 'referrals'));

        $row = $payload['props']['referrals']['data'][0] ?? [];
        $this->assertSame(self::USERNAME, (string) ($row['referrer_username'] ?? ''));
        $this->assertSame(self::REFERRED_USERNAME, (string) ($row['referred_username'] ?? ''));
    }

    public function test_request_user_index_is_read_only_stub_page(): void
    {
        $this->actingAs($this->admin, 'admin');

        $request = $this->inertiaGet('/admin/request-user');
        $payload = app(RequestUserController::class)->index($request)->toResponse($request)->getData(true);

        $this->assertSame('admin/requests/Index', $payload['component'] ?? null);
        $this->assertSame([], $payload['props']['requests'] ?? null);
    }

    private function inertiaGet(string $uri, array $params = []): Request
    {
        return Request::create($uri, 'GET', $params, [], [], ['HTTP_X_INERTIA' => 'true']);
    }

    private function adminRequest(string $uri, array $params = [], string $method = 'POST'): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->setUserResolver(fn ($guard = null) => $this->admin);

        return $request;
    }

    /**
     * @return list<int>
     */
    private function rowIds(array $payload, string $prop): array
    {
        return array_map(
            static fn (array $row): int => (int) ($row['id'] ?? 0),
            $payload['props'][$prop]['data'] ?? []
        );
    }

    private function makeDisposableRows(): void
    {
        $now = now()->toDateTimeString();

        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Logs Test',
            'level' => 'owner',
        ]);
        $this->admin = Admin::query()->where('username', self::ADMIN_USERNAME)->first();
        $this->assertNotNull($this->admin, 'Disposable admin harus terbentuk.');

        $makeUser = function (string $username, string $fullName) use ($now): int {
            return (int) DB::table('user')->insertGetId([
                'username' => $username,
                'password' => Hash::make(Str::random(32)),
                'full_name' => $fullName,
                'email' => $username.'@test.local',
                'balance' => 1000.0,
                'level' => 'Member',
                'status' => 1,
                'api_key' => Str::random(32),
                'whitelist_ip' => '',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        };

        $this->userId = $makeUser(self::USERNAME, 'ZZ Admin Logs User');
        $this->referredUserId = $makeUser(self::REFERRED_USERNAME, 'ZZ Admin Logs Referred');

        $adminId = (int) $this->admin->id;

        $this->loginAdminLogId = (int) DB::table('log_login_admin')->insertGetId([
            'admin_id' => $adminId,
            'ip_address' => '203.0.113.66',
            'user_agent' => 'ZZ AdminLogs UA',
            'created_at' => $now,
        ]);

        $this->loginUserLogId = (int) DB::table('log_login_user')->insertGetId([
            'user_id' => $this->userId,
            'ip_address' => '203.0.113.67',
            'user_agent' => 'ZZ AdminLogs UA',
            'created_at' => $now,
        ]);

        $this->registerLogId = (int) DB::table('log_register_user')->insertGetId([
            'user_id' => $this->userId,
            'ip_address' => '203.0.113.68',
            'user_agent' => 'ZZ AdminLogs UA',
            'created_at' => $now,
        ]);

        $this->bankLogId = (int) DB::table('bank_mutation')->insertGetId([
            'type' => 'bank',
            'name' => 'ZZ Bank',
            'transaction_id' => self::BANK_TRANSACTION_ID,
            'amount' => '123000',
            'description' => 'ZZ disposable bank mutation.',
            'status' => 0,
            'created_at' => $now,
        ]);

        $this->smsLogId = (int) DB::table('log_sms')->insertGetId([
            'code' => self::SMS_OTP,
            'operator' => 'ZZOP',
            'phone_number' => self::SMS_PHONE,
            'msg' => 'Kode OTP anda adalah '.self::SMS_OTP.'. Jangan bagikan.',
            'sms_id' => self::SMS_ID,
            'status' => 0,
        ]);

        $this->orderId = (int) DB::table('order_list')->insertGetId([
            'user_id' => $this->userId,
            'service_id' => null,
            'service' => 'ZZ Logs Service',
            'target' => 'https://example.test/zz-logs-target',
            'quantity' => 100,
            'price' => 5000.0,
            'profit' => 0.0,
            'status' => 'Pending',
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

        $makeRefill = function () use ($now): int {
            return (int) DB::table('refill_list')->insertGetId([
                'api_id' => 0,
                'user_id' => $this->userId,
                'order_id' => $this->orderId,
                'service' => 'ZZ Logs Service',
                'target' => 'https://example.test/zz-logs-target',
                'status' => 'Pending',
                'api_refill_id' => '0',
                'api_log_refill' => '0',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        };

        $this->refillId = $makeRefill();
        $this->refillDestroyId = $makeRefill();

        $this->referralId = (int) DB::table('user_refferal')->insertGetId([
            'user_id' => $this->userId,
            'user_refferal_id' => $this->referredUserId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function cleanupDisposableRows(): void
    {
        $userIds = DB::table('user')
            ->whereIn('username', [self::USERNAME, self::REFERRED_USERNAME])
            ->pluck('id')->all();
        $adminIds = DB::table('admin')
            ->where('username', self::ADMIN_USERNAME)
            ->pluck('id')->all();

        if ($userIds !== []) {
            DB::table('user_refferal')
                ->whereIn('user_id', $userIds)
                ->orWhereIn('user_refferal_id', $userIds)
                ->delete();
            DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
            DB::table('log_login_user')->whereIn('user_id', $userIds)->delete();
            DB::table('log_register_user')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        if ($adminIds !== []) {
            DB::table('log_login_admin')->whereIn('admin_id', $adminIds)->delete();
        }

        DB::table('bank_mutation')->where('transaction_id', self::BANK_TRANSACTION_ID)->delete();
        DB::table('log_sms')->where('sms_id', self::SMS_ID)->delete();
        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
