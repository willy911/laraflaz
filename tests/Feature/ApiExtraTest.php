<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LegacyApiController;
use App\Http\Controllers\Api\LegacyApiExtraController;
use App\Models\User;
use App\Support\LegacyCrypto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji sisa endpoint publik CI `Api`: regenerate, documentation,
 * documentationv2, v2 — lewat controller langsung (route diwiring mandor).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev pada proses — test SKIP
 * bila bukan, dan MENGASSERT nama database terpilih. Test membuat user
 * disposable `zz_api_extra_test` beserta log terkait dan SELALU
 * membersihkannya di tearDown, termasuk bila test gagal.
 */
class ApiExtraTest extends TestCase
{
    private const TEST_USERNAME = 'zz_api_extra_test';

    private const OLD_API_KEY = '0123456789abcdef0123456789abcdef';

    private ?User $testUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ApiExtra tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestUser();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestUser();
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
        } finally {
            $this->testUser = null;
            parent::tearDown();
        }
    }

    public function test_regenerate_with_valid_credentials_rotates_the_api_key(): void
    {
        $user = $this->makeTestUser();
        $secretKey = LegacyCrypto::encrypt((string) $user->id);

        $response = app(LegacyApiExtraController::class)->regenerate(
            Request::create('/api/regenerate', 'GET', [
                'secret_key' => $secretKey,
                'api_key' => self::OLD_API_KEY,
            ])
        );

        $this->assertInstanceOf(JsonResponse::class, $response);
        $data = $response->getData(true);

        $this->assertSame('alert', $data['type'] ?? null);
        $this->assertSame('API Key berhasil dibuat ulang.', $data['msg'] ?? null);
        $newApiKey = $data['result'] ?? null;
        $this->assertIsString($newApiKey);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $newApiKey);
        $this->assertNotSame(self::OLD_API_KEY, $newApiKey);

        $stored = DB::table('user')->where('id', $user->id)->value('api_key');
        $this->assertSame($newApiKey, $stored, 'api_key di DB harus menjadi kunci baru.');

        // Kunci lama tidak lagi diterima profile; kunci baru diterima.
        $oldProfile = app(LegacyApiController::class)->profile(
            Request::create('/api/profile', 'POST', [
                'secret_key' => $secretKey,
                'api_key' => self::OLD_API_KEY,
            ])
        );
        $this->assertSame(
            ['status' => false, 'data' => 'Secret key atau API key salah'],
            $oldProfile->getData(true)
        );

        $newProfile = app(LegacyApiController::class)->profile(
            Request::create('/api/profile', 'POST', [
                'secret_key' => $secretKey,
                'api_key' => $newApiKey,
            ])
        );
        $newProfileData = $newProfile->getData(true);
        $this->assertTrue($newProfileData['status'] ?? false);
        $this->assertSame(self::TEST_USERNAME, $newProfileData['data']['username'] ?? null);
    }

    public function test_regenerate_with_wrong_secret_does_not_change_the_api_key(): void
    {
        $user = $this->makeTestUser();
        $wrongSecret = LegacyCrypto::encrypt('999999999');

        $response = app(LegacyApiExtraController::class)->regenerate(
            Request::create('/api/regenerate', 'GET', [
                'secret_key' => $wrongSecret,
                'api_key' => self::OLD_API_KEY,
            ])
        );

        $this->assertSame(
            ['status' => false, 'data' => 'Secret key salah'],
            $response->getData(true)
        );
        $this->assertSame(
            self::OLD_API_KEY,
            DB::table('user')->where('id', $user->id)->value('api_key'),
            'api_key TIDAK boleh berubah bila secret salah.'
        );

        // Secret benar tetapi api_key salah juga tidak boleh mengubah kunci.
        $response = app(LegacyApiExtraController::class)->regenerate(
            Request::create('/api/regenerate', 'GET', [
                'secret_key' => LegacyCrypto::encrypt((string) $user->id),
                'api_key' => 'invalid-api-key-for-test',
            ])
        );

        $this->assertSame(
            ['status' => false, 'data' => 'Api key salah'],
            $response->getData(true)
        );
        $this->assertSame(
            self::OLD_API_KEY,
            DB::table('user')->where('id', $user->id)->value('api_key')
        );
    }

    public function test_documentation_pages_render_the_inertia_component(): void
    {
        $user = $this->makeTestUser();
        Auth::login($user);

        [$componentV1, $propsV1] = $this->inertiaCall('documentation');
        $this->assertSame('guest/ApiDocumentation', $componentV1);
        $this->assertSame('v1', $propsV1['version'] ?? null);
        $this->assertSame(self::OLD_API_KEY, $propsV1['apiKey'] ?? null);
        $this->assertSame(
            (string) $user->id,
            LegacyCrypto::decrypt((string) ($propsV1['secretKey'] ?? '')),
            'secretKey prop harus terdekripsi menjadi id user login.'
        );

        [$componentV2, $propsV2] = $this->inertiaCall('documentationv2');
        $this->assertSame('guest/ApiDocumentation', $componentV2);
        $this->assertSame('v2', $propsV2['version'] ?? null);
        $this->assertStringEndsWith('/api/v2', (string) ($propsV2['apiUrl'] ?? ''));
    }

    public function test_v2_balance_services_and_error_contracts(): void
    {
        $user = $this->makeTestUser();

        // balance dengan key valid
        $balance = $this->v2Call('POST', ['key' => self::OLD_API_KEY, 'action' => 'balance']);
        $this->assertSame('IDR', $balance['currency'] ?? null);
        $this->assertArrayHasKey('balance', $balance);
        $this->assertIsNumeric($balance['balance']);

        // services: array mentah tanpa pembungkus {status,data}
        $services = $this->v2Call('POST', ['key' => self::OLD_API_KEY, 'action' => 'services']);
        $this->assertIsArray($services);
        if ($services !== []) {
            $this->assertArrayHasKey('service', $services[0]);
            $this->assertArrayHasKey('rate', $services[0]);
            $this->assertSame('IDR', $services[0]['currency'] ?? null);
            $this->assertIsBool($services[0]['refill'] ?? null);
        }

        // status pesanan yang tidak ada
        $status = $this->v2Call('POST', [
            'key' => self::OLD_API_KEY,
            'action' => 'status',
            'order' => (string) PHP_INT_MAX,
        ]);
        $this->assertSame(['error' => 'Incorrect order ID'], $status);

        // refill_status yang tidak ada
        $refillStatus = $this->v2Call('POST', [
            'key' => self::OLD_API_KEY,
            'action' => 'refill_status',
            'refill' => (string) PHP_INT_MAX,
        ]);
        $this->assertSame(['error' => 'Refill not found'], $refillStatus);

        // key salah
        $wrongKey = $this->v2Call('POST', ['key' => 'invalid-key-for-test', 'action' => 'balance']);
        $this->assertSame(['status' => false, 'data' => 'Key salah'], $wrongKey);

        // method bukan POST
        $get = $this->v2Call('GET', ['key' => self::OLD_API_KEY, 'action' => 'balance']);
        $this->assertSame(['status' => false, 'data' => 'Permintaan salah'], $get);

        // key kosong
        $noKey = $this->v2Call('POST', ['action' => 'balance']);
        $this->assertSame(['error' => 'Permintaan tidak sesuai'], $noKey);

        // action tidak dikenal
        $unknown = $this->v2Call('POST', ['key' => self::OLD_API_KEY, 'action' => 'tidak-ada']);
        $this->assertSame(['error' => 'Aksi tidak valid'], $unknown);

        // action childpanel sudah dihapus
        $childpanel = $this->v2Call('POST', [
            'key' => self::OLD_API_KEY,
            'action' => 'childpanel',
            'domain' => 'zz.example.test',
            'child_username' => 'zzchild',
            'child_pass' => 'secret123',
            'child_pass2' => 'secret123',
        ]);
        $this->assertSame(['error' => 'Aksi tidak valid'], $childpanel);
    }

    public function test_v2_cancel_and_refill_reject_forbidden_status_flag_and_cooldown(): void
    {
        Http::fake();
        $user = $this->makeTestUser();
        $past = now()->subDay()->toDateTimeString();
        $future = now()->addHour()->toDateTimeString();

        $cancelCases = [
            ['status' => 'Error', 'is_cancel' => 1, 'next_cancel' => $past],
            ['status' => 'Partial', 'is_cancel' => 1, 'next_cancel' => $past],
            ['status' => 'Success', 'is_cancel' => 1, 'next_cancel' => $past],
            ['status' => 'Completed', 'is_cancel' => 1, 'next_cancel' => $past],
            ['status' => '  sUcCeSs ', 'is_cancel' => 1, 'next_cancel' => $past],
            ['status' => 'Pending', 'is_cancel' => 0, 'next_cancel' => $past],
            ['status' => 'Pending', 'is_cancel' => 1, 'next_cancel' => $future],
        ];

        foreach ($cancelCases as $case) {
            $orderId = $this->createOrderRow($user, $case);

            $result = $this->v2Call('POST', [
                'key' => self::OLD_API_KEY,
                'action' => 'cancel',
                'order' => (string) $orderId,
            ]);

            $this->assertSame(['error' => 'Incorrect order ID'], $result);
            $this->assertSame(0, DB::table('cancel_list')->where('order_id', $orderId)->count());
        }

        $refillCases = [
            ['status' => 'Pending', 'is_refill' => 1, 'next_refill' => $past],
            ['status' => 'Processing', 'is_refill' => 1, 'next_refill' => $past],
            ['status' => 'Error', 'is_refill' => 1, 'next_refill' => $past],
            ['status' => 'Partial', 'is_refill' => 1, 'next_refill' => $past],
            ['status' => 'Success', 'is_refill' => 0, 'next_refill' => $past],
            ['status' => 'Success', 'is_refill' => 1, 'next_refill' => $future],
        ];

        foreach ($refillCases as $case) {
            $orderId = $this->createOrderRow($user, $case);

            $result = $this->v2Call('POST', [
                'key' => self::OLD_API_KEY,
                'action' => 'refill',
                'order' => (string) $orderId,
            ]);

            $this->assertSame(['error' => 'Incorrect order ID'], $result);
            $this->assertSame(0, DB::table('refill_list')->where('order_id', $orderId)->count());
        }

        Http::assertNothingSent();
    }

    /**
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    private function inertiaCall(string $method): array
    {
        $request = Request::create('/api-test', 'GET', server: ['HTTP_X_INERTIA' => 'true']);

        $result = app(LegacyApiExtraController::class)->{$method}();

        $this->assertInstanceOf(InertiaResponse::class, $result);

        $payload = $result->toResponse($request)->getData(true);

        return [$payload['component'] ?? null, $payload['props'] ?? []];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|list<mixed>
     */
    private function v2Call(string $method, array $params): array
    {
        $request = Request::create('/api/v2', $method, $params);
        $this->app->instance('request', $request);

        $response = app(LegacyApiExtraController::class)->v2();

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        return $response->getData(true);
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();

        $user = new User;
        $user->forceFill([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make('api-extra-test-password'),
            'full_name' => 'API Extra Test',
            'email' => self::TEST_USERNAME.'@example.test',
            'balance' => 12345,
            'level' => 'Member',
            'status' => 1,
            'api_key' => self::OLD_API_KEY,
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

        $this->testUser = $user;

        return $user;
    }

    private function createOrderRow(User $user, array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $user->id,
            'service_id' => 0,
            'service' => 'zz api extra service',
            'target' => 'https://example.test/zz_api_extra/' . Str::lower(Str::random(8)),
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
            'api_order_id' => 'local-zz-extra',
            'ip_address' => '127.0.0.1',
            'next_refill' => null,
            'next_cancel' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function cleanupTestUser(): void
    {
        $userIds = DB::table('user')
            ->where('username', self::TEST_USERNAME)
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
            DB::table('cancel_list')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }
    }
}
