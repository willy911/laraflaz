<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ApiOrderController;
use App\Http\Controllers\Admin\ApiProviderController;
use App\Http\Controllers\Admin\ServiceFetchController;
use App\Models\Admin;
use App\Models\ApiProvider;
use App\Services\Fetch\ProviderFetchException;
use App\Services\Fetch\ProviderServiceFetchService;
use App\Services\Media\ImageUploadService;
use App\Support\SafeOutboundUrl;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Uji remediasi T6 (SSRF outbound): SafeOutboundUrl + validasi endpoint
 * provider/CDN admin sebelum simpan dan sebelum HTTP.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Data disposable: provider berprefix
 * 'ZZ Sec Provider', admin zz_sec_admin, baris mapping/param terkait, dan
 * snapshot/restore key CDN website_config.
 */
class OutboundUrlSecurityTest extends TestCase
{
    private const TEST_USERNAME = 'zz_sec_admin';

    private const PROVIDER_PREFIX = 'ZZ Sec Provider';

    /** @var list<string> */
    private const CDN_KEYS = [
        'cdn_url',
        'cdn_endpoint',
        'cdn_bucket',
        'cdn_region',
        'cdn_access_key_id',
        'cdn_secret_access_key',
    ];

    /** @var array<string, array{id: int, value: string|null}|null> */
    private array $snapshot = [];

    private bool $snapshotReady = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('OutboundUrlSecurityTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();
        $this->snapshotWebsiteConfig();
        $this->snapshotReady = true;

        DB::table('website_config')->whereIn('name', self::CDN_KEYS)->delete();

        DB::table('admin')->insert([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Sec Admin',
            'level' => 'owner',
        ]);

        $admin = Admin::query()->where('username', self::TEST_USERNAME)->firstOrFail();
        $this->actingAs($admin, 'admin');
        $this->assertTrue(auth('admin')->check());
    }

    protected function tearDown(): void
    {
        try {
            $this->restoreWebsiteConfig();
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil assertion test.
        } finally {
            parent::tearDown();
        }
    }

    public function test_safe_outbound_url_rejects_ssrf_vectors(): void
    {
        $blocked = [
            'http://127.0.0.1/',
            'http://127.0.0.1:8080/admin',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.5/',
            'http://172.16.5.4/',
            'http://192.168.1.10/',
            'http://100.64.0.1/',
            'http://0.0.0.0/',
            'http://[::1]/',
            'http://[::]/',
            'http://[::ffff:127.0.0.1]/',
            'http://[fe80::1]/',
            'http://[fc00::1]/',
            'http://[2001:db8::1]/',
            'http://localhost/',
            'http://LOCALHOST/',
            'http://api.localhost/',
            'http://localhost.localdomain/',
            'http://metadata.google.internal/computeMetadata/v1/',
            'http://service.internal/',
            'http://printer.local/',
            'http://router.home.arpa/',
            'file:///etc/passwd',
            'gopher://127.0.0.1:6379/_HEAD%20key',
            'ftp://example.test/file',
            'http://user:pass@example.test/',
            'http://user@example.test/',
            'http://example.test@127.0.0.1/',
            'http://2130706433/',
            'http://0x7f000001/',
            'http://example.test/path with space',
            "http://example.test/\r\nX-Test: 1",
            '',
            '   ',
        ];

        foreach ($blocked as $url) {
            $this->assertFalse(SafeOutboundUrl::isSafe($url), 'Harus ditolak: '.$url);

            $threw = false;
            try {
                SafeOutboundUrl::assertSafe($url);
            } catch (InvalidArgumentException) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Harus melempar InvalidArgumentException: '.$url);
        }
    }

    public function test_safe_outbound_url_allows_public_fixtures_and_trims(): void
    {
        $this->assertSame(
            'https://example.test/api',
            SafeOutboundUrl::assertSafe("  https://example.test/api \n")
        );
        $this->assertSame(
            'https://r2.test/bucket',
            SafeOutboundUrl::assertSafe('https://r2.test/bucket')
        );
        $this->assertSame(
            'https://zz-fetch.example.test/services',
            SafeOutboundUrl::assertSafe('https://zz-fetch.example.test/services')
        );
        $this->assertTrue(SafeOutboundUrl::isSafe('https://8.8.8.8/dns'));
        $this->assertTrue(SafeOutboundUrl::isSafe('https://[2606:4700:4700::1111]/'));
    }

