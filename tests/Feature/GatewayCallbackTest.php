<?php

namespace Tests\Feature;

use App\Http\Controllers\Callback\GatewayCallbackController;
use App\Services\Payment\DepositCompletionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Feature test callback gateway (Tripay, GoPay, FlazPay).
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
    private const FLAZPAY_CONFIG_KEYS = [
        'flazpay_merchant_id',
        'flazpay_client_id',
        'flazpay_client_secret',
    ];

    private int $depositMethodId;

    private bool $gopaySecretSnapshotReady = false;

    private bool $gopaySecretExisted = false;

    private ?string $gopaySecretOriginal = null;

    private bool $flazpayConfigSnapshotReady = false;

    /**
     * @var array<string, array{existed: bool, value: ?string}>
     */
    private array $flazpayConfigSnapshot = [];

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
        $this->snapshotFlazpayConfig();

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
            $this->restoreFlazpayConfig();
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

    public function test_tripay_paid_credits_referral_keyed_by_owner_user_id(): void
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

        // Kunci baru T-04: user_refferal_id = deposit.user_id (pemilik
        // deposit), bukan deposit.id.
        DB::table('user_refferal')->insert([
            'user_id' => $referralUserId,
            'user_refferal_id' => $ownerId,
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
    // (b) FlazPay — Notif::flazpay() kontrak legacy nyata
    // ------------------------------------------------------------------

    public function test_notif_flazpay_paid_credits_once_and_redacts_client_secret(): void
    {
        $config = $this->flazpayConfig();
        $userId = $this->makeUser('zz_callback_test', 3000.0);

        $reference = $this->uniqueReference('flazok');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        // Payload nyata: mid/client_id/client_secret/pay_id/unique_code/
        // status/amount/signature MD5 baru yang mengikat status + amount.
        $rawBody = json_encode($this->flazpayPayload($reference, 'paid', [
            'amount' => 7000,
        ]));

        $response = $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $rawBody)
        );
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
        $this->assertStringNotContainsString($config['client_secret'], (string) $response->getContent());

        // Callback tersimpan tanpa client_secret (nilai maupun key).
        $stored = (string) $this->depositRow($depositId)->payment_gateway_callback;
        $this->assertNotSame('', $stored);
        $this->assertStringContainsString($reference, $stored);
        $this->assertStringNotContainsString($config['client_secret'], $stored);

        $storedDecoded = json_decode($stored, true);
        $this->assertIsArray($storedDecoded);
        $this->assertArrayNotHasKey('client_secret', $storedDecoded);
        $this->assertArrayNotHasKey('clientSecret', $storedDecoded);
        $this->assertSame('paid', $storedDecoded['status'] ?? null);

        // Callback paid diulang (retry gateway): idempotent.
        $retryBody = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $rawBody)
        )->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Already finalized'], $retryBody);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_failed_and_expired_cancel_pending_without_credit(): void
    {
        $config = $this->flazpayConfig();
        $userId = $this->makeUser('zz_callback_test', 3000.0);

        $cases = [
            ['status' => 'failed', 'prefix' => 'flazfail', 'amount' => 7000.0],
            ['status' => 'EXPIRED', 'prefix' => 'flazexp', 'amount' => 8000.0],
        ];

        foreach ($cases as $case) {
            $reference = $this->uniqueReference($case['prefix']);
            $depositId = $this->makeDeposit(
                $userId,
                $reference,
                'flazpay',
                $case['amount'],
                $case['amount']
            );

            // failed/expired boleh tanpa amount di payload (signature
            // mengikat amount token ''); cancel memakai fallback deposit.amount.
            $rawBody = json_encode($this->flazpayPayload($reference, $case['status']));

            $body = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody)
            )->getContent(), true);

            $this->assertSame(['success' => true, 'message' => 'Deposit canceled'], $body);
            $row = $this->depositRow($depositId);
            $this->assertSame('Canceled', $row->status);
            $this->assertNotEmpty($row->payment_gateway_callback);
            $this->assertStringNotContainsString(
                $config['client_secret'],
                (string) $row->payment_gateway_callback
            );

            // Retry status batal yang sama: sudah final, tidak error.
            $retryBody = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody)
            )->getContent(), true);

            $this->assertSame(['success' => true, 'message' => 'Already finalized'], $retryBody);
            $this->assertSame('Canceled', $this->depositRow($depositId)->status);
        }

        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_invalid_signature_or_credentials_leaves_deposit_pending(): void
    {
        $config = $this->flazpayConfig();
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazbad');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $cases = [
            'random signature' => $this->flazpayPayload($reference, 'paid', [
                'amount' => 7000,
                'signature' => 'invalid-signature-for-test',
            ]),
            'signature with wrong secret' => $this->flazpayPayload($reference, 'paid', [
                'amount' => 7000,
                'signature' => $this->flazpaySignature(
                    $reference,
                    $config,
                    'paid',
                    '7000',
                    'zz-wrong-secret'
                ),
            ]),
            'legacy HMAC signature' => $this->flazpayPayload($reference, 'paid', [
                'amount' => 7000,
                'signature' => hash_hmac(
                    'sha256',
                    $reference.'|paid|7000',
                    $config['client_secret']
                ),
            ]),
            'legacy MD5 signature without status/amount' => $this->flazpayPayload($reference, 'paid', [
                'amount' => 7000,
                'signature' => md5(
                    $config['merchant_id'].$config['client_id'].$config['client_secret']
                    .$reference.'CallbackStatus'
                ),
            ]),
            'payload mid mismatch' => $this->flazpayPayload($reference, 'paid', [
                'amount' => 7000,
                'mid' => 'zz-wrong-mid',
            ]),
            'payload client_id mismatch' => $this->flazpayPayload($reference, 'paid', [
                'amount' => 7000,
                'client_id' => 'zz-wrong-client',
            ]),
            'payload client_secret mismatch' => $this->flazpayPayload($reference, 'paid', [
                'amount' => 7000,
                'client_secret' => 'zz-wrong-client-secret',
            ]),
        ];

        foreach ($cases as $label => $payload) {
            $body = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', json_encode($payload))
            )->getContent(), true);

            $this->assertSame(
                ['success' => false, 'message' => 'Invalid signature'],
                $body,
                $label
            );
        }

        // Signature absen (tanpa header) -> Invalid signature.
        $withoutSignature = $this->flazpayPayload($reference, 'paid', ['amount' => 7000]);
        unset($withoutSignature['signature']);

        $noSignatureBody = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', json_encode($withoutSignature))
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Invalid signature'], $noSignatureBody);

        // Field wajib hilang -> Bad payload.
        $withoutMid = $this->flazpayPayload($reference, 'paid', ['amount' => 7000]);
        unset($withoutMid['mid']);

        $noMidBody = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', json_encode($withoutMid))
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Bad payload'], $noMidBody);

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_missing_or_invalid_config_fails_closed(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazcfg');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $rawBody = json_encode($this->flazpayPayload($reference, 'paid', ['amount' => 7000]));

        foreach (self::FLAZPAY_CONFIG_KEYS as $key) {
            DB::table('website_config')->updateOrInsert(
                ['name' => $key],
                ['value' => '']
            );

            $emptyBody = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody)
            )->getContent(), true);

            $this->assertSame(
                ['success' => false, 'message' => 'Invalid signature'],
                $emptyBody,
                $key.' empty'
            );

            DB::table('website_config')->where('name', $key)->delete();

            $missingBody = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody)
            )->getContent(), true);

            $this->assertSame(
                ['success' => false, 'message' => 'Invalid signature'],
                $missingBody,
                $key.' missing'
            );

            $this->restoreFlazpayConfig();
        }

        // Config non-kosong tetapi merchant id tidak cocok dengan payload.
        DB::table('website_config')->updateOrInsert(
            ['name' => 'flazpay_merchant_id'],
            ['value' => 'zz-invalid-merchant']
        );

        $mismatchBody = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $rawBody)
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Invalid signature'], $mismatchBody);
        $this->restoreFlazpayConfig();

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_optional_fields_and_uppercase_signature_are_accepted(): void
    {
        $config = $this->flazpayConfig();
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazopt');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 9000.0, 8500.0);

        // Tanpa pay_id dan tanpa client_secret; paid membawa amount yang
        // cocok; signature MD5 kontrak baru uppercase tetap sah
        // (perbandingan case-insensitive).
        $rawBody = json_encode([
            'mid' => $config['merchant_id'],
            'client_id' => $config['client_id'],
            'unique_code' => $reference,
            'status' => 'paid',
            'amount' => '9000',
            'signature' => strtoupper($this->flazpaySignature($reference, $config, 'paid', '9000')),
        ]);

        $body = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $rawBody)
        )->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        // Yang dikredit deposit.balance (8500), bukan deposit.amount (9000).
        $this->assertEqualsWithDelta(11500.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_form_urlencoded_callback_is_accepted(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazform');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $rawBody = http_build_query($this->flazpayPayload($reference, 'paid', ['amount' => 7000]));

        $response = $this->controller()->notifFlazpay($this->signedRawRequest(
            '/notif/flazpay',
            $rawBody,
            null,
            'application/x-www-form-urlencoded'
        ));
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_paid_amount_is_reconciled_when_present(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazamt');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $rejected = [
            ['overrides' => ['amount' => '6999'], 'message' => 'Amount mismatch'],
            ['overrides' => ['amount' => 'not-a-number'], 'message' => 'Bad payload'],
            ['overrides' => ['amount' => '0'], 'message' => 'Bad payload'],
            ['overrides' => ['amount_formatted' => 'Rp 6.999'], 'message' => 'Amount mismatch'],
            ['overrides' => ['amount_formated' => 'bukan angka'], 'message' => 'Bad payload'],
        ];

        foreach ($rejected as $case) {
            $rawBody = json_encode($this->flazpayPayload($reference, 'paid', $case['overrides']));

            $body = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody)
            )->getContent(), true);

            $this->assertSame(
                ['success' => false, 'message' => $case['message']],
                $body,
                json_encode($case['overrides'])
            );
        }

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));

        // Amount cocok (format formatted) -> diproses.
        $matchingBody = json_encode($this->flazpayPayload($reference, 'paid', [
            'amount_formatted' => 'Rp 7.000',
        ]));

        $matching = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $matchingBody)
        )->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $matching);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_unknown_or_legacy_statuses_are_rejected(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazstatus');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        foreach (['weird', 'Success', 'Canceled', 'Pending', 'PAID_OTHER'] as $status) {
            $rawBody = json_encode($this->flazpayPayload($reference, $status));

            $body = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody)
            )->getContent(), true);

            $this->assertSame(
                ['success' => false, 'message' => 'Unknown status'],
                $body,
                $status
            );
        }

        // Status kosong -> Bad payload.
        $emptyStatusBody = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', json_encode($this->flazpayPayload($reference, '')))
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Bad payload'], $emptyStatusBody);

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_payload_ignores_query_params(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazquery');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $rawBody = json_encode($this->flazpayPayload($reference, 'paid', ['amount' => 7000]));

        // Query string menyimpang; payload tetap hanya dari raw body.
        $uri = '/notif/flazpay?unique_code='.urlencode($this->uniqueReference('other'))
            .'&status=failed&mid=zz-other&client_id=zz-other&signature=zz-other';

        $body = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest($uri, $rawBody)
        )->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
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

        // Tanpa field reference: identifier order_id cukup, tetapi amount
        // wajib ada dan cocok dengan deposit.
        $rawBody = json_encode(['order_id' => $reference, 'amount' => $amount]);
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

    public function test_gopay_missing_amount_is_rejected(): void
    {
        $secret = $this->useGopayTestSecret();

        $userId = $this->makeUser('zz_callback_test', 4000.0);
        $amount = random_int(900000, 999999);
        $reference = $this->uniqueReference('gopaynoamt');
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, (float) ($amount - 500));

        $payloads = [
            'reference only' => ['reference' => $reference],
            'order_id only' => ['order_id' => $reference],
            'merchant_ref only' => ['merchant_ref' => $reference],
        ];

        foreach ($payloads as $label => $payload) {
            $rawBody = json_encode($payload);
            $response = $this->controller()->gopay(
                $this->gopayRequest($rawBody, hash_hmac('sha256', $rawBody, $secret))
            );

            $this->assertSame(400, $response->getStatusCode(), $label);
            $this->assertSame(
                ['status' => 'error', 'message' => 'invalid amount'],
                json_decode((string) $response->getContent(), true),
                $label
            );
        }

        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(4000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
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
        $depositId = $this->makeDeposit($userId, $reference, 'tripay', (float) $amount, (float) ($amount - 500));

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
    // (e) Keamanan callback T-02/T-03/T5: binding status+amount, nominal, gateway
    // ------------------------------------------------------------------

    public function test_notif_flazpay_amount_mismatch_is_rejected_without_changing_status(): void
    {
        $userId = $this->makeUser('zz_callback_test', 2000.0);

        $flazRef = $this->uniqueReference('flazmismatch');
        $flazDepositId = $this->makeDeposit($userId, $flazRef, 'flazpay', 7000.0, 7000.0);

        $flazBody = json_encode($this->flazpayPayload($flazRef, 'paid', ['amount' => '6999']));

        $flazBodyDecoded = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $flazBody)
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Amount mismatch'], $flazBodyDecoded);
        $flazRow = $this->depositRow($flazDepositId);
        $this->assertSame('Pending', $flazRow->status);
        $this->assertNull($flazRow->payment_gateway_callback);

        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_failed_signature_cannot_be_reused_for_paid(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazcrossstatus');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $failedPayload = $this->flazpayPayload($reference, 'failed', ['amount' => 7000]);
        $paidPayload = $this->flazpayPayload($reference, 'paid', [
            'amount' => 7000,
            'signature' => $failedPayload['signature'],
        ]);

        $body = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', json_encode($paidPayload))
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Invalid signature'], $body);

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_signature_bound_to_amount_rejects_other_amount(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazcrossamount');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        // Signature sah untuk amount 6999; payload diubah ke amount 7000
        // (yang cocok dengan deposit) -> tetap ditolak.
        $signedForA = $this->flazpayPayload($reference, 'paid', ['amount' => 6999]);
        $payloadB = $this->flazpayPayload($reference, 'paid', [
            'amount' => 7000,
            'signature' => $signedForA['signature'],
        ]);

        $body = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', json_encode($payloadB))
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Invalid signature'], $body);

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_paid_without_amount_is_rejected(): void
    {
        $config = $this->flazpayConfig();
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazpaidnoamt');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $payload = $this->flazpayPayload($reference, 'paid');

        // Signature memang sah untuk status paid + amount token kosong.
        $this->assertSame(
            $this->flazpaySignature($reference, $config, 'paid', ''),
            $payload['signature']
        );

        $body = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', json_encode($payload))
        )->getContent(), true);

        $this->assertSame(['success' => false, 'message' => 'Bad payload'], $body);

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    public function test_notif_flazpay_raw_body_hmac_header_is_accepted(): void
    {
        $config = $this->flazpayConfig();

        foreach ([true, false] as $withPrefix) {
            $username = 'zz_callback_test_'.($withPrefix ? 'pref' : 'plain');
            $userId = $this->makeUser($username, 3000.0);
            $reference = $this->uniqueReference($withPrefix ? 'flazrawpref' : 'flazraw');
            $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

            $payload = $this->flazpayPayload($reference, 'paid', ['amount' => 7000]);
            unset($payload['signature']);
            $rawBody = json_encode($payload);

            $signature = hash_hmac('sha256', $rawBody, $config['client_secret']);

            if ($withPrefix) {
                $signature = 'sha256='.$signature;
            }

            $body = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody, $signature)
            )->getContent(), true);

            $this->assertSame(
                ['success' => true, 'message' => 'Deposit success processed once'],
                $body,
                'prefix='.($withPrefix ? 'yes' : 'no')
            );
            $this->assertSame('Success', $this->depositRow($depositId)->status);
            $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
            $this->assertSame(1, $this->depositLogCount($userId));
        }
    }

    public function test_flazpay_structured_hmac_signature_is_accepted(): void
    {
        $config = $this->flazpayConfig();
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazhmacok');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        $rawBody = json_encode([
            'mid' => $config['merchant_id'],
            'client_id' => $config['client_id'],
            'unique_code' => $reference,
            'status' => 'paid',
            'amount' => 7000,
            'signature' => hash_hmac(
                'sha256',
                $config['merchant_id'].'|'.$config['client_id'].'|'.$reference
                .'|paid|7000|CallbackStatus',
                $config['client_secret']
            ),
        ]);

        $body = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $rawBody)
        )->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_callback_gateway_filter_has_no_empty_fallback(): void
    {
        $userId = $this->makeUser('zz_callback_test', 2000.0);

        // FlazPay tidak boleh menyentuh deposit gateway lain (tripay),
        // deposit gateway kosong '', maupun gateway lama 'paydisini'
        // (sekarang bukan gateway aktif).
        $rejectedGateways = [
            'tripay' => 'flazcross',
            '' => 'flazempty',
            'paydisini' => 'flazlegacy',
        ];

        foreach ($rejectedGateways as $gateway => $prefix) {
            $reference = $this->uniqueReference($prefix);
            $depositId = $this->makeDeposit($userId, $reference, $gateway, 7000.0, 7000.0);
            $rawBody = json_encode($this->flazpayPayload($reference, 'paid', ['amount' => 7000]));

            $body = json_decode((string) $this->controller()->notifFlazpay(
                $this->signedRawRequest('/notif/flazpay', $rawBody)
            )->getContent(), true);

            $this->assertSame(
                ['success' => false, 'message' => 'Deposit not found'],
                $body,
                'Gateway '.($gateway === '' ? '(kosong)' : $gateway)
            );

            $row = $this->depositRow($depositId);
            $this->assertSame('Pending', $row->status);
            $this->assertNull($row->payment_gateway_callback);
        }

        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));

        // FlazPay menerima deposit gateway flazpay.
        $flazRef = $this->uniqueReference('flazcompat');
        $flazDepositId = $this->makeDeposit($userId, $flazRef, 'flazpay', 3000.0, 3000.0);

        $flazBody = json_encode($this->flazpayPayload($flazRef, 'paid', ['amount' => 3000]));

        $flazCompat = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $flazBody)
        )->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $flazCompat);
        $this->assertSame('Success', $this->depositRow($flazDepositId)->status);

        $this->assertEqualsWithDelta(5000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_flazpay_md5_contract_formula_binds_status_and_amount(): void
    {
        $config = $this->flazpayConfig();

        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flazmd5ok');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        // Formula MD5 baru: status + amount ikut ditandatangani.
        $rawBody = json_encode([
            'mid' => $config['merchant_id'],
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'pay_id' => 'zz-pay-'.bin2hex(random_bytes(4)),
            'unique_code' => $reference,
            'status' => 'paid',
            'amount' => 7000,
            'signature' => md5(
                $config['merchant_id'].$config['client_id'].$config['client_secret']
                .$reference.'paid'.'7000'.'CallbackStatus'
            ),
        ]);

        $body = json_decode((string) $this->controller()->notifFlazpay(
            $this->signedRawRequest('/notif/flazpay', $rawBody)
        )->getContent(), true);

        $this->assertSame(['success' => true, 'message' => 'Deposit success processed once'], $body);
        $this->assertSame('Success', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(10000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    public function test_flazpay_present_but_invalid_amount_is_bad_payload_for_all_statuses(): void
    {
        $userId = $this->makeUser('zz_callback_test', 3000.0);
        $reference = $this->uniqueReference('flaznoamt');
        $depositId = $this->makeDeposit($userId, $reference, 'flazpay', 7000.0, 7000.0);

        foreach (['paid', 'failed', 'expired'] as $status) {
            foreach (['not-a-number', '0'] as $amount) {
                $rawBody = json_encode($this->flazpayPayload($reference, $status, [
                    'amount' => $amount,
                ]));

                $result = json_decode((string) $this->controller()->notifFlazpay(
                    $this->signedRawRequest('/notif/flazpay', $rawBody)
                )->getContent(), true);

                $this->assertSame(
                    ['success' => false, 'message' => 'Bad payload'],
                    $result,
                    $status.' amount='.$amount
                );
            }
        }

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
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
     * Kredensial FlazPay dari website_config fp_test_dev.
     *
     * @return array{merchant_id: string, client_id: string, client_secret: string}
     */
    private function flazpayConfig(): array
    {
        return [
            'merchant_id' => $this->requireConfigValue('flazpay_merchant_id'),
            'client_id' => $this->requireConfigValue('flazpay_client_id'),
            'client_secret' => $this->requireConfigValue('flazpay_client_secret'),
        ];
    }

    /**
     * Signature FlazPay kontrak baru (MD5 mengikat status + amount):
     * md5(merchant_id . client_id . client_secret . unique_code .
     * statusToken . amountToken . 'CallbackStatus').
     *
     * @param  array{merchant_id: string, client_id: string, client_secret: string}  $config
     */
    private function flazpaySignature(
        string $uniqueCode,
        array $config,
        string $status = 'paid',
        string $amountToken = '',
        ?string $signatureSecret = null
    ): string {
        return md5(
            $config['merchant_id']
            .$config['client_id']
            .($signatureSecret ?? $config['client_secret'])
            .$uniqueCode
            .trim($status)
            .$amountToken
            .'CallbackStatus'
        );
    }

    /**
     * Token amount mentah payload FlazPay untuk binding signature: `amount`
     * trimmed bila ada, fallback digit `amount_formatted`/`amount_formated`;
     * '' bila tidak ada.
     *
     * @param  array<string, mixed>  $payload
     */
    private function flazpayPayloadAmountToken(array $payload): string
    {
        $amount = $payload['amount'] ?? null;

        if ($amount !== null) {
            if (! is_scalar($amount) || is_bool($amount)) {
                return '';
            }

            return trim((string) $amount);
        }

        $formatted = $payload['amount_formatted'] ?? ($payload['amount_formated'] ?? null);

        if ($formatted !== null) {
            if (! is_scalar($formatted) || is_bool($formatted)) {
                return '';
            }

            $digits = preg_replace('/[^0-9]/', '', (string) $formatted);

            return is_string($digits) ? $digits : '';
        }

        return '';
    }

    /**
     * Payload callback FlazPay nyata (mid, client_id, client_secret,
     * pay_id, unique_code, status, signature). Overrides dipakai untuk
     * kasus negatif; signature default selalu dihitung dari config dan
     * mengikat status + amount payload (token '' bila amount tidak ada).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function flazpayPayload(string $uniqueCode, string $status = 'paid', array $overrides = []): array
    {
        $config = $this->flazpayConfig();

        $payload = array_merge([
            'mid' => $config['merchant_id'],
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'pay_id' => 'zz-pay-'.bin2hex(random_bytes(4)),
            'unique_code' => $uniqueCode,
            'status' => $status,
        ], $overrides);

        if (! array_key_exists('signature', $overrides)) {
            $payload['signature'] = $this->flazpaySignature(
                (string) $payload['unique_code'],
                $config,
                (string) $payload['status'],
                $this->flazpayPayloadAmountToken($payload)
            );
        }

        return $payload;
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

    private function snapshotFlazpayConfig(): void
    {
        $this->flazpayConfigSnapshot = [];

        foreach (self::FLAZPAY_CONFIG_KEYS as $key) {
            $row = DB::table('website_config')
                ->where('name', $key)
                ->first(['value']);

            $this->flazpayConfigSnapshot[$key] = [
                'existed' => $row !== null,
                'value' => $row !== null && $row->value !== null ? (string) $row->value : null,
            ];
        }

        $this->flazpayConfigSnapshotReady = true;
    }

    private function restoreFlazpayConfig(): void
    {
        if (! $this->flazpayConfigSnapshotReady) {
            return;
        }

        foreach ($this->flazpayConfigSnapshot as $key => $snapshot) {
            if (! $snapshot['existed']) {
                DB::table('website_config')->where('name', $key)->delete();

                continue;
            }

            DB::table('website_config')->updateOrInsert(
                ['name' => $key],
                ['value' => $snapshot['value']]
            );
        }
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

        // Referral kini dikunci ke user_id pemilik deposit (dan baris fixture
        // memakai user_id penerima bonus) — hapus keduanya.
        DB::table('user_refferal')->whereIn('user_id', $userIds)->delete();
        DB::table('user_refferal')->whereIn('user_refferal_id', $userIds)->delete();
        DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        DB::table('deposit')->whereIn('user_id', $userIds)->delete();
        DB::table('user')->whereIn('id', $userIds)->delete();
    }
}
