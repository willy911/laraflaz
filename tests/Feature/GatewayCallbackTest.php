<?php

namespace Tests\Feature;

use App\Http\Controllers\Callback\GatewayCallbackController;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Feature test callback gateway (Tripay, GoPay, Paydisini, FlazPay).
 *
 * Diisolasi ke clone DB tulis `fp_test_dev`: test ini SKIP bila env proses
 * DB_DATABASE bukan fp_test_dev, dan MENGASSERT nama database terpilih
 * sebelum menulis apa pun — tidak pernah menulis ke database lain.
 *
 * Method controller dipanggil langsung dengan Request buatan (route belum
 * diwiring mandor). Semua signature dihitung di test dari nilai
 * website_config fp_test_dev yang dibaca dari DB; tidak ada nilai secret
 * yang ditulis di file ini dan tidak ada yang di-print.
 *
 * Data disposable: user berusername `zz_callback_test` (dan penerima
 * referral `zz_callback_test_ref`), deposit Pending dengan reference unik,
 * log & baris referral terkait — semuanya dihapus pada cleanup
 * (setUp membersihkan sisa run sebelumnya, tearDown membersihkan run ini).
 */
class GatewayCallbackTest extends TestCase
{
    private int $depositMethodId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('GatewayCallbackTest requires process env DB_DATABASE=fp_test_dev.');
        }

        // Guard keras sebelum query/tulis apa pun: database terpilih
        // (dari config koneksi) harus tepat fp_test_dev.
        $this->assertSame('fp_test_dev', DB::connection()->getDatabaseName());

        if (! Schema::hasTable('deposit') || ! Schema::hasTable('user')
            || ! Schema::hasTable('website_config') || ! Schema::hasTable('deposit_method')) {
            $this->markTestSkipped('GatewayCallbackTest requires deposit/user/website_config/deposit_method tables in fp_test_dev.');
        }

        DepositCompletionService::flushWebsiteConfigCache();
        $this->cleanupDisposableData();

        $methodId = DB::table('deposit_method')->min('id');

        if ($methodId === null) {
            $this->markTestSkipped('GatewayCallbackTest requires at least one deposit_method row in fp_test_dev.');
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
    // (a) Tripay
    // ------------------------------------------------------------------

    public function test_tripay_paid_credits_once_and_is_idempotent(): void
    {
        $privateKey = $this->requireConfigValue('tripay_private_key');

        $userId = $this->makeUser('zz_callback_test', 1000.0);
        $reference = $this->uniqueReference('tripay');
        $depositId = $this->makeDeposit($userId, $reference, 'tripay', 10000.0, 9900.0, [
            'payment_gateway_response' => json_encode(['data' => ['merchant_ref' => $reference]]),
        ]);

        $rawBody = json_encode([
            'merchant_ref' => $reference,
            'status' => 'PAID',
            'amount' => 10000,
        ]);
        $signature = hash_hmac('sha256', $rawBody, $privateKey);

        $response = $this->controller()->tripay(
            $this->tripayRequest($rawBody, $signature)
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('true', $response->getContent());

        $deposit = $this->depositRow($depositId);
        $this->assertSame('Success', $deposit->status);
        $this->assertSame($rawBody, $deposit->payment_gateway_callback);

        $this->assertEqualsWithDelta(10900.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));

        $log = DB::table('log_balance_usage')->where('user_id', $userId)->first();
        $this->assertSame('plus', $log->type);
        $this->assertSame('deposit', $log->category);
        $this->assertEqualsWithDelta(9900.0, (float) $log->amount, 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $log->beginning_balance, 0.001);
        $this->assertEqualsWithDelta(10900.0, (float) $log->last_balance, 0.001);
        $this->assertSame('Deposit #'.$depositId.'.', $log->description);

        // Callback yang sama diulang (retry gateway): idempotent.
        $retryResponse = $this->controller()->tripay(
            $this->tripayRequest($rawBody, $signature)
        );

        $this->assertSame('true', $retryResponse->getContent());
        $this->assertEqualsWithDelta(10900.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
        $this->assertSame('Success', $this->depositRow($depositId)->status);
    }

    public function test_tripay_invalid_signature_leaves_deposit_pending(): void
    {
        $userId = $this->makeUser('zz_callback_test', 1000.0);
        $reference = $this->uniqueReference('tripaybad');
        $depositId = $this->makeDeposit($userId, $reference, 'tripay', 10000.0, 9900.0);

        $rawBody = json_encode(['merchant_ref' => $reference, 'status' => 'PAID']);

        $response = $this->controller()->tripay(
            $this->tripayRequest($rawBody, 'invalid-signature-for-test')
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Invalid signature', $response->getContent());
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_tripay_invalid_event_leaves_deposit_pending(): void
    {
        $privateKey = $this->requireConfigValue('tripay_private_key');

        $userId = $this->makeUser('zz_callback_test', 1000.0);
        $reference = $this->uniqueReference('tripayevt');
        $depositId = $this->makeDeposit($userId, $reference, 'tripay', 10000.0, 9900.0);

        $rawBody = json_encode(['merchant_ref' => $reference, 'status' => 'PAID']);
        $signature = hash_hmac('sha256', $rawBody, $privateKey);

        $response = $this->controller()->tripay(
            $this->tripayRequest($rawBody, $signature, 'payment_status_other')
        );

        $this->assertSame('Invalid callback event, no action was taken', $response->getContent());
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_tripay_paid_credits_referral_keyed_by_deposit_id(): void
    {
        $bonusPercent = (int) ($this->configValue('bonus_refferal') ?? '0');

        if ($bonusPercent <= 0) {
            $this->markTestSkipped('Referral sub-test skipped: bonus_refferal in fp_test_dev is not > 0.');
        }

        $privateKey = $this->requireConfigValue('tripay_private_key');

        $ownerId = $this->makeUser('zz_callback_test', 1000.0);
        $referralUserId = $this->makeUser('zz_callback_test_ref', 2000.0);
        $reference = $this->uniqueReference('tripayref');
        $depositId = $this->makeDeposit($ownerId, $reference, 'tripay', 10000.0, 10000.0);

        // Kunci lama CI: user_refferal_id = deposit.id.
        DB::table('user_refferal')->insert([
            'user_id' => $referralUserId,
            'user_refferal_id' => $depositId,
            'created_at' => now()->format('Y-m-d H:i:s'),
            'updated_at' => now()->format('Y-m-d H:i:s'),
        ]);

        $rawBody = json_encode(['merchant_ref' => $reference, 'status' => 'PAID']);
        $signature = hash_hmac('sha256', $rawBody, $privateKey);

        $response = $this->controller()->tripay($this->tripayRequest($rawBody, $signature));

        $this->assertSame('true', $response->getContent());

        $expectedBonus = 10000.0 * $bonusPercent / 100;

        $this->assertEqualsWithDelta(11000.0, $this->userBalance($ownerId), 0.001);
        $this->assertEqualsWithDelta(2000.0 + $expectedBonus, $this->userBalance($referralUserId), 0.001);

        $referralLog = DB::table('log_balance_usage')
            ->where('user_id', $referralUserId)
            ->where('category', 'refferal')
            ->first();

        $this->assertNotNull($referralLog);
        $this->assertEqualsWithDelta($expectedBonus, (float) $referralLog->amount, 0.001);
        $this->assertEqualsWithDelta(2000.0, (float) $referralLog->beginning_balance, 0.001);
        $this->assertEqualsWithDelta(2000.0 + $expectedBonus, (float) $referralLog->last_balance, 0.001);
        $this->assertSame('Bonus refferal dari #zz_callback_test.', $referralLog->description);
        $this->assertSame(1, $this->depositLogCount($ownerId));
    }

    // ------------------------------------------------------------------
    // (b) Paydisini — Notif::paydisini()
    // ------------------------------------------------------------------

    public function test_notif_paydisini_success_credits_deposit(): void
    {
        $secret = $this->effectivePaydisiniSecret();

        $userId = $this->makeUser('zz_callback_test', 2000.0);
        $reference = $this->uniqueReference('paydisini');
        $depositId = $this->makeDeposit($userId, $reference, 'paydisini', 5000.0, 4800.0);

        $request = Request::create('/notif/paydisini', 'POST', [
            'unique_code' => $reference,
            'status' => 'Success',
            'signature' => md5($secret.$reference.'CallbackStatus'),
        ]);

        $response = $this->controller()->notifPaydisini($request);
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(6800.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_paydisini_callback_success_credits_once(): void
    {
        $secret = $this->effectivePaydisiniSecret();

        $userId = $this->makeUser('zz_callback_test', 2000.0);
        $reference = $this->uniqueReference('paycb');
        $depositId = $this->makeDeposit($userId, $reference, 'paydisini', 5000.0, 4800.0);

        $makeRequest = fn (): Request => Request::create('/paydisini/callback', 'POST', [
            'unique_code' => $reference,
            'status' => 'Success',
            'signature' => md5($secret.$reference.'CallbackStatus'),
        ]);

        $response = $this->controller()->paydisiniCallback($makeRequest());
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(['success' => true], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(6800.0, $this->userBalance($userId), 0.001);

        // Retry: oleh CI callback() dijawab success=false dan saldo tidak
        // bergerak lagi (idempotent di sisi kredit).
        $retryBody = json_decode((string) $this->controller()->paydisiniCallback($makeRequest())->getContent(), true);

        $this->assertSame(['success' => false], $retryBody);
        $this->assertEqualsWithDelta(6800.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    // ------------------------------------------------------------------
    // (c) FlazPay — Notif::flazpay()
    // ------------------------------------------------------------------

    public function test_notif_flazpay_success_credits_and_canceled_does_not(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);

        // Success -> kredit tepat sekali.
        $successReference = $this->uniqueReference('flazok');
        $successDepositId = $this->makeDeposit($userId, $successReference, 'flazpay', 7000.0, 7000.0);

        $successResponse = $this->controller()->notifFlazpay(Request::create('/notif/flazpay', 'POST', [
            'unique_code' => $successReference,
            'status' => 'Success',
            'signature' => $this->flazpaySignature($successReference),
        ]));
        $successBody = json_decode((string) $successResponse->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $successBody);
        $this->assertSame('Success', $this->depositRow($successDepositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));

        // Pending -> hanya simpan callback, tanpa kredit; lalu Canceled
        // pada deposit lain -> Canceled tanpa kredit.
        $cancelReference = $this->uniqueReference('flazcancel');
        $cancelDepositId = $this->makeDeposit($userId, $cancelReference, 'flazpay', 8000.0, 8000.0);

        $pendingBody = json_decode((string) $this->controller()->notifFlazpay(Request::create('/notif/flazpay', 'POST', [
            'unique_code' => $cancelReference,
            'status' => 'Pending',
            'signature' => $this->flazpaySignature($cancelReference),
        ]))->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit set to Pending'], $pendingBody);
        $pendingRow = $this->depositRow($cancelDepositId);
        $this->assertSame('Pending', $pendingRow->status);
        $this->assertNotEmpty($pendingRow->payment_gateway_callback);
        $this->assertStringContainsString($cancelReference, (string) $pendingRow->payment_gateway_callback);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);

        $cancelBody = json_decode((string) $this->controller()->notifFlazpay(Request::create('/notif/flazpay', 'POST', [
            'unique_code' => $cancelReference,
            'status' => 'Canceled',
            'signature' => $this->flazpaySignature($cancelReference),
        ]))->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit canceled'], $cancelBody);
        $this->assertSame('Canceled', $this->depositRow($cancelDepositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_invalid_signature_leaves_deposit_pending(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazbad');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $body = json_decode((string) $this->controller()->notifFlazpay(Request::create('/notif/flazpay', 'POST', [
            'unique_code' => $reference,
            'status' => 'Success',
            'signature' => 'invalid-signature-for-test',
        ]))->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Invalid signature'], $body);
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    // ------------------------------------------------------------------
    // (d) GoPay (server.js)
    // ------------------------------------------------------------------

    public function test_gopay_completes_pending_deposit_by_amount(): void
    {
        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopay');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        $response = $this->controller()->gopay(Request::create('/callback/gopay', 'POST', [
            'amount' => $amount,
            'order_id' => 'zz-order-'.$amount,
            'reference' => 'zz-gopay-ref-'.$amount,
        ]));

        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $body['status']);
        $this->assertSame('Deposit with amount Rp '.$amount.' is successful', $body['message']);
        $this->assertSame('zz-order-'.$amount, $body['order_id']);
        $this->assertSame('zz-gopay-ref-'.$amount, $body['reference']);

        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0 + ($amount - 500), $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_gopay_missing_and_unknown_amount_are_rejected(): void
    {
        $missing = $this->controller()->gopay(Request::create('/callback/gopay', 'POST', []));

        $this->assertSame(400, $missing->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'amount missing'],
            json_decode((string) $missing->getContent(), true)
        );

        $unknownAmount = random_int(800000, 899999);
        $notFound = $this->controller()->gopay(Request::create('/callback/gopay', 'POST', [
            'amount' => $unknownAmount,
        ]));

        $this->assertSame(404, $notFound->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Deposit not found for amount'],
            json_decode((string) $notFound->getContent(), true)
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function controller(): GatewayCallbackController
    {
        return new GatewayCallbackController(app(DepositCompletionService::class));
    }

    private function configValue(string $name): ?string
    {
        $value = DB::table('website_config')->where('name', $name)->value('value');

        return $value === null ? null : (string) $value;
    }

    private function requireConfigValue(string $name): string
    {
        $value = $this->configValue($name);

        if ($value === null || $value === '') {
            $this->markTestSkipped("Required website_config {$name} is empty in fp_test_dev.");
        }

        return $value;
    }

    /**
     * Secret efektif Paydisini mengikuti urutan controller:
     * config dulu, fallback website_config. Di clone dev config kosong
     * sehingga nilai website_config yang dipakai.
     */
    private function effectivePaydisiniSecret(): string
    {
        $secret = config('flazpedia.paydisini_callback_secret');

        if ($secret === null || $secret === '') {
            $secret = $this->requireConfigValue('paydisini_api_key');
        }

        return (string) $secret;
    }

    /**
     * Rumus CI Notif::flazpay() (tanpa nilai): md5(merchant_id . client_id
     * . client_secret . unique_code . 'CallbackStatus'), komponen pertama
     * dari website_config fp_test_dev.
     */
    private function flazpaySignature(string $uniqueCode): string
    {
        $merchantId = $this->requireConfigValue('flazpay_merchant_id');
        $clientId = $this->requireConfigValue('flazpay_client_id');
        $clientSecret = $this->requireConfigValue('flazpay_client_secret');

        return md5($merchantId.$clientId.$clientSecret.$uniqueCode.'CallbackStatus');
    }

    private function tripayRequest(string $rawBody, string $signature, string $event = 'payment_status'): Request
    {
        return Request::create('/callback/tripay', 'POST', [], [], [], [
            'HTTP_X_CALLBACK_SIGNATURE' => $signature,
            'HTTP_X_CALLBACK_EVENT' => $event,
            'CONTENT_TYPE' => 'application/json',
        ], $rawBody);
    }

    private function uniqueReference(string $prefix): string
    {
        return 'zzcb_'.$prefix.'_'.bin2hex(random_bytes(8));
    }

    private function makeUser(string $username, float $balance): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => 'disposable-test-password',
            'full_name' => 'ZZ Callback Test',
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

    /**
     * @param  array<string, mixed>  $extra
     */
    private function makeDeposit(
        int $userId,
        string $reference,
        string $gateway,
        float $amount,
        float $balance,
        array $extra = []
    ): int {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('deposit')->insertGetId(array_merge([
            'user_id' => $userId,
            'deposit_method_id' => $this->depositMethodId,
            'amount' => $amount,
            'balance' => $balance,
            'status' => 'Pending',
            'payment_gateway' => $gateway,
            'reference' => $reference,
            'created_at' => $now,
            'updated_at' => $now,
        ], $extra));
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
     * Hapus total data disposable (user zz_callback_test*, deposit,
     * log_balance_usage, dan baris referral terkait) dari fp_test_dev.
     */
    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', 'zz_callback_test%')
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        $depositIds = DB::table('deposit')->whereIn('user_id', $userIds)->pluck('id');

        if ($depositIds->isNotEmpty()) {
            DB::table('user_refferal')->whereIn('user_refferal_id', $depositIds)->delete();
        }

        DB::table('user_refferal')->whereIn('user_id', $userIds)->delete();
        DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        DB::table('deposit')->whereIn('user_id', $userIds)->delete();
        DB::table('user')->whereIn('id', $userIds)->delete();
    }
}