    public function test_safe_outbound_url_allowlist_exact_subdomain_and_wildcard_rejection(): void
    {
        $url = 'https://api.example.test/v1';

        $this->assertSame($url, SafeOutboundUrl::assertSafe($url, ['api.example.test']));
        $this->assertSame(
            'https://sub.api.example.test/v1',
            SafeOutboundUrl::assertSafe('https://sub.api.example.test/v1', ['API.EXAMPLE.TEST'])
        );
        $this->assertTrue(SafeOutboundUrl::isSafe('https://example.test/', ['example.test']));

        $disallowed = [
            'https://evil.example.test/v1',
            'https://notexample.test/v1',
            'https://api.example.test.evil/v1',
        ];

        foreach ($disallowed as $candidate) {
            $this->assertFalse(SafeOutboundUrl::isSafe($candidate, ['api.example.test']));
        }

        $this->assertFalse(SafeOutboundUrl::isSafe('https://evil.example.test/v1', ['api.example.test', 'other.test']));
        $this->assertFalse(SafeOutboundUrl::isSafe($url, ['*']));
        $this->assertFalse(SafeOutboundUrl::isSafe($url, ['**']));
        $this->assertFalse(SafeOutboundUrl::isSafe($url, ['*.example.test']));

        try {
            config(['flazpedia.outbound_allowed_hosts' => 'only.example.test, other.example.test']);

            $this->assertTrue(SafeOutboundUrl::isSafe('https://only.example.test/x'));
            $this->assertFalse(SafeOutboundUrl::isSafe('https://api.example.test/x'));

            config(['flazpedia.outbound_allowed_hosts' => ['array.example.test']]);
            $this->assertTrue(SafeOutboundUrl::isSafe('https://sub.array.example.test/x'));
            $this->assertFalse(SafeOutboundUrl::isSafe('https://only.example.test/x'));
        } finally {
            config(['flazpedia.outbound_allowed_hosts' => []]);
        }
    }

    public function test_provider_store_rejects_invalid_endpoint_without_saving_or_http(): void
    {
        Http::fake();
        $controller = app(ApiProviderController::class);

        $cases = [
            'top-level end_point' => [
                'overrides' => ['end_point' => 'http://127.0.0.1/legacy-profile'],
                'errorKey' => 'end_point',
            ],
            'endpoints.profile.end_point' => [
                'overrides' => [
                    'endpoints' => [
                        'profile' => [
                            'end_point' => 'http://169.254.169.254/latest/meta-data',
                            'method' => 'POST',
                            'success_response' => '{"balance":"1"}',
                            'balance_key' => 'balance',
                            'params' => [],
                        ],
                    ],
                ],
                'errorKey' => 'endpoints.profile.end_point',
            ],
        ];

        foreach ($cases as $label => $case) {
            $name = self::PROVIDER_PREFIX.' Store '.Str::random(8);
            $request = Request::create(
                '/admin/api-providers',
                'POST',
                $this->providerPayload($name, $case['overrides'])
            );

            $threw = false;
            try {
                $controller->store($request);
            } catch (ValidationException $exception) {
                $threw = true;
                $errors = $exception->errors();
                $this->assertArrayHasKey($case['errorKey'], $errors, $label);
                $this->assertStringContainsString('tidak valid', (string) reset($errors[$case['errorKey']]), $label);
            }

            $this->assertTrue($threw, "Store invalid harus gagal validasi: {$label}");
            $this->assertSame(0, DB::table('api')->where('name', $name)->count(), "Provider tidak boleh tersimpan: {$label}");
        }

        Http::assertNothingSent();
    }

    public function test_provider_store_accepts_valid_test_endpoint_fixture(): void
    {
        Http::fake();
        $name = self::PROVIDER_PREFIX.' Valid '.Str::random(8);

        $request = Request::create('/admin/api-providers', 'POST', $this->providerPayload($name, [
            'endpoints' => [
                'profile' => [
                    'end_point' => 'https://example.test/profile',
                    'method' => 'POST',
                    'success_response' => '{"balance":"10"}',
                    'balance_key' => 'balance',
                    'params' => [
                        ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                    ],
                ],
            ],
        ]));

        $response = app(ApiProviderController::class)->store($request);
        $this->assertSame(302, $response->getStatusCode());

        $row = DB::table('api')->where('name', $name)->first();
        $this->assertNotNull($row);
        $this->assertSame(
            'https://example.test/profile',
            (string) DB::table('api_profile')->where('api_id', $row->id)->value('end_point')
        );

        Http::assertNothingSent();
    }

