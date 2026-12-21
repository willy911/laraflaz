<?php

namespace Tests\Feature;

use App\Models\DepositMethod;
use App\Models\User;
use App\Services\Deposit\DepositCreationException;
use App\Services\Deposit\DepositCreationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji DepositCreationService langsung (route web/API belum diwiring unit ini).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — tidak pernah menulis
 * ke database lain. User disposable `zz_deposit_test` dibuat per test dan
 * selalu dibersihkan (deposit + user) di tearDown, termasuk bila test gagal.
 */
class DepositCreationTest extends TestCase
{
    private const TEST_USERNAME = 'zz_deposit_test';

    private ?User $testUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Deposit creation tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestUser();
        $this->testUser = $this->makeTestUser();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestUser();
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
            // Kebersihan data diverifikasi terpisah lewat count fp_test_dev.
        } finally {
            $this->testUser = null;
            parent::tearDown();
        }
    }

    public function test_create_pending_deposit_calls_gateway_and_stores_gateway_reference(): void
    {
        $method = $this->activeNonDirectMethod();
        $this->assertNotNull($method, 'fp_test_dev must have an active non-direct deposit method.');

        $uniqueCode = 'zz-dep-'.Str::lower(Str::random(10));

        Http::fake([
            'https://flazpay.id/*' => Http::response([
                'status' => true,
                'data' => ['unique_code' => $uniqueCode],
            ], 200),
        ]);

        $amount = max((float) $method->min_deposit, 10000.0);

        $result = app(DepositCreationService::class)->create($this->testUser, [
            'method_id' => $method->id,
            'amount' => $amount,
            'phone_number' => '081200000000',
        ]);

        $deposit = $result['deposit'];

        $this->assertSame($this->testUser->id, (int) $deposit->user_id);
        $this->assertSame((int) $method->id, (int) $deposit->deposit_method_id);
        $this->assertSame('Pending', $deposit->status);
        $this->assertGreaterThanOrEqual((float) $method->min_deposit, (float) $deposit->amount);
        $this->assertGreaterThan(0, (float) $deposit->balance);
        $this->assertNotEmpty($deposit->reference);
        $this->assertLessThanOrEqual(120, strlen((string) $deposit->reference));

        // Gateway aktif: reference mengikuti unique_code respons, URL gateway kosong -> null.
        $this->assertSame($uniqueCode, (string) $deposit->reference);
        $this->assertNull($result['redirect_url']);
        $this->assertNull($result['qrcode_url']);

        $decoded = json_decode((string) $deposit->payment_gateway_response, true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['status'] ?? false);
        $this->assertSame($uniqueCode, $decoded['data']['unique_code'] ?? null);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://flazpay.id/snap/v1/request/create') {
                return false;
            }

            // Endpoint FlazPay Snap menolak (403) request tanpa header AJAX/JSON.
            $this->assertTrue($request->hasHeader('X-Requested-With', 'XMLHttpRequest'));

            $accept = implode(',', (array) $request->header('Accept'));
            $this->assertStringContainsString('application/json', $accept);

            return true;
        });
        Http::assertSentCount(1);

        $this->assertDatabaseHas('deposit', [
            'id' => $deposit->id,
            'user_id' => $this->testUser->id,
            'status' => 'Pending',
        ]);
    }

    public function test_legacy_paydisini_deposit_method_is_normalized_to_flazpay(): void
    {
        $uniqueCode = 'zz-dep-'.Str::lower(Str::random(10));

        $methodId = (int) DB::table('deposit_method')->insertGetId([
            'name' => 'ZZ Legacy Paydisini Test',
            'type' => 'auto',
            'category' => 'other',
            'rate' => 1,
            'description' => '-',
            'min_deposit' => 1000,
            'payment_gateway' => 'paydisini',
            'payment_gateway_code' => 'ZZLEGACY',
            'status' => 1,
            'image' => null,
        ]);

        Http::fake([
            'https://flazpay.id/*' => Http::response([
                'status' => true,
                'data' => ['unique_code' => $uniqueCode],
            ], 200),
        ]);

        try {
            $result = app(DepositCreationService::class)->create($this->testUser, [
                'method_id' => $methodId,
                'amount' => 10000.0,
                'phone_number' => null,
            ]);

            $deposit = $result['deposit'];

            $this->assertSame('flazpay', trim((string) $deposit->payment_gateway));
            $this->assertSame($uniqueCode, (string) $deposit->reference);
            $this->assertSame('Pending', $deposit->status);

            Http::assertSent(fn ($request) => $request->url() === 'https://flazpay.id/snap/v1/request/create');
            Http::assertSentCount(1);
        } finally {
            DB::table('deposit')->where('user_id', $this->testUser?->id)->delete();
            DB::table('deposit_method')->where('id', $methodId)->delete();
        }
    }

    public function test_second_create_is_rejected_while_pending_exists(): void
    {
        $method = $this->activeNonDirectMethod();
        $amount = max((float) $method->min_deposit, 10000.0);
        $uniqueCode = 'zz-dep-'.Str::lower(Str::random(10));

        Http::fake([
            'https://flazpay.id/*' => Http::response([
                'status' => true,
                'data' => ['unique_code' => $uniqueCode],
            ], 200),
        ]);

        $service = app(DepositCreationService::class);
        $first = $service->create($this->testUser, [
            'method_id' => $method->id,
            'amount' => $amount,
            'phone_number' => null,
        ]);

        $this->assertSame($uniqueCode, (string) $first['deposit']->reference);

        try {
            $service->create($this->testUser, [
                'method_id' => $method->id,
                'amount' => $amount,
                'phone_number' => null,
            ]);
            $this->fail('Expected DepositCreationException for a second Pending deposit.');
        } catch (DepositCreationException $e) {
            $this->assertStringContainsString('Anda memiliki deposit Pending #'.$first['deposit']->id, $e->getMessage());
            $this->assertStringContainsString('selesaikan atau batalkan terlebih dahulu', $e->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_amount_below_minimum_is_rejected(): void
    {
        $method = $this->activeNonDirectMethod();
        $this->assertGreaterThan(1, (float) $method->min_deposit);

        Http::fake();

        try {
            app(DepositCreationService::class)->create($this->testUser, [
                'method_id' => $method->id,
                'amount' => (float) $method->min_deposit - 1,
                'phone_number' => null,
            ]);
            $this->fail('Expected DepositCreationException for amount below minimum.');
        } catch (DepositCreationException $e) {
            $this->assertStringContainsString('Jumlah deposit minimal', $e->getMessage());
        }

        $this->assertSame(0, DB::table('deposit')->where('user_id', $this->testUser->id)->count());
        Http::assertNothingSent();
    }

    public function test_direct_or_missing_method_is_rejected(): void
    {
        Http::fake();

        $service = app(DepositCreationService::class);

        $direct = DepositMethod::query()->where('type', 'direct')->orderBy('id')->first();

        if ($direct) {
            try {
                $service->create($this->testUser, [
                    'method_id' => $direct->id,
                    'amount' => 10000,
                    'phone_number' => null,
                ]);
                $this->fail('Expected DepositCreationException for a direct method.');
            } catch (DepositCreationException $e) {
                $this->assertSame('Metode deposit tidak tersedia', $e->getMessage());
            }
        }

        $missingId = ((int) DepositMethod::query()->max('id')) + 100000;

        try {
            $service->create($this->testUser, [
                'method_id' => $missingId,
                'amount' => 10000,
                'phone_number' => null,
            ]);
            $this->fail('Expected DepositCreationException for a missing method.');
        } catch (DepositCreationException $e) {
            $this->assertSame('Metode deposit tidak tersedia', $e->getMessage());
        }

        $this->assertSame(0, DB::table('deposit')->where('user_id', $this->testUser->id)->count());
        Http::assertNothingSent();
    }

    public function test_store_redirects_to_gateway_url_when_redirect_url_present(): void
    {
        $method = $this->activeNonDirectMethod();
        $this->assertNotNull($method, 'fp_test_dev must have an active non-direct deposit method.');
        // Baris DB legacy (paydisini) dinormalisasi ke gateway kanonik flazpay.
        $this->assertSame('flazpay', DepositMethod::normalizeGateway($method->payment_gateway));

        $uniqueCode = 'zz-dep-'.Str::lower(Str::random(10));
        $gatewayUrl = 'https://pay.example.test/checkout/zz-gateway';

        Http::fake([
            'https://flazpay.id/*' => Http::response([
                'status' => true,
                'data' => [
                    'unique_code' => $uniqueCode,
                    'redirect_url' => $gatewayUrl,
                ],
            ], 200),
        ]);

        $amount = max((float) $method->min_deposit, 10000.0);

        $response = $this->actingAs($this->testUser)->post('/deposit', [
            'method_id' => $method->id,
            'amount' => $amount,
            'phone_number' => '081200000000',
        ]);

        $response->assertRedirect($gatewayUrl);
        $response->assertSessionHas('responseSuccess', 'Deposit berhasil dibuat. Silakan selesaikan pembayaran.');

        $deposit = DB::table('deposit')
            ->where('user_id', $this->testUser->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($deposit, 'deposit row must exist after POST /deposit.');
        $this->assertSame('Pending', $deposit->status);
        $this->assertSame((int) $method->id, (int) $deposit->deposit_method_id);
        $this->assertSame($uniqueCode, (string) $deposit->reference);
    }

    public function test_store_returns_inertia_location_for_gateway_redirect(): void
    {
        $method = $this->activeNonDirectMethod();
        $this->assertNotNull($method, 'fp_test_dev must have an active non-direct deposit method.');
        // Baris DB legacy (paydisini) dinormalisasi ke gateway kanonik flazpay.
        $this->assertSame('flazpay', DepositMethod::normalizeGateway($method->payment_gateway));

        $uniqueCode = 'zz-dep-'.Str::lower(Str::random(10));
        $gatewayUrl = 'https://pay.example.test/checkout/zz-gateway';

        Http::fake([
            'https://flazpay.id/*' => Http::response([
                'status' => true,
                'data' => [
                    'unique_code' => $uniqueCode,
                    'redirect_url' => $gatewayUrl,
                ],
            ], 200),
        ]);

        $amount = max((float) $method->min_deposit, 10000.0);

        $response = $this->actingAs($this->testUser)
            ->withHeaders(['X-Inertia' => 'true'])
            ->post('/deposit', [
                'method_id' => $method->id,
                'amount' => $amount,
                'phone_number' => '081200000000',
            ]);

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Location', $gatewayUrl);
        $response->assertSessionHas('responseSuccess', 'Deposit berhasil dibuat. Silakan selesaikan pembayaran.');

        $deposit = DB::table('deposit')
            ->where('user_id', $this->testUser->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($deposit, 'deposit row must exist after POST /deposit.');
        $this->assertSame('Pending', $deposit->status);
        $this->assertSame((int) $method->id, (int) $deposit->deposit_method_id);
        $this->assertSame($uniqueCode, (string) $deposit->reference);
    }

    public function test_preassigned_reference_is_long_random_and_sent_to_gateway(): void
    {
        $method = $this->activeNonDirectMethod();
        $this->assertNotNull($method, 'fp_test_dev must have an active non-direct deposit method.');

        // Respons gateway tanpa unique_code -> reference pra-assign dipakai.
        Http::fake([
            'https://flazpay.id/*' => Http::response([
                'status' => true,
                'data' => [],
            ], 200),
        ]);

        $amount = max((float) $method->min_deposit, 10000.0);

        $result = app(DepositCreationService::class)->create($this->testUser, [
            'method_id' => $method->id,
            'amount' => $amount,
            'phone_number' => '081200000000',
        ]);

        $reference = (string) $result['deposit']->reference;

        $this->assertGreaterThanOrEqual(24, strlen($reference));
        $this->assertLessThanOrEqual(120, strlen($reference));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', $reference);

        Http::assertSent(function ($request) use ($reference) {
            if ($request->url() !== 'https://flazpay.id/snap/v1/request/create') {
                return false;
            }

            return ($request->data()['unique_code'] ?? null) === $reference;
        });
        Http::assertSentCount(1);
    }

    public function test_duplicate_gateway_reference_is_rejected(): void
    {
        $method = $this->activeNonDirectMethod();
        $this->assertNotNull($method, 'fp_test_dev must have an active non-direct deposit method.');

        $existingReference = 'ZZ-DUP-'.Str::upper(Str::random(16));
        $now = now()->toDateTimeString();

        // Deposit lain (status final agar limit Pending tidak memblokir).
        DB::table('deposit')->insert([
            'user_id' => $this->testUser->id,
            'deposit_method_id' => $method->id,
            'amount' => 1,
            'balance' => 0,
            'status' => 'Success',
            'payment_gateway' => 'flazpay',
            'reference' => $existingReference,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Http::fake([
            'https://flazpay.id/*' => Http::response([
                'status' => true,
                'data' => ['unique_code' => $existingReference],
            ], 200),
        ]);

        $amount = max((float) $method->min_deposit, 10000.0);

        try {
            app(DepositCreationService::class)->create($this->testUser, [
                'method_id' => $method->id,
                'amount' => $amount,
                'phone_number' => '081200000000',
            ]);
            $this->fail('Expected DepositCreationException for duplicate gateway reference.');
        } catch (DepositCreationException $e) {
            $this->assertStringContainsString('CODE A400', $e->getMessage());
        }

        $this->assertSame(1, DB::table('deposit')->where('user_id', $this->testUser->id)->count());
        Http::assertSentCount(1);
    }

    public function test_gateway_reference_is_trimmed_and_capped_at_120_chars(): void
    {
        $method = $this->activeNonDirectMethod();
        $this->assertNotNull($method, 'fp_test_dev must have an active non-direct deposit method.');

        $paddedReference = '   zz-dep-'.Str::lower(Str::random(140)).'   ';
        $expectedReference = substr(trim($paddedReference), 0, 120);

        Http::fake([
            'https://flazpay.id/*' => Http::response([
                'status' => true,
                'data' => ['unique_code' => $paddedReference],
            ], 200),
        ]);

        $amount = max((float) $method->min_deposit, 10000.0);

        $result = app(DepositCreationService::class)->create($this->testUser, [
            'method_id' => $method->id,
            'amount' => $amount,
            'phone_number' => '081200000000',
        ]);

        $this->assertSame($expectedReference, (string) $result['deposit']->reference);
        $this->assertLessThanOrEqual(120, strlen((string) $result['deposit']->reference));
    }

    private function activeNonDirectMethod(): ?DepositMethod
    {
        return DepositMethod::query()
            ->where('status', 1)
            ->where('type', '!=', 'direct')
            ->orderBy('id')
            ->first();
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();

        $user = new User;
        $user->forceFill([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make('deposit-test-password'),
            'full_name' => 'Deposit Test',
            'email' => self::TEST_USERNAME.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000000',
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

    private function cleanupTestUser(): void
    {
        $ids = DB::table('user')->where('username', self::TEST_USERNAME)->pluck('id');

        if ($ids->isNotEmpty()) {
            DB::table('deposit')->whereIn('user_id', $ids)->delete();
            DB::table('user')->whereIn('id', $ids)->delete();
        }

        $this->testUser = null;
    }
}
