<?php

namespace Tests\Feature;

use App\Http\Controllers\Callback\MutationNotifController;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Feature test notifikasi mutasi bank/e-money (MutationNotifController).
 *
 * Diisolasi ke clone DB tulis `fp_test_dev`: test ini SKIP bila env proses
 * DB_DATABASE bukan fp_test_dev, dan MENGASSERT nama database terpilih
 * sebelum menulis apa pun — tidak pernah menulis ke database lain.
 *
 * Method controller dipanggil langsung dengan Request buatan (route belum
 * diwiring mandor). Method yang diuji: dana() — parsing CI-nya paling
 * terbaca jelas (segmen spasi ke-0 setelah "rp"). Token sign dibaca dari
 * website_config fp_test_dev saat runtime; tidak ada nilai token yang
 * ditulis di file ini dan tidak ada yang di-print.
 *
 * Kontrak ketat T-03: notifikasi mutasi hanya menyelesaikan deposit
 * LOKAL (payment_gateway null atau '') berstatus Pending dengan amount
 * persis sama, dan deposit itu harus TEPAT SATU. Dua deposit lokal
 * beramount sama atau deposit milik gateway lain tidak dikreditkan.
 * Deposit test memakai deposit_method yang sudah ada (id terkecil) —
 * tidak perlu baris metode disposable.
 *
 * Data disposable: user berusername `zz_mutasi_test`, deposit Pending,
 * log_balance_usage terkait, dan baris bank_mutation berreferensi test —
 * semuanya dihapus pada cleanup (setUp membersihkan sisa run sebelumnya,
 * tearDown membersihkan run ini).
 */