    public function test_provider_update_rejects_invalid_endpoint_without_modifying_or_http(): void
    {
        Http::fake();
        $name = self::PROVIDER_PREFIX.' Update '.Str::random(8);
        $id = $this->makeProvider($name);

        DB::table('api_profile')->insert([
            'api_id' => $id,
            'end_point' => 'https://example.test/profile',
            'success_response' => '{"balance":"1"}',
            'method' => 'POST',
            'balance_key' => 'balance',
        ]);

        $request = Request::create('/admin/api-providers/'.$id, 'PUT', [
            'name' => $name,
            'endpoints' => [
                'profile' => [
                    'end_point' => 'http://10.0.0.5/profile',
                    'method' => 'POST',
                    'success_response' => '{"balance":"1"}',
                    'balance_key' => 'balance',
                    'params' => [],
                ],
            ],
        ]);

        $threw = false;
        try {
            app(ApiProviderController::class)->update($request, $id);
        } catch (ValidationException $exception) {
            $threw = true;
            $this->assertArrayHasKey('endpoints.profile.end_point', $exception->errors());
        }

        $this->assertTrue($threw, 'Update invalid endpoint harus gagal validasi.');
        $this->assertSame(
            'https://example.test/profile',
            (string) DB::table('api_profile')->where('api_id', $id)->value('end_point'),
            'Endpoint lama tidak boleh berubah saat validasi gagal.'
        );

        Http::assertNothingSent();
    }

