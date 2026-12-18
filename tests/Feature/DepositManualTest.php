<?php

namespace Tests\Feature;

use App\Http\Controllers\User\DepositManualController;
use App\Models\User;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Uji DepositManualController (status + confirm) langsung tanpa route —
 * wiring route dilakukan mandor.
 *
 * WAJIB DB_DATABASE=fp_test_dev pada proses: test SKIP bila bukan, dan
 * MENGASSERT nama database terpilih sebelum menulis apa pun. Semua data
 * disposable (user zz_deposit_manual*, deposit method, deposit, mutasi,
 * log, referral) dibersihkan di setUp dan tearDown.
 *
 * Catatan perilaku CI: confirm user hanya melayani deposit_method aktif
 * bertipe 'auto' dengan nama GOPAY/OVO/BCA (lihat Deposit::confirm CI).
 * Karena Http eksternal dilarang, bukti mutasi dibaca dari bank_mutation
 * lokal; tanpa mutasi masuk confirm tidak mengkredit (cabang $confirm
 * == false CI). Uji di bawah memakai metode auto bernama BCA (transfer
 * manual) untuk jalur sukses.
 */
class DepositManualTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_deposit_manual_test';

    private const OTHER_USERNAME = 'zz_deposit_manual_other';

    private const METHOD_PREFIX = 'ZZ Deposit Manual Test';

    private const PASSWORD = 'deposit-manual-password';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('DepositManualTest requires process env DB_DATABASE=fp_test_dev.');
        }

        $this->assertSame('fp_test_dev', DB::connection()->getDatabaseName());

        foreach (['deposit', 'user', 'deposit_method', 'bank_mutation', 'log_balance_usage', 'website_config'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('DepositManualTest requires table '.$table.' in fp_test_dev.');
            }
        }

        DepositCompletionService::flushWebsiteConfigCache();
        $this->cleanupDisposableData();
    }

    protected function tearDown(): void
    {
        if (env('DB_DATABASE') === 'fp_test_dev'
            && DB::connection()->getDatabaseName() === 'fp_test_dev') {
            $this->cleanupDisposableData();
        }

        DepositCompletionService::flushWebsiteConfigCache();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // (a) status
    // ------------------------------------------------------------------

    public function test_status_returns_json_for_own_deposit(): void
    {
        $owner = $this->makeUser(self::OWNER_USERNAME, 0.0);
        $methodId = $this->makeMethod();
        $depositId = $this->makeDeposit($owner->id, $methodId, 10000.0, 11000.0);

        $response = $this->controller()->status(
            $this->requestFor($owner, 'GET', '/deposit/'.$depositId.'/status'),
            $depositId
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'status' => 'Pending',
            'status_html' => '<span class="badge rounded-pill bg-warning bg-gradient">PENDING</span>',
        ], $response->getData(true));
    }

    public function test_status_of_other_users_deposit_returns_error_json(): void
    {
        $owner = $this->makeUser(self::OWNER_USERNAME, 0.0);
        $other = $this->makeUser(self::OTHER_USERNAME, 0.0);
        $methodId = $this->makeMethod();
        $depositId = $this->makeDeposit($owner->id, $methodId, 10000.0, 11000.0);

        $response = $this->controller()->status(
            $this->requestFor($other, 'GET', '/deposit/'.$depositId.'/status'),
            $depositId
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['error' => true], $response->getData(true));
    }

    public function test_status_of_missing_deposit_returns_error_json(): void
    {
        $owner = $this->makeUser(self::OWNER_USERNAME, 0.0);

        $response = $this->controller()->status(
            $this->requestFor($owner, 'GET', '/deposit/999999/status'),
            999999
        );

        $this->assertSame(['error' => true], $response->getData(true));
    }

    // ------------------------------------------------------------------
    // (b) confirm
    // ------------------------------------------------------------------

    public function test_confirm_without_matching_mutation_keeps_pending(): void
    {
        $owner = $this->makeUser(self::OWNER_USERNAME, 1000.0);
        $methodId = $this->makeMethod();
        $depositId = $this->makeDeposit($owner->id, $methodId, 12345.0, 13579.5);

        $response = $this->controller()->confirm(
            $this->requestFor($owner, 'POST', '/deposit/'.$depositId.'/confirm', ['password' => self::PASSWORD]),
            $depositId
        );

        $this->assertSame(302, $response->getStatusCode());

        $error = (string) session('responseError');
        $this->assertStringContainsString('ID : '.$depositId, $error);
        $this->assertStringContainsString('Harap transfer sesuai jumlah deposit terlebih dahulu.', $error);

        $this->assertSame('Pending', $this->depositStatus($depositId));
        $this->assertSame(1000.0, $this->userBalance($owner->id));
        $this->assertSame(0, $this->depositLogCount($owner->id));
    }

    public function test_confirm_with_matching_mutation_credits_once_and_is_idempotent(): void
    {
        $owner = $this->makeUser(self::OWNER_USERNAME, 1000.0);
        $methodId = $this->makeMethod();
        $depositId = $this->makeDeposit($owner->id, $methodId, 12345.0, 13579.5);

        $mutationId = $this->makeMutation(12345.0);

        $first = $this->controller()->confirm(
            $this->requestFor($owner, 'POST', '/deposit/'.$depositId.'/confirm', ['password' => self::PASSWORD]),
            $depositId
        );

        $this->assertStringEndsWith('/deposit/history', $first->getTargetUrl());
        $this->assertSame(
            'Konfirmasi deposit berhasil! Deposit #'.$depositId.' sudah Success.',
            session('responseSuccess')
        );

        $this->assertSame('Success', $this->depositStatus($depositId));
        $this->assertEqualsWithDelta(14579.5, $this->userBalance($owner->id), 0.001);
        $this->assertSame(1, $this->depositLogCount($owner->id));

        $mutation = DB::table('bank_mutation')->where('id', $mutationId)->first();
        $this->assertNotNull($mutation);
        $this->assertSame(1, (int) $mutation->status);
        $this->assertSame((string) $depositId, (string) $mutation->transaction_id);

        // Confirm kedua: deposit sudah final -> tidak ada kredit ganda.
        $second = $this->controller()->confirm(
            $this->requestFor($owner, 'POST', '/deposit/'.$depositId.'/confirm', ['password' => self::PASSWORD]),
            $depositId
        );

        $this->assertStringEndsWith('/deposit/'.$depositId.'/invoice', $second->getTargetUrl());

        $this->assertSame('Success', $this->depositStatus($depositId));
        $this->assertEqualsWithDelta(14579.5, $this->userBalance($owner->id), 0.001);
        $this->assertSame(1, $this->depositLogCount($owner->id));
    }

    public function test_confirm_of_other_users_deposit_is_rejected_without_effect(): void
    {
        $owner = $this->makeUser(self::OWNER_USERNAME, 1000.0);
        $other = $this->makeUser(self::OTHER_USERNAME, 500.0);
        $methodId = $this->makeMethod();
        $depositId = $this->makeDeposit($owner->id, $methodId, 12345.0, 13579.5);

        $this->makeMutation(12345.0);

        $response = $this->controller()->confirm(
            $this->requestFor($other, 'POST', '/deposit/'.$depositId.'/confirm', ['password' => self::PASSWORD]),
            $depositId
        );

        $this->assertStringEndsWith('/deposit/history', $response->getTargetUrl());
        $this->assertSame('Deposit tidak ditemukan.', session('responseError'));

        $this->assertSame('Pending', $this->depositStatus($depositId));
        $this->assertSame(1000.0, $this->userBalance($owner->id));
        $this->assertSame(500.0, $this->userBalance($other->id));
        $this->assertSame(0, $this->depositLogCount($owner->id));
        $this->assertSame(1, (int) DB::table('bank_mutation')
            ->where('description', 'zz_deposit_manual_test mutation')
            ->where('status', 0)
            ->count());
    }

    public function test_confirm_direct_method_is_rejected_like_ci_404(): void
    {
        $owner = $this->makeUser(self::OWNER_USERNAME, 1000.0);
        $methodId = $this->makeMethod('direct', 'DIRECT');
        $depositId = $this->makeDeposit($owner->id, $methodId, 12345.0, 12345.0);

        try {
            $this->controller()->confirm(
                $this->requestFor($owner, 'POST', '/deposit/'.$depositId.'/confirm', ['password' => self::PASSWORD]),
                $depositId
            );
            $this->fail('Expected 404 for direct deposit method (CI restricts confirm to type auto).');
        } catch (NotFoundHttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $this->assertSame('Pending', $this->depositStatus($depositId));
        $this->assertSame(1000.0, $this->userBalance($owner->id));
        $this->assertSame(0, $this->depositLogCount($owner->id));
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    private function controller(): DepositManualController
    {
        return new DepositManualController(app(DepositCompletionService::class));
    }

    /**
     * Request buatan untuk pemanggilan controller langsung; user resolver
     * diset eksplisit karena middleware auth tidak berjalan di test.
     *
     * @param  array<string, mixed>  $payload
     */
    private function requestFor(User $user, string $method, string $uri, array $payload = []): Request
    {
        $this->actingAs($user);

        $request = Request::create($uri, $method, $payload);
        $request->setUserResolver(static fn (): User => $user);

        return $request;
    }

    private function makeUser(string $username, float $balance): User
    {
        $now = now()->format('Y-m-d H:i:s');

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make(self::PASSWORD),
            'full_name' => 'ZZ Deposit Manual Test',
            'email' => $username.'@example.invalid',
            'balance' => $balance,
            'level' => 'Member',
            'status' => 1,
            'api_key' => '',
            'whatsapp_number' => null,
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

    private function makeMethod(string $type = 'auto', string $label = 'BCA'): int
    {
        return (int) DB::table('deposit_method')->insertGetId([
            'image' => null,
            'name' => self::METHOD_PREFIX.' '.$label,
            'type' => $type,
            'category' => 'bank',
            'rate' => 1.1,
            'description' => 'Transfer manual ke rekening BCA 1234567890 a.n. ZZ Test.',
            'min_deposit' => 10000,
            'payment_gateway' => null,
            'payment_gateway_code' => null,
            'status' => 1,
        ]);
    }

    private function makeDeposit(int $userId, int $methodId, float $amount, float $balance): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('deposit')->insertGetId([
            'user_id' => $userId,
            'deposit_method_id' => $methodId,
            'amount' => $amount,
            'balance' => $balance,
            'status' => 'Pending',
            'phone_number' => null,
            'payment_gateway' => null,
            'payment_gateway_response' => null,
            'payment_gateway_callback' => null,
            'reference' => 'zzdepman_'.bin2hex(random_bytes(8)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function makeMutation(float $amount): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('bank_mutation')->insertGetId([
            'type' => 'bank',
            'name' => 'BCA',
            'transaction_id' => '',
            'sender' => 'ZZ TEST',
            'amount' => number_format($amount, 0, '', ''),
            'description' => 'zz_deposit_manual_test mutation',
            'reference' => null,
            'status' => 0,
            'payment_gateway' => 'manual',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function depositStatus(int $depositId): string
    {
        return (string) DB::table('deposit')->where('id', $depositId)->value('status');
    }

    private function userBalance(int $userId): float
    {
        return (float) DB::table('user')->where('id', $userId)->value('balance');
    }

    private function depositLogCount(int $userId): int
    {
        return (int) DB::table('log_balance_usage')
            ->where('user_id', $userId)
            ->where('type', 'plus')
            ->where('category', 'deposit')
            ->count();
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->whereIn('username', [self::OWNER_USERNAME, self::OTHER_USERNAME])
            ->pluck('id');

        $depositIds = DB::table('deposit')->whereIn('user_id', $userIds)->pluck('id');

        DB::table('bank_mutation')
            ->where('description', 'like', 'zz_deposit_manual_test%')
            ->orWhereIn('transaction_id', $depositIds->map(static fn ($id): string => (string) $id)->all())
            ->delete();

        DB::table('user_refferal')->whereIn('user_refferal_id', $depositIds)->delete();
        DB::table('user_refferal')->whereIn('user_id', $userIds)->delete();
        DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        DB::table('deposit')->whereIn('user_id', $userIds)->delete();
        DB::table('user')->whereIn('id', $userIds)->delete();

        DB::table('deposit_method')->where('name', 'like', self::METHOD_PREFIX.'%')->delete();
    }
}