class MutationNotifTest extends TestCase
{
    private int $depositMethodId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('MutationNotifTest requires process env DB_DATABASE=fp_test_dev.');
        }

        // Guard keras sebelum query/tulis apa pun: database terpilih
        // (dari config koneksi) harus tepat fp_test_dev.
        $this->assertSame('fp_test_dev', DB::connection()->getDatabaseName());

        if (! Schema::hasTable('deposit') || ! Schema::hasTable('user')
            || ! Schema::hasTable('website_config') || ! Schema::hasTable('deposit_method')) {
            $this->markTestSkipped('MutationNotifTest requires deposit/user/website_config/deposit_method tables in fp_test_dev.');
        }

        DepositCompletionService::flushWebsiteConfigCache();
        $this->cleanupDisposableData();

        $methodId = DB::table('deposit_method')->min('id');

        if ($methodId === null) {
            $this->markTestSkipped('MutationNotifTest requires at least one deposit_method row in fp_test_dev.');
        }

        $this->depositMethodId = (int) $methodId;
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
    // (a) Token benar + amount cocok -> Success & saldo naik tepat balance
    // ------------------------------------------------------------------

    public function test_dana_valid_token_completes_pending_and_credits_balance(): void
    {
        $token = $this->mutationToken();

        $userId = $this->makeUser('zz_mutasi_test', 1000.0);
        $amount = $this->uniqueAmount();
        $balance = (float) ($amount - 500);
        $depositId = $this->makeDeposit($userId, (float) $amount, $balance);

        $response = $this->controller()->dana($this->danaRequest($amount, $token));
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $body['status']);
        $this->assertSame('Deposit with amount RP. '.$amount.' is successful', $body['message']);

        $deposit = $this->depositRow($depositId);
        $this->assertSame('Success', $deposit->status);
        $this->assertNotEmpty($deposit->payment_gateway_callback);
        $this->assertStringContainsString((string) $amount, (string) $deposit->payment_gateway_callback);

        $this->assertEqualsWithDelta(1000.0 + $balance, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));

        $log = DB::table('log_balance_usage')->where('user_id', $userId)->first();
        $this->assertSame('plus', $log->type);
        $this->assertSame('deposit', $log->category);
        $this->assertEqualsWithDelta($balance, (float) $log->amount, 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $log->beginning_balance, 0.001);
        $this->assertEqualsWithDelta(1000.0 + $balance, (float) $log->last_balance, 0.001);
        $this->assertSame('Deposit #'.$depositId.'.', $log->description);
    }

    // ------------------------------------------------------------------
    // (b) Payload sama diulang -> saldo tidak naik lagi
    // ------------------------------------------------------------------

    public function test_dana_replay_does_not_credit_twice(): void
    {
        $token = $this->mutationToken();

        $userId = $this->makeUser('zz_mutasi_test', 1000.0);
        $amount = $this->uniqueAmount();
        $balance = (float) ($amount - 500);
        $depositId = $this->makeDeposit($userId, (float) $amount, $balance);

        $first = json_decode((string) $this->controller()->dana($this->danaRequest($amount, $token))->getContent(), true);
        $this->assertSame('success', $first['status']);
        $this->assertEqualsWithDelta(1000.0 + $balance, $this->userBalance($userId), 0.001);

        $replayResponse = $this->controller()->dana($this->danaRequest($amount, $token));
        $replayBody = json_decode((string) $replayResponse->getContent(), true);

        $this->assertSame(200, $replayResponse->getStatusCode());
        $this->assertSame('error', $replayBody['status']);
        $this->assertSame('Deposit not found with method DANA and status Pending', $replayBody['message']);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(1000.0 + $balance, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    // ------------------------------------------------------------------
    // (c) Token salah -> deposit tetap Pending, tanpa kredit
    // ------------------------------------------------------------------

    public function test_dana_wrong_token_leaves_deposit_pending(): void
    {
        $userId = $this->makeUser('zz_mutasi_test', 1000.0);
        $amount = $this->uniqueAmount();
        $depositId = $this->makeDeposit($userId, (float) $amount, (float) ($amount - 500));

        $response = $this->controller()->dana($this->danaRequest($amount, 'invalid-sign-for-test'));
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('error', $body['status']);
        $this->assertSame('Invalid sign or package ID', $body['message']);
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    // ------------------------------------------------------------------
    // (d) Amount tak dikenal -> respons tidak-sukses CI, tanpa kredit
    // ------------------------------------------------------------------

    public function test_dana_unknown_amount_is_not_credited(): void
    {
        $token = $this->mutationToken();

        $userId = $this->makeUser('zz_mutasi_test', 1000.0);
        $amount = $this->uniqueAmount();

        $response = $this->controller()->dana($this->danaRequest($amount, $token));
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('error', $body['status']);
        $this->assertSame('Deposit not found with method DANA and status Pending', $body['message']);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
        $this->assertSame(0, (int) DB::table('deposit')->where('user_id', $userId)->where('status', 'Success')->count());
    }

    // ------------------------------------------------------------------
    // (e) Dua deposit Pending lokal beramount sama -> ambigu, tanpa kredit
    // ------------------------------------------------------------------

    public function test_dana_duplicate_local_pending_deposits_same_amount_are_not_credited(): void
    {
        $token = $this->mutationToken();

        $userIdA = $this->makeUser('zz_mutasi_test_dup_a', 1000.0);
        $userIdB = $this->makeUser('zz_mutasi_test_dup_b', 2000.0);
        $amount = $this->uniqueAmount();
        $depositA = $this->makeDeposit($userIdA, (float) $amount, (float) ($amount - 500));
        $depositB = $this->makeDeposit($userIdB, (float) $amount, (float) ($amount - 400));

        $response = $this->controller()->dana($this->danaRequest($amount, $token));
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('error', $body['status']);
        $this->assertSame('Data Deposit found {'.$amount.'} but amount mismatch', $body['message']);

        $this->assertSame('Pending', $this->depositRow($depositA)->status);
        $this->assertSame('Pending', $this->depositRow($depositB)->status);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userIdA), 0.001);
        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userIdB), 0.001);
        $this->assertSame(0, $this->depositLogCount($userIdA));
        $this->assertSame(0, $this->depositLogCount($userIdB));
    }

    // ------------------------------------------------------------------
    // (f) Deposit Pending milik gateway lain beramount sama -> tidak disentuh
    // ------------------------------------------------------------------

    public function test_dana_does_not_credit_pending_gateway_deposits_with_same_amount(): void
    {
        $token = $this->mutationToken();

        $tripayUser = $this->makeUser('zz_mutasi_test_tripay', 1000.0);
        $flazpayUser = $this->makeUser('zz_mutasi_test_flazpay', 2000.0);
        $amount = $this->uniqueAmount();
        $tripayDeposit = $this->makeDeposit(
            $tripayUser,
            (float) $amount,
            (float) ($amount - 500),
            'tripay'
        );
        $flazpayDeposit = $this->makeDeposit(
            $flazpayUser,
            (float) $amount,
            (float) ($amount - 400),
            'flazpay'
        );

        $response = $this->controller()->dana($this->danaRequest($amount, $token));
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('error', $body['status']);
        $this->assertSame('Deposit not found with method DANA and status Pending', $body['message']);

        $this->assertSame('Pending', $this->depositRow($tripayDeposit)->status);
        $this->assertSame('Pending', $this->depositRow($flazpayDeposit)->status);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($tripayUser), 0.001);
        $this->assertEqualsWithDelta(2000.0, $this->userBalance($flazpayUser), 0.001);
        $this->assertSame(0, $this->depositLogCount($tripayUser));
        $this->assertSame(0, $this->depositLogCount($flazpayUser));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function controller(): MutationNotifController
    {
        return new MutationNotifController(app(DepositCompletionService::class));
    }

    private function mutationToken(): string
    {
        $value = DB::table('website_config')->where('name', 'cekmutasi_token')->value('value');

        if ($value === null || (string) $value === '') {
            $this->markTestSkipped('Required website_config cekmutasi_token is empty in fp_test_dev.');
        }

        return (string) $value;
    }

    private function danaRequest(int $amount, string $sign): Request
    {
        return Request::create('/notif/dana', 'GET', [
            'pkg' => 'id.dana',
            'bigtext' => 'Kamu menerima Rp'.$amount.' dari ZZTEST',
            'sign' => $sign,
        ]);
    }

    /**
     * Amount acak yang tidak dipakai deposit Pending mana pun di
     * fp_test_dev, agar completePendingByAmount hanya mengenai deposit
     * disposable milik test ini.
     */
    private function uniqueAmount(): int
    {
        for ($i = 0; $i < 50; $i++) {
            $amount = random_int(800000, 899999);

            $exists = DB::table('deposit')
                ->where('amount', $amount)
                ->where('status', 'Pending')
                ->exists();

            if (! $exists) {
                return $amount;
            }
        }

        $this->fail('Could not find an unused pending amount for MutationNotifTest.');

        return 0;
    }

    private function makeUser(string $username, float $balance): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => 'disposable-test-password',
            'full_name' => 'ZZ Mutasi Test',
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
    }

    private function makeDeposit(int $userId, float $amount, float $balance, ?string $gateway = ''): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('deposit')->insertGetId([
            'user_id' => $userId,
            'deposit_method_id' => $this->depositMethodId,
            'amount' => $amount,
            'balance' => $balance,
            'status' => 'Pending',
            'payment_gateway' => $gateway,
            'reference' => 'zzmutasi_'.bin2hex(random_bytes(8)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function depositRow(int $depositId): object
    {
        $row = DB::table('deposit')->where('id', $depositId)->first();

        $this->assertNotNull($row);

        return $row;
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

    /**
     * Hapus total data disposable (user zz_mutasi_test*, deposit,
     * log_balance_usage, baris referral terkait, dan baris bank_mutation
     * berreferensi test) dari fp_test_dev.
     */
    private function cleanupDisposableData(): void
    {
        if (Schema::hasTable('bank_mutation')) {
            DB::table('bank_mutation')->where('reference', 'like', 'zzmutasi_%')->delete();
        }

        $userIds = DB::table('user')
            ->where('username', 'like', 'zz_mutasi_test%')
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        // Kunci referral (T-04) adalah user id, bukan deposit id: cukup
        // hapus baris yang menyentuh user disposable, jangan pakai
        // deposit.id agar baris referral user nyata tidak ikut terhapus.
        if (Schema::hasTable('user_refferal')) {
            DB::table('user_refferal')
                ->whereIn('user_id', $userIds)
                ->orWhereIn('user_refferal_id', $userIds)
                ->delete();
        }

        DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        DB::table('deposit')->whereIn('user_id', $userIds)->delete();
        DB::table('user')->whereIn('id', $userIds)->delete();
    }
}
