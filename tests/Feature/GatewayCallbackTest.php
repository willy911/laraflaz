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

    private bool $gopaySecretSnapshotReady = false;

    private bool $gopaySecretExisted = false;

    private ?string $gopaySecretOriginal = null;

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
        $this->snapshotGopaySecret();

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
            $this->restoreGopaySecret();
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

        $rawBody = json_encode(['merchant_ref' => $reference, 'status' => 'PAID', 'amount' => 10000]);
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

        $rawBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount' => 5000,
        ]);

        // Signature HMAC-SHA256 atas raw body lewat header.
        $request = $this->signedRawRequest(
            '/notif/paydisini',
            $rawBody,
            'sha256='.hash_hmac('sha256', $rawBody, $secret)
        );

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

        // Form-urlencoded nyata di raw body; signature canonical
        // unique_code|status|amount ada di field payload.
        $rawBody = http_build_query([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount' => '5000',
            'signature' => hash_hmac('sha256', $reference.'|Success|5000', $secret),
        ]);

        $makeRequest = fn (): Request => $this->signedRawRequest(
            '/paydisini/callback',
            $rawBody,
            null,
            'application/x-www-form-urlencoded'
        );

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
        $secret = $this->flazpaySecret();
        $userId = $this->makeUser('zz_callback_test', 3000.0);

        // Success -> kredit tepat sekali.
        $successReference = $this->uniqueReference('flazok');
        $successDepositId = $this->makeDeposit($userId, $successReference, 'flazpay', 7000.0, 7000.0);

        $successRawBody = json_encode([
            'unique_code' => $successReference,
            'status' => 'Success',
            'amount' => '7000',
            'signature' => $this->flazpaySignature($successReference, 'Success', '7000', $secret),
        ]);

        $successResponse = $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $successRawBody)
        );
        $successBody = json_decode((string) $successResponse->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $successBody);
        $this->assertSame('Success', $this->depositRow($successDepositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));

        // Pending -> hanya simpan callback, tanpa kredit; lalu Canceled
        // pada deposit lain -> Canceled tanpa kredit.
        $cancelReference = $this->uniqueReference('flazcancel');
        $cancelDepositId = $this->makeDeposit($userId, $cancelReference, 'flazpay', 8000.0, 8000.0);

        $pendingRawBody = json_encode([
            'unique_code' => $cancelReference,
            'status' => 'Pending',
            'amount' => '8000',
            'signature' => $this->flazpaySignature($cancelReference, 'Pending', '8000', $secret),
        ]);

        $pendingBody = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $pendingRawBody)
        )->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit set to Pending'], $pendingBody);
        $pendingRow = $this->depositRow($cancelDepositId);
        $this->assertSame('Pending', $pendingRow->status);
        $this->assertNotEmpty($pendingRow->payment_gateway_callback);
        $this->assertStringContainsString($cancelReference, (string) $pendingRow->payment_gateway_callback);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);

        $cancelRawBody = json_encode([
            'unique_code' => $cancelReference,
            'status' => 'Canceled',
            'amount' => '8000',
            'signature' => $this->flazpaySignature($cancelReference, 'Canceled', '8000', $secret),
        ]);

        $cancelBody = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $cancelRawBody)
        )->getContent(), true);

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

        $rawBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount' => '7000',
            'signature' => 'invalid-signature-for-test',
        ]);

        $body = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $rawBody)
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Invalid signature'], $body);
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    // ------------------------------------------------------------------
    // (d) GoPay (server.js) — HMAC wajib, lookup reference unik + gateway gopay
    // ------------------------------------------------------------------

    public function test_gopay_empty_secret_is_fail_closed(): void
    {
        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopaynokey');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        $rawBody = json_encode(['reference' => $reference, 'amount' => $amount]);
        $signatureForAnySecret = hash_hmac('sha256', $rawBody, 'any-secret');

        // Key tidak ada di website_config -> 401 fail-closed.
        DB::table('website_config')->where('name', 'gopay_callback_secret')->delete();

        $missingRow = $this->controller()->gopay(
            $this->gopayRequest($rawBody, $signatureForAnySecret)
        );

        $this->assertSame(401, $missingRow->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Invalid signature'],
            json_decode((string) $missingRow->getContent(), true)
        );

        // Key ada tetapi kosong -> tetap 401 fail-closed.
        DB::table('website_config')->updateOrInsert(
            ['name' => 'gopay_callback_secret'],
            ['value' => '']
        );

        $emptyRow = $this->controller()->gopay(
            $this->gopayRequest($rawBody, $signatureForAnySecret)
        );

        $this->assertSame(401, $emptyRow->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Invalid signature'],
            json_decode((string) $emptyRow->getContent(), true)
        );

        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_gopay_invalid_or_missing_signature_is_rejected(): void
    {
        $secret = $this->useGopayTestSecret();

        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopaybadsig');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        $rawBody = json_encode(['reference' => $reference, 'amount' => $amount]);

        $wrongSignature = $this->controller()->gopay(
            $this->gopayRequest($rawBody, hash_hmac('sha256', $rawBody, $secret.'-wrong'))
        );

        $this->assertSame(401, $wrongSignature->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Invalid signature'],
            json_decode((string) $wrongSignature->getContent(), true)
        );

        $missingSignature = $this->controller()->gopay($this->gopayRequest($rawBody));

        $this->assertSame(401, $missingSignature->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Invalid signature'],
            json_decode((string) $missingSignature->getContent(), true)
        );

        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_gopay_payload_without_reference_is_rejected(): void
    {
        $secret = $this->useGopayTestSecret();

        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopaynoref');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        // Payload hanya amount, walau signature valid -> 400 reference missing.
        $rawBody = json_encode(['amount' => $amount]);
        $response = $this->controller()->gopay(
            $this->gopayRequest($rawBody, hash_hmac('sha256', $rawBody, $secret))
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'reference missing'],
            json_decode((string) $response->getContent(), true)
        );

        // Payload JSON skalar (bukan object/array) -> 400 invalid payload.
        $scalarBody = 'null';
        $invalidPayload = $this->controller()->gopay(
            $this->gopayRequest($scalarBody, hash_hmac('sha256', $scalarBody, $secret))
        );

        $this->assertSame(400, $invalidPayload->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'invalid payload'],
            json_decode((string) $invalidPayload->getContent(), true)
        );

        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_gopay_valid_signature_completes_pending_deposit_once(): void
    {
        $secret = $this->useGopayTestSecret();

        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopayok');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        $rawBody = json_encode([
            'reference' => $reference,
            'order_id' => 'zz-order-'.$amount,
            'amount' => $amount,
        ]);
        $signature = 'sha256='.hash_hmac('sha256', $rawBody, $secret);

        $response = $this->controller()->gopay($this->gopayRequest($rawBody, $signature));
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $body['status']);
        $this->assertSame('Deposit with amount Rp '.$amount.' is successful', $body['message']);
        $this->assertSame('zz-order-'.$amount, $body['order_id']);
        $this->assertSame($reference, $body['reference']);

        $deposit = $this->depositRow($depositId);
        $this->assertSame('Success', $deposit->status);
        $this->assertSame($rawBody, $deposit->payment_gateway_callback);
        $this->assertEqualsWithDelta(4000.0 + ($amount - 500), $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));

        // Kirim ulang (retry gateway): tidak boleh double credit.
        $retry = $this->controller()->gopay($this->gopayRequest($rawBody, $signature));

        $this->assertSame(404, $retry->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Deposit not found'],
            json_decode((string) $retry->getContent(), true)
        );
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0 + ($amount - 500), $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_gopay_order_id_alias_resolves_pending_deposit(): void
    {
        $secret = $this->useGopayTestSecret();

        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopayalias');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        // Tanpa field reference dan tanpa amount: identifier order_id cukup
        // (amount opsional; HMAC mengikat payload ke deposit).
        $rawBody = json_encode(['order_id' => $reference]);
        $response = $this->controller()->gopay(
            $this->gopayRequest($rawBody, hash_hmac('sha256', $rawBody, $secret), 'HTTP_X_GOPAY_SIGNATURE')
        );
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $body['status']);
        $this->assertSame('Deposit with amount Rp '.$amount.' is successful', $body['message']);
        $this->assertSame($reference, $body['order_id']);
        $this->assertNull($body['reference']);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0 + ($amount - 500), $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_gopay_amount_formatted_is_normalized(): void
    {
        $secret = $this->useGopayTestSecret();

        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopayfmt');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        $formatted = 'Rp '.number_format($amount, 0, ',', '.');
        $rawBody = json_encode(['reference' => $reference, 'amount_formatted' => $formatted]);
        $response = $this->controller()->gopay(
            $this->gopayRequest($rawBody, hash_hmac('sha256', $rawBody, $secret))
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0 + ($amount - 500), $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_gopay_does_not_complete_deposit_from_other_gateway(): void
    {
        $secret = $this->useGopayTestSecret();

        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopayothergw');
        $depositId = $this->makeDeposit($userId, $reference, 'paydisini', (float) $amount, (float) ($amount - 500));

        $rawBody = json_encode(['reference' => $reference, 'amount' => $amount]);
        $response = $this->controller()->gopay(
            $this->gopayRequest($rawBody, hash_hmac('sha256', $rawBody, $secret))
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Deposit not found'],
            json_decode((string) $response->getContent(), true)
        );
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_gopay_amount_mismatch_and_unknown_reference_are_rejected(): void
    {
        $secret = $this->useGopayTestSecret();

        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopaymismatch');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        $mismatchBody = json_encode(['reference' => $reference, 'amount' => $amount + 1]);
        $mismatch = $this->controller()->gopay(
            $this->gopayRequest($mismatchBody, hash_hmac('sha256', $mismatchBody, $secret))
        );

        $this->assertSame(404, $mismatch->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Deposit not found'],
            json_decode((string) $mismatch->getContent(), true)
        );

        $unknownBody = json_encode(['reference' => $this->uniqueReference('gopayunknown'), 'amount' => $amount]);
        $unknown = $this->controller()->gopay(
            $this->gopayRequest($unknownBody, hash_hmac('sha256', $unknownBody, $secret))
        );

        $this->assertSame(404, $unknown->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'Deposit not found'],
            json_decode((string) $unknown->getContent(), true)
        );

        $invalidAmountBody = json_encode(['reference' => $reference, 'amount' => 'not-a-number']);
        $invalidAmount = $this->controller()->gopay(
            $this->gopayRequest($invalidAmountBody, hash_hmac('sha256', $invalidAmountBody, $secret))
        );

        $this->assertSame(400, $invalidAmount->getStatusCode());
        $this->assertSame(
            ['status' => 'error', 'message' => 'invalid amount'],
            json_decode((string) $invalidAmount->getContent(), true)
        );

        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    // ------------------------------------------------------------------
    // (e) Keamanan callback T5: raw-body binding, HMAC, nominal, gateway
    // ------------------------------------------------------------------

    public function test_paydisini_payload_ignores_query_params_when_raw_body_signature_valid(): void
    {
        $secret = $this->effectivePaydisiniSecret();

        $userId = $this->makeUser('zz_callback_test', 2000.0);
        $reference = $this->uniqueReference('payquery');
        $depositId = $this->makeDeposit($userId, $reference, 'paydisini', 5000.0, 4800.0);

        $rawBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount' => 5000,
        ]);
        $signature = hash_hmac('sha256', $rawBody, $secret);

        // Query string berisi field berbeda; payload tetap hanya raw body.
        $uri = '/notif/paydisini?unique_code='.urlencode($this->uniqueReference('other'))
            .'&status=Canceled&amount=1';
        $request = $this->signedRawRequest($uri, $rawBody, $signature);

        $response = $this->controller()->notifPaydisini($request);
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(['success' => true], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(6800.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_callback_tampered_amount_or_status_after_signature_is_rejected(): void
    {
        $secret = $this->effectivePaydisiniSecret();

        $userId = $this->makeUser('zz_callback_test', 2000.0);
        $reference = $this->uniqueReference('paytamper');
        $depositId = $this->makeDeposit($userId, $reference, 'paydisini', 5000.0, 4800.0);

        // Signature canonical dibuat untuk amount 5000, body diubah ke 6000.
        $tamperedAmountBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount' => 6000,
            'signature' => hash_hmac('sha256', $reference.'|Success|5000', $secret),
        ]);

        $amountTampered = json_decode((string) $this->controller()->paydisiniCallback(
            $this->signedRawRequest('/paydisini/callback', $tamperedAmountBody)
        )->getContent(), true);

        $this->assertSame(['success' => false], $amountTampered);

        // Signature raw body dari body asli, lalu body ditukar status/amount.
        $originalBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount' => 5000,
        ]);
        $rawBodySignature = hash_hmac('sha256', $originalBody, $secret);

        $tamperedStatusBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Canceled',
            'amount' => 5000,
        ]);

        $statusTampered = json_decode((string) $this->controller()->paydisiniCallback(
            $this->signedRawRequest('/paydisini/callback', $tamperedStatusBody, $rawBodySignature)
        )->getContent(), true);

        $this->assertSame(['success' => false], $statusTampered);
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_paydisini_amount_mismatch_and_pending_mismatch_are_rejected(): void
    {
        $secret = $this->effectivePaydisiniSecret();
        $flazSecret = $this->flazpaySecret();

        $userId = $this->makeUser('zz_callback_test', 2000.0);

        $payRef = $this->uniqueReference('paymismatch');
        $payDepositId = $this->makeDeposit($userId, $payRef, 'paydisini', 5000.0, 4800.0);

        $payBody = json_encode([
            'unique_code' => $payRef,
            'status' => 'Success',
            'amount' => '4999',
            'signature' => hash_hmac('sha256', $payRef.'|Success|4999', $secret),
        ]);

        $payResponse = json_decode((string) $this->controller()->paydisiniCallback(
            $this->signedRawRequest('/paydisini/callback', $payBody)
        )->getContent(), true);

        $this->assertSame(['success' => false], $payResponse);
        $this->assertSame('Pending', $this->depositRow($payDepositId)->status);

        $flazRef = $this->uniqueReference('flazmismatch');
        $flazDepositId = $this->makeDeposit($userId, $flazRef, 'flazpay', 7000.0, 7000.0);

        $flazBody = json_encode([
            'unique_code' => $flazRef,
            'status' => 'Success',
            'amount' => '6999',
            'signature' => $this->flazpaySignature($flazRef, 'Success', '6999', $flazSecret),
        ]);

        $flazBodyDecoded = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $flazBody)
        )->getContent(), true);

        $this->assertFalse($flazBodyDecoded['success'] ?? null);
        $this->assertSame('Pending', $this->depositRow($flazDepositId)->status);

        // FlazPay Pending dengan nominal mismatch: fail-closed, callback
        // tidak disimpan.
        $flazPendingRef = $this->uniqueReference('flazpendmismatch');
        $flazPendingId = $this->makeDeposit($userId, $flazPendingRef, 'flazpay', 8000.0, 8000.0);

        $flazPendingBody = json_encode([
            'unique_code' => $flazPendingRef,
            'status' => 'Pending',
            'amount' => '7999',
            'signature' => $this->flazpaySignature($flazPendingRef, 'Pending', '7999', $flazSecret),
        ]);

        $flazPendingDecoded = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $flazPendingBody)
        )->getContent(), true);

        $this->assertFalse($flazPendingDecoded['success'] ?? null);
        $pendingRow = $this->depositRow($flazPendingId);
        $this->assertSame('Pending', $pendingRow->status);
        $this->assertNull($pendingRow->payment_gateway_callback);

        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_callback_gateway_filter_has_no_empty_fallback(): void
    {
        $paySecret = $this->effectivePaydisiniSecret();
        $flazSecret = $this->flazpaySecret();

        $userId = $this->makeUser('zz_callback_test', 2000.0);

        // Paydisini tidak boleh menyentuh deposit tripay maupun gateway ''.
        $tripayRef = $this->uniqueReference('paycross');
        $tripayDepositId = $this->makeDeposit($userId, $tripayRef, 'tripay', 5000.0, 4800.0);

        $payBodyForTripay = json_encode([
            'unique_code' => $tripayRef,
            'status' => 'Success',
            'amount' => 5000,
            'signature' => hash_hmac('sha256', $tripayRef.'|Success|5000', $paySecret),
        ]);

        $payCross = json_decode((string) $this->controller()->paydisiniCallback(
            $this->signedRawRequest('/paydisini/callback', $payBodyForTripay)
        )->getContent(), true);

        $this->assertSame(['success' => false], $payCross);
        $this->assertSame('Pending', $this->depositRow($tripayDepositId)->status);

        $emptyRef = $this->uniqueReference('payempty');
        $emptyDepositId = $this->makeDeposit($userId, $emptyRef, '', 5000.0, 4800.0);

        $payBodyForEmpty = json_encode([
            'unique_code' => $emptyRef,
            'status' => 'Success',
            'amount' => 5000,
            'signature' => hash_hmac('sha256', $emptyRef.'|Success|5000', $paySecret),
        ]);

        $payEmpty = json_decode((string) $this->controller()->paydisiniCallback(
            $this->signedRawRequest('/paydisini/callback', $payBodyForEmpty)
        )->getContent(), true);

        $this->assertSame(['success' => false], $payEmpty);
        $this->assertSame('Pending', $this->depositRow($emptyDepositId)->status);

        // FlazPay tidak boleh menyentuh deposit gateway lain (paydisini).
        $flazRef = $this->uniqueReference('flazcross');
        $flazDepositId = $this->makeDeposit($userId, $flazRef, 'paydisini', 7000.0, 7000.0);

        $flazBody = json_encode([
            'unique_code' => $flazRef,
            'status' => 'Success',
            'amount' => 7000,
            'signature' => $this->flazpaySignature($flazRef, 'Success', '7000', $flazSecret),
        ]);

        $flazCross = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $flazBody)
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Deposit not found'], $flazCross);
        $this->assertSame('Pending', $this->depositRow($flazDepositId)->status);

        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_legacy_md5_signatures_are_rejected(): void
    {
        $paySecret = $this->effectivePaydisiniSecret();
        $flazSecret = $this->flazpaySecret();

        $userId = $this->makeUser('zz_callback_test', 2000.0);

        $payRef = $this->uniqueReference('paymd5');
        $payDepositId = $this->makeDeposit($userId, $payRef, 'paydisini', 5000.0, 4800.0);

        $payBody = json_encode([
            'unique_code' => $payRef,
            'status' => 'Success',
            'amount' => 5000,
            'signature' => md5($paySecret.$payRef.'CallbackStatus'),
        ]);

        $payResult = json_decode((string) $this->controller()->paydisiniCallback(
            $this->signedRawRequest('/paydisini/callback', $payBody)
        )->getContent(), true);

        $this->assertSame(['success' => false], $payResult);
        $this->assertSame('Pending', $this->depositRow($payDepositId)->status);

        $flazRef = $this->uniqueReference('flazmd5');
        $flazDepositId = $this->makeDeposit($userId, $flazRef, 'flazpay', 7000.0, 7000.0);

        $merchantId = $this->configValue('flazpay_merchant_id') ?? '';
        $clientId = $this->configValue('flazpay_client_id') ?? '';

        $flazBody = json_encode([
            'unique_code' => $flazRef,
            'status' => 'Success',
            'amount' => 7000,
            'signature' => md5($merchantId.$clientId.$flazSecret.$flazRef.'CallbackStatus'),
        ]);

        $flazResult = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $flazBody)
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Invalid signature'], $flazResult);
        $this->assertSame('Pending', $this->depositRow($flazDepositId)->status);

        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_flazpay_missing_or_invalid_amount_is_rejected_for_all_statuses(): void
    {
        $flazSecret = $this->flazpaySecret();

        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flaznoamt');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        foreach (['Success', 'Canceled', 'Pending'] as $status) {
            $rawBody = json_encode([
                'unique_code' => $reference,
                'status' => $status,
                'signature' => hash_hmac('sha256', $reference.'|'.$status.'|', $flazSecret),
            ]);

            // Signature raw body valid sekalipun, amount absen tetap ditolak.
            $result = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody, hash_hmac('sha256', $rawBody, $flazSecret))
            )->getContent(), true);

            $this->assertSame(['success' => false, 'message' => 'Bad payload'], $result);
        }

        $invalidBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount' => 'not-a-number',
            'signature' => hash_hmac('sha256', $reference.'|Success|not-a-number', $flazSecret),
        ]);

        $invalidResult = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $invalidBody)
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Bad payload'], $invalidResult);

        $zeroBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount' => '0',
            'signature' => hash_hmac('sha256', $reference.'|Success|0', $flazSecret),
        ]);

        $zeroResult = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $zeroBody)
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Bad payload'], $zeroResult);

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_paydisini_amount_formatted_fallback_is_normalized(): void
    {
        $secret = $this->effectivePaydisiniSecret();

        $userId = $this->makeUser('zz_callback_test', 2000.0);
        $reference = $this->uniqueReference('payfmt');
        $depositId = $this->makeDeposit($userId, $reference, 'paydisini', 5000.0, 4800.0);

        $rawBody = json_encode([
            'unique_code' => $reference,
            'status' => 'Success',
            'amount_formatted' => 'Rp 5.000',
            'signature' => hash_hmac('sha256', $reference.'|Success|5000', $secret),
        ]);

        $result = json_decode((string) $this->controller()->paydisiniCallback(
            $this->signedRawRequest('/paydisini/callback', $rawBody)
        )->getContent(), true);

        $this->assertSame(['success' => true], $result);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(6800.0, $this->userBalance($userId), 0.001);
    }

    public function test_tripay_missing_or_mismatched_amount_leaves_deposit_pending(): void
    {
        $privateKey = $this->requireConfigValue('tripay_private_key');

        $userId = $this->makeUser('zz_callback_test', 1000.0);
        $reference = $this->uniqueReference('tripayamt');
        $depositId = $this->makeDeposit($userId, $reference, 'tripay', 10000.0, 9900.0, [
            'payment_gateway_response' => json_encode(['data' => ['merchant_ref' => $reference]]),
        ]);

        $bodies = [
            ['merchant_ref' => $reference, 'status' => 'PAID'],
            ['merchant_ref' => $reference, 'status' => 'PAID', 'amount' => 9999],
            ['merchant_ref' => $reference, 'status' => 'PAID', 'amount' => 'not-a-number'],
            ['merchant_ref' => $reference, 'status' => 'EXPIRED', 'amount' => 9999],
        ];

        foreach ($bodies as $payload) {
            $rawBody = json_encode($payload);
            $signature = hash_hmac('sha256', $rawBody, $privateKey);

            $response = $this->controller()->tripay($this->tripayRequest($rawBody, $signature));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('true', $response->getContent());
            $this->assertSame('Pending', $this->depositRow($depositId)->status);
        }

        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));

        // Nested data.amount valid -> baru diselesaikan.
        $nestedBody = json_encode([
            'data' => [
                'merchant_ref' => $reference,
                'status' => 'PAID',
                'amount' => 10000,
            ],
        ]);
        $nestedSignature = hash_hmac('sha256', $nestedBody, $privateKey);

        $nestedResponse = $this->controller()->tripay($this->tripayRequest($nestedBody, $nestedSignature));

        $this->assertSame('true', $nestedResponse->getContent());
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(10900.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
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

    private function flazpaySecret(): string
    {
        return $this->requireConfigValue('flazpay_client_secret');
    }

    /**
     * Signature kanonik FlazPay: HMAC-SHA256 unique_code|status|amount
     * dengan flazpay_client_secret dari website_config fp_test_dev.
     */
    private function flazpaySignature(string $uniqueCode, string $status, string $amountRaw, string $secret): string
    {
        return hash_hmac('sha256', $uniqueCode.'|'.$status.'|'.$amountRaw, $secret);
    }

    /**
     * Request callback dengan raw body nyata (JSON/form) dan signature
     * opsional di header X-Callback-Signature.
     */
    private function signedRawRequest(
        string $uri,
        string $rawBody,
        ?string $signature = null,
        string $contentType = 'application/json'
    ): Request {
        $server = ['CONTENT_TYPE' => $contentType];

        if ($signature !== null) {
            $server['HTTP_X_CALLBACK_SIGNATURE'] = $signature;
        }

        return Request::create($uri, 'POST', [], [], [], $server, $rawBody);
    }

    private function tripayRequest(string $rawBody, string $signature, string $event = 'payment_status'): Request
    {
        return Request::create('/callback/tripay', 'POST', [], [], [], [
            'HTTP_X_CALLBACK_SIGNATURE' => $signature,
            'HTTP_X_CALLBACK_EVENT' => $event,
            'CONTENT_TYPE' => 'application/json',
        ], $rawBody);
    }

    /**
     * Pasang secret HMAC GoPay khusus test (bukan nilai produksi) sebagai
     * row website_config, lalu kembalikan nilainya untuk menghitung signature.
     */
    private function useGopayTestSecret(): string
    {
        $secret = 'zz-gopay-test-secret-'.bin2hex(random_bytes(8));
        DB::table('website_config')->updateOrInsert(
            ['name' => 'gopay_callback_secret'],
            ['value' => $secret]
        );

        return $secret;
    }

    private function snapshotGopaySecret(): void
    {
        $row = DB::table('website_config')
            ->where('name', 'gopay_callback_secret')
            ->first(['value']);

        $this->gopaySecretExisted = $row !== null;
        $this->gopaySecretOriginal = $row !== null && $row->value !== null ? (string) $row->value : null;
        $this->gopaySecretSnapshotReady = true;
    }

    private function restoreGopaySecret(): void
    {
        if (! $this->gopaySecretSnapshotReady) {
            return;
        }

        if (! $this->gopaySecretExisted) {
            DB::table('website_config')->where('name', 'gopay_callback_secret')->delete();

            return;
        }

        DB::table('website_config')->updateOrInsert(
            ['name' => 'gopay_callback_secret'],
            ['value' => $this->gopaySecretOriginal]
        );
    }

    /**
     * Request callback GoPay: payload hanya di raw body JSON (tanpa
     * parameter request) + header signature opsional.
     */
    private function gopayRequest(
        string $rawBody,
        ?string $signature = null,
        string $signatureHeader = 'HTTP_X_CALLBACK_SIGNATURE'
    ): Request {
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];

        if ($signature !== null) {
            $server[$signatureHeader] = $signature;
        }

        return Request::create('/callback/gopay', 'POST', [], [], [], $server, $rawBody);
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