    public function test_provider_profile_with_invalid_endpoint_sends_no_http(): void
    {
        $id = $this->makeProvider(self::PROVIDER_PREFIX.' Profile '.Str::random(8));
        DB::table('api')->where('id', $id)->update(['status' => 1]);

        DB::table('api_profile')->insert([
            'api_id' => $id,
            'end_point' => 'http://127.0.0.1/internal-profile',
            'success_response' => '{"balance":"1"}',
            'method' => 'POST',
            'balance_key' => 'balance',
        ]);

        DB::table('api_request_param')->insert([
            'api_id' => $id,
            'api_type' => 'profile',
            'param_type' => 'custom',
            'param_key' => 'key',
            'param_value' => 'zz-sec-param',
        ]);

        Http::fake();

        $response = app(ApiProviderController::class)->profile($id);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            'Endpoint API tidak valid atau tidak diizinkan.',
            $response->getSession()->get('responseError')
        );
        $this->assertSame(0.0, (float) DB::table('api')->where('id', $id)->value('balance'));
        Http::assertNothingSent();
    }

    public function test_api_mapping_rejects_invalid_endpoint_without_saving(): void
    {
        Http::fake();
        $apiId = $this->makeProvider(self::PROVIDER_PREFIX.' Mapping '.Str::random(8));

        $request = Request::create('/admin/api-order', 'POST', [
            'api_id' => $apiId,
            'end_point' => 'http://10.0.0.5/order',
            'method' => 'POST',
            'success_response' => '{"order":1}',
            'order_id_key' => 'order',
        ]);

        $threw = false;
        try {
            app(ApiOrderController::class)->store($request);
        } catch (ValidationException $exception) {
            $threw = true;
            $this->assertArrayHasKey('end_point', $exception->errors());
            $this->assertStringContainsString('tidak valid', (string) $exception->errors()['end_point'][0]);
        }

        $this->assertTrue($threw, 'Mapping endpoint invalid harus gagal validasi.');
        $this->assertSame(0, DB::table('api_order')->where('api_id', $apiId)->count());
        Http::assertNothingSent();
    }

    public function test_provider_fetch_with_invalid_endpoint_sends_no_http(): void
    {
        Http::fake();
        $id = $this->makeProvider(self::PROVIDER_PREFIX.' Fetch '.Str::random(8));

        DB::table('api_service')->insert([
            'api_id' => $id,
            'end_point' => 'http://169.254.169.254/latest/meta-data',
            'success_response' => '',
            'method' => 'POST',
            'data_service_key' => 'data',
            'service_id_key' => 'id',
            'service_type_key' => 'type',
            'category_key' => 'category',
            'service_name_key' => 'name',
            'description_key' => 'description',
            'min_key' => 'min',
            'max_key' => 'max',
            'price_key' => 'price',
            'refill_key' => 'refill',
            'cancel_key' => 'cancel',
        ]);

        DB::table('api_request_param')->insert([
            'api_id' => $id,
            'api_type' => 'service',
            'param_type' => 'custom',
            'param_key' => 'token',
            'param_value' => 'zz-sec-token',
        ]);

        $provider = ApiProvider::query()->findOrFail($id);

        $threw = false;
        try {
            app(ProviderServiceFetchService::class)->fetchMapped($provider);
        } catch (ProviderFetchException $exception) {
            $threw = true;
            $this->assertStringContainsString('tidak valid', $exception->getMessage());
        }

        $this->assertTrue($threw, 'Fetch dengan endpoint invalid harus melempar ProviderFetchException.');

        // Lewat controller pun harus mengembalikan error ramah tanpa HTTP.
        $response = app(ServiceFetchController::class)->singleServices(
            Request::create('/admin/fetch-service/single/services', 'POST', ['api_id' => $id], server: [
                'HTTP_ACCEPT' => 'application/json',
            ])
        );

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame('error', $data['status'] ?? null);
        $this->assertStringContainsString('tidak valid', (string) ($data['message'] ?? ''));

        Http::assertNothingSent();
    }

    public function test_cdn_test_and_upload_reject_private_endpoint_without_http(): void
    {
        $service = app(ImageUploadService::class);
        Http::fake();

        $this->configureCdn();

        $result = $service->testConnection(['cdn_endpoint' => 'http://10.0.0.5:9000']);
        $this->assertFalse($result['ok']);
        $this->assertSame('Endpoint CDN tidak valid atau tidak diizinkan.', $result['message']);
        Http::assertNothingSent();

        // Upload memakai endpoint private dari DB -> null tanpa HTTP.
        $this->configureCdn(['cdn_endpoint' => 'http://127.0.0.1:9000']);
        $file = UploadedFile::fake()->image('zz-sec.png', 10, 10);
        $this->assertNull($service->upload($file, 'assets/upload'));
        Http::assertNothingSent();

        // Route cdn-test dengan override endpoint private -> gagal tanpa HTTP.
        $this->configureCdn();
        $response = $this->post('/admin/website-config/cdn-test', [
            'values' => [
                'cdn' => [
                    'cdn_url' => 'https://cdn.test',
                    'cdn_endpoint' => 'http://169.254.169.254',
                    'cdn_bucket' => 'bucket-sec',
                    'cdn_region' => 'auto',
                    'cdn_access_key_id' => 'AKIAZZSEC',
                    'cdn_secret_access_key' => '',
                ],
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseError', 'Endpoint CDN tidak valid atau tidak diizinkan.');
        Http::assertNothingSent();
    }

    public function test_website_config_cdn_section_rejects_private_urls_and_accepts_public_test_hosts(): void
    {
        $this->configureCdn();
        $beforeEndpoint = (string) DB::table('website_config')->where('name', 'cdn_endpoint')->value('value');
        $beforeUrl = (string) DB::table('website_config')->where('name', 'cdn_url')->value('value');

        $invalidEndpoint = $this->post('/admin/website-config', [
            'section' => 'cdn',
            'values' => [
                'cdn' => [
                    'cdn_url' => 'https://cdn.test',
                    'cdn_endpoint' => 'http://127.0.0.1:9000',
                    'cdn_bucket' => 'bucket-sec',
                    'cdn_region' => 'auto',
                    'cdn_access_key_id' => 'AKIAZZSEC',
                    'cdn_secret_access_key' => 'zz-sec-secret',
                ],
            ],
        ]);

        $invalidEndpoint->assertRedirect();
        $invalidEndpoint->assertSessionHas('responseError', 'Endpoint CDN tidak valid atau tidak diizinkan.');
        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertTrue($errors->has('cdn_endpoint'));
        $this->assertSame($beforeEndpoint, (string) DB::table('website_config')->where('name', 'cdn_endpoint')->value('value'));

        $invalidUrl = $this->post('/admin/website-config', [
            'section' => 'cdn',
            'values' => [
                'cdn' => [
                    'cdn_url' => 'http://169.254.169.254',
                    'cdn_endpoint' => 'https://r2.test',
                    'cdn_bucket' => 'bucket-sec',
                    'cdn_region' => 'auto',
                    'cdn_access_key_id' => 'AKIAZZSEC',
                    'cdn_secret_access_key' => 'zz-sec-secret',
                ],
            ],
        ]);

        $invalidUrl->assertRedirect();
        $invalidUrl->assertSessionHas('responseError', 'URL CDN tidak valid atau tidak diizinkan.');
        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertTrue($errors->has('cdn_url'));
        $this->assertSame($beforeUrl, (string) DB::table('website_config')->where('name', 'cdn_url')->value('value'));

        $valid = $this->post('/admin/website-config', [
            'section' => 'cdn',
            'values' => [
                'cdn' => [
                    'cdn_url' => 'https://cdn.example.test',
                    'cdn_endpoint' => 'https://endpoint.example.test',
                    'cdn_bucket' => 'bucket-sec',
                    'cdn_region' => 'auto',
                    'cdn_access_key_id' => 'AKIAZZSEC',
                    'cdn_secret_access_key' => 'zz-sec-secret',
                ],
            ],
        ]);

        $valid->assertRedirect();
        $valid->assertSessionHas('responseSuccess');
        $this->assertSame(
            'https://endpoint.example.test',
            (string) DB::table('website_config')->where('name', 'cdn_endpoint')->value('value')
        );
        $this->assertSame(
            'https://cdn.example.test',
            (string) DB::table('website_config')->where('name', 'cdn_url')->value('value')
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function providerPayload(string $name, array $overrides = []): array
    {
        return array_merge([
            'name' => $name,
            'api_id' => 'zz-sec-api-id',
            'api_key' => 'zz-sec-api-key',
            'secret_key' => 'zz-sec-secret-key',
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_manual' => 0,
            'is_auto_update' => 0,
            'status' => 1,
        ], $overrides);
    }

    private function makeProvider(string $name): int
    {
        return (int) DB::table('api')->insertGetId([
            'name' => $name,
            'api_id' => 'zz-sec-api-id',
            'api_key' => 'zz-sec-api-key',
            'secret_key' => 'zz-sec-secret-key',
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_auto_update' => 0,
            'status' => 0,
        ]);
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function configureCdn(array $overrides = []): void
    {
        $values = array_merge([
            'cdn_url' => 'https://cdn.test',
            'cdn_endpoint' => 'https://r2.test',
            'cdn_bucket' => 'bucket-sec',
            'cdn_region' => 'auto',
            'cdn_access_key_id' => 'AKIAZZSEC',
            'cdn_secret_access_key' => 'zz-sec-cdn-secret',
        ], $overrides);

        foreach ($values as $name => $value) {
            DB::table('website_config')->updateOrInsert(['name' => $name], ['value' => $value]);
        }
    }

    private function snapshotWebsiteConfig(): void
    {
        $this->snapshot = [];

        foreach (self::CDN_KEYS as $name) {
            $row = DB::table('website_config')
                ->where('name', $name)
                ->orderBy('id')
                ->first(['id', 'value']);

            $this->snapshot[$name] = $row === null
                ? null
                : ['id' => (int) $row->id, 'value' => $row->value === null ? null : (string) $row->value];
        }
    }

    private function restoreWebsiteConfig(): void
    {
        if (! $this->snapshotReady) {
            return;
        }

        foreach (self::CDN_KEYS as $name) {
            $snap = $this->snapshot[$name] ?? null;

            if ($snap === null) {
                DB::table('website_config')->where('name', $name)->delete();

                continue;
            }

            $updated = DB::table('website_config')->where('name', $name)->update(['value' => $snap['value']]);

            if ($updated === 0 && ! DB::table('website_config')->where('name', $name)->exists()) {
                DB::table('website_config')->insert([
                    'id' => $snap['id'],
                    'name' => $name,
                    'value' => $snap['value'],
                ]);
            }
        }
    }

    private function cleanupDisposableData(): void
    {
        $apiIds = DB::table('api')
            ->where('name', 'like', self::PROVIDER_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($apiIds !== []) {
            foreach ([
                'api_order', 'api_profile', 'api_status', 'api_service',
                'api_refill', 'api_refill_status', 'api_cancel',
                'api_request_param', 'service',
            ] as $table) {
                DB::table($table)->whereIn('api_id', $apiIds)->delete();
            }

            DB::table('api')->whereIn('id', $apiIds)->delete();
        }

        DB::table('admin')->where('username', self::TEST_USERNAME)->delete();
    }
}
