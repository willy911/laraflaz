<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\DepositMethodController;
use App\Http\Controllers\Admin\WebsiteConfigController;
use App\Models\Admin;
use App\Services\Media\ImageUploadService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji unggah gambar ke CDN S3-compatible (SigV4 via HTTP client) dan
 * fallback otomatis ke storage lokal. WAJIB DB_DATABASE=fp_test_dev.
 * Snapshot/restore key CDN website_config dan bersihkan file/row disposable.
 */
class CdnUploadTest extends TestCase
{
    private const TEST_USERNAME = 'zz_admin_cdn';

    /** @var list<string> */
    private const CDN_KEYS = [
        'cdn_url',
        'cdn_endpoint',
        'cdn_bucket',
        'cdn_region',
        'cdn_access_key_id',
        'cdn_secret_access_key',
    ];

    /**
     * Key website_config yang mungkin disentuh test ini (CDN + field
     * profile yang ikut tersimpan saat upload logo).
     *
     * @var list<string>
     */
    private const SNAPSHOT_KEYS = [
        'cdn_url',
        'cdn_endpoint',
        'cdn_bucket',
        'cdn_region',
        'cdn_access_key_id',
        'cdn_secret_access_key',
        'title',
        'short_title',
        'footer',
        'meta_tags_description',
        'meta_tags_keywords',
        'meta_tags_author',
        'logo',
    ];

    /** @var array<string, array{id: int, value: string|null}|null> */
    private array $snapshot = [];

    private bool $snapshotReady = false;

    private string $uploadDir = '';

    /** @var list<string> */
    private array $uploadBaseline = [];

    /** @var list<string> */
    private array $cleanupFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('CdnUploadTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->uploadDir = public_path('assets/upload');
        File::ensureDirectoryExists($this->uploadDir);
        $this->uploadBaseline = $this->listUploadFiles();

        $this->cleanupTestAdmin();
        DB::table('banner')->where('url', 'like', 'zz_cdn_%')->delete();
        DB::table('deposit_method')->where('name', 'like', 'zz_cdn_%')->delete();

        $this->snapshotWebsiteConfig();
        $this->snapshotReady = true;
        DB::table('website_config')->whereIn('name', self::CDN_KEYS)->delete();
        // Kosongkan logo agar upload test tidak menghapus file lokal asli.
        DB::table('website_config')->updateOrInsert(['name' => 'logo'], ['value' => '']);

        DB::table('admin')->insert([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin CDN Test',
            'level' => 'owner',
        ]);

        $admin = Admin::query()->where('username', self::TEST_USERNAME)->first();
        $this->assertNotNull($admin, 'Test admin must be created.');
        $this->actingAs($admin, 'admin');
        $this->assertTrue(auth('admin')->check());
    }

    protected function tearDown(): void
    {
        try {
            $this->restoreWebsiteConfig();
            DB::table('banner')->where('url', 'like', 'zz_cdn_%')->delete();
            DB::table('deposit_method')->where('name', 'like', 'zz_cdn_%')->delete();
            $this->cleanupUploadFiles();
            $this->cleanupTestAdmin();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil assertion test.
        } finally {
            parent::tearDown();
        }
    }

    public function test_service_is_not_configured_and_returns_null_without_http_when_keys_incomplete(): void
    {
        $service = app(ImageUploadService::class);
        $this->assertFalse($service->isConfigured());

        $this->configureCdn(['cdn_secret_access_key' => '']);
        $this->assertFalse($service->isConfigured());

        // Hanya sebagian key terisi -> tetap belum configured.
        DB::table('website_config')->updateOrInsert(['name' => 'cdn_secret_access_key'], ['value' => 'zz-cdn-secret']);
        DB::table('website_config')->where('name', 'cdn_bucket')->delete();
        $this->assertFalse($service->isConfigured());

        Http::fake();
        $file = UploadedFile::fake()->image('cdn-incomplete.png', 20, 20);

        $this->assertNull($service->upload($file, 'assets/upload'));
        Http::assertNothingSent();
        $this->assertSame($this->uploadBaseline, $this->listUploadFiles(), 'Tidak boleh membuat file lokal.');
    }

    public function test_service_uploads_to_cdn_with_sigv4_headers_and_returns_public_url(): void
    {
        $this->configureCdn();
        $service = app(ImageUploadService::class);
        $this->assertTrue($service->isConfigured());

        Http::fake(['*' => Http::response('', 200)]);
        $file = UploadedFile::fake()->image('cdn-image.png', 24, 24);

        $url = $service->upload($file, 'assets/upload');

        $this->assertNotNull($url);
        $this->assertMatchesRegularExpression(
            '#^https://cdn\.test/assets/upload/[0-9a-f]{32}\.png$#',
            $url,
            'URL publik harus memakai cdn_url + key ter-encode.'
        );

        Http::assertSent(function (ClientRequest $request): bool {
            $this->assertSame('PUT', $request->method());
            $this->assertMatchesRegularExpression(
                '#^https://r2\.test/bucket-cdn/assets/upload/[0-9a-f]{32}\.png$#',
                $request->url(),
                'Request harus path-style ke endpoint/bucket/key.'
            );

            $authorization = $request->header('Authorization')[0] ?? '';
            $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAZZTEST/', $authorization);
            $this->assertStringContainsString('/auto/s3/aws4_request', $authorization);
            $this->assertStringContainsString(
                'SignedHeaders=content-type;host;x-amz-content-sha256;x-amz-date',
                $authorization
            );
            $this->assertStringContainsString('Signature=', $authorization);

            $payloadHash = $request->header('x-amz-content-sha256')[0] ?? '';
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $payloadHash);
            $this->assertMatchesRegularExpression(
                '/^\d{8}T\d{6}Z$/',
                $request->header('x-amz-date')[0] ?? ''
            );

            return true;
        });

        $this->assertSame($this->uploadBaseline, $this->listUploadFiles(), 'Upload CDN tidak boleh membuat file lokal.');
    }

    public function test_website_config_upload_uses_cdn_and_stores_full_url(): void
    {
        $this->configureCdn();
        Http::fake(['*' => Http::response('', 200)]);

        $response = $this->post('/admin/website-config', [
            'section' => 'profile',
            'values' => [
                'profile' => $this->profileRequiredValues(),
            ],
            'logo' => UploadedFile::fake()->image('logo.png', 64, 64),
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess');

        $stored = (string) DB::table('website_config')->where('name', 'logo')->value('value');
        $this->assertMatchesRegularExpression(
            '#^https://cdn\.test/assets/upload/[0-9a-f]{32}\.png$#',
            $stored
        );

        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/bucket-cdn/assets/upload/'));

        $this->assertSame($this->uploadBaseline, $this->listUploadFiles(), 'Tidak boleh ada file lokal baru.');
    }

    public function test_website_config_upload_falls_back_to_local_when_cdn_fails_or_incomplete(): void
    {
        // CDN lengkap tetapi respons 500 -> fallback lokal.
        $this->configureCdn();
        Http::fake(['*' => Http::response('', 500)]);

        $failed = $this->post('/admin/website-config', [
            'section' => 'profile',
            'values' => [
                'profile' => $this->profileRequiredValues(),
            ],
            'logo' => UploadedFile::fake()->image('logo-fallback.png', 64, 64),
        ]);

        $failed->assertRedirect();
        $failed->assertSessionHas('responseSuccess');
        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'PUT');

        $stored = (string) DB::table('website_config')->where('name', 'logo')->value('value');
        $this->assertMatchesRegularExpression(
            '#^assets/upload/[0-9a-f]{32}\.png$#',
            $stored,
            'Fallback harus memakai pola lokal lama assets/upload/<32 hex>.<ext>.'
        );

        $localPath = $this->uploadDir.DIRECTORY_SEPARATOR.basename($stored);
        $this->cleanupFiles[] = $localPath;
        $this->assertFileExists($localPath);

        // CDN belum lengkap -> fallback lokal tanpa HTTP.
        DB::table('website_config')->where('name', 'cdn_secret_access_key')->delete();
        Http::fake();

        $incomplete = $this->post('/admin/website-config', [
            'section' => 'profile',
            'values' => [
                'profile' => $this->profileRequiredValues(),
            ],
            'logo' => UploadedFile::fake()->image('logo-local.png', 64, 64),
        ]);

        $incomplete->assertRedirect();
        $incomplete->assertSessionHas('responseSuccess');
        Http::assertNothingSent();

        $storedLocal = (string) DB::table('website_config')->where('name', 'logo')->value('value');
        $this->assertMatchesRegularExpression('#^assets/upload/[0-9a-f]{32}\.png$#', $storedLocal);

        $secondLocalPath = $this->uploadDir.DIRECTORY_SEPARATOR.basename($storedLocal);
        $this->cleanupFiles[] = $secondLocalPath;
        $this->assertFileExists($secondLocalPath);
    }

    public function test_cdn_secret_is_masked_in_website_config_index_props(): void
    {
        $secret = 'zz-cdn-super-secret-value';
        $this->configureCdn(['cdn_secret_access_key' => $secret]);

        $request = Request::create('/admin/website-config', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $payload = app(WebsiteConfigController::class)->index()->toResponse($request)->getData(true);
        $props = $payload['props'] ?? [];

        $serialized = (string) json_encode($props);
        $this->assertFalse(str_contains($serialized, $secret), 'Props tidak boleh memuat secret CDN asli.');

        $cdnItem = null;
        foreach ($props['tabs']['cdn'] ?? [] as $candidate) {
            if (($candidate['name'] ?? null) === 'cdn_secret_access_key') {
                $cdnItem = $candidate;
                break;
            }
        }

        $this->assertNotNull($cdnItem);
        $this->assertTrue($cdnItem['secret'] ?? false);
        $this->assertTrue($cdnItem['filled'] ?? false);
        $this->assertSame('••••••••', $cdnItem['value'] ?? null);
    }

    public function test_banner_and_deposit_method_uploads_use_cdn_when_configured(): void
    {
        $this->configureCdn();
        Http::fake(['*' => Http::response('', 200)]);
        Storage::fake('public');

        $bannerUrl = 'zz_cdn_banner_'.Str::lower(Str::random(8));
        $bannerResponse = app(BannerController::class)->store(Request::create(
            '/admin/banner',
            'POST',
            ['url' => $bannerUrl],
            [],
            ['image' => UploadedFile::fake()->image('banner.png', 32, 32)]
        ));
        $this->assertSame(302, $bannerResponse->getStatusCode());

        $bannerImage = (string) DB::table('banner')->where('url', $bannerUrl)->value('image');
        $this->assertMatchesRegularExpression(
            '#^https://cdn\.test/images/uploads/banner/[0-9a-f]{32}\.png$#',
            $bannerImage
        );

        $methodName = 'zz_cdn_method_'.Str::lower(Str::random(8));
        $depositResponse = app(DepositMethodController::class)->store(Request::create(
            '/admin/deposit-method',
            'POST',
            [
                'name' => $methodName,
                'type' => 'manual',
                'category' => 'bank',
                'rate' => 1,
                'description' => 'ZZ CDN disposable method.',
                'min_deposit' => 10000,
                'status' => 1,
            ],
            [],
            ['image' => UploadedFile::fake()->image('method.png', 32, 32)]
        ));
        $this->assertSame(302, $depositResponse->getStatusCode());

        $methodImage = (string) DB::table('deposit_method')->where('name', $methodName)->value('image');
        $this->assertMatchesRegularExpression(
            '#^https://cdn\.test/assets/upload/[0-9a-f]{32}\.png$#',
            $methodImage
        );

        Http::assertSentCount(2);
    }

    public function test_banner_and_deposit_method_fallback_to_local_when_cdn_unconfigured(): void
    {
        Http::fake();
        Storage::fake('public');

        $bannerUrl = 'zz_cdn_banner_local_'.Str::lower(Str::random(8));
        app(BannerController::class)->store(Request::create(
            '/admin/banner',
            'POST',
            ['url' => $bannerUrl],
            [],
            ['image' => UploadedFile::fake()->image('banner-local.png', 32, 32)]
        ));

        $bannerImage = (string) DB::table('banner')->where('url', $bannerUrl)->value('image');
        $this->assertStringStartsWith('images/uploads/banner/', $bannerImage);
        $this->assertTrue(Storage::disk('public')->exists($bannerImage));

        $methodName = 'zz_cdn_method_local_'.Str::lower(Str::random(8));
        app(DepositMethodController::class)->store(Request::create(
            '/admin/deposit-method',
            'POST',
            [
                'name' => $methodName,
                'type' => 'manual',
                'category' => 'bank',
                'rate' => 1,
                'description' => 'ZZ CDN local disposable method.',
                'min_deposit' => 10000,
                'status' => 1,
            ],
            [],
            ['image' => UploadedFile::fake()->image('method-local.png', 32, 32)]
        ));

        $methodImage = (string) DB::table('deposit_method')->where('name', $methodName)->value('image');
        $this->assertStringStartsWith('assets/upload/', $methodImage);
        $this->assertTrue(Storage::disk('public')->exists($methodImage));

        Http::assertNothingSent();
    }

    public function test_connection_test_uploads_probe_then_deletes_it_with_sigv4(): void
    {
        $this->configureCdn();
        $service = app(ImageUploadService::class);

        Http::fake(function (ClientRequest $request) {
            return $request->method() === 'DELETE'
                ? Http::response('', 204)
                : Http::response('', 200);
        });

        $result = $service->testConnection();

        $this->assertTrue($result['ok']);
        $this->assertSame('Koneksi CDN berhasil.', $result['message']);
        $this->assertStringNotContainsString('zz-cdn-secret', $result['message']);

        $putRequests = [];
        $deleteRequests = [];

        Http::assertSent(function (ClientRequest $request) use (&$putRequests, &$deleteRequests): bool {
            if ($request->method() === 'PUT') {
                $putRequests[] = $request;
            } elseif ($request->method() === 'DELETE') {
                $deleteRequests[] = $request;
            }

            return true;
        });

        $this->assertCount(1, $putRequests, 'Test koneksi harus mengirim tepat satu PUT.');
        $this->assertCount(1, $deleteRequests, 'Test koneksi harus mengirim tepat satu DELETE.');

        $put = $putRequests[0];
        $delete = $deleteRequests[0];

        $this->assertMatchesRegularExpression(
            '#^https://r2\.test/bucket-cdn/assets/upload/\.connection-test-[a-f0-9]+\.txt$#',
            $put->url(),
            'PUT harus path-style ke endpoint/bucket/key objek uji.'
        );

        $putAuthorization = $put->header('Authorization')[0] ?? '';
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAZZTEST/', $putAuthorization);
        $this->assertStringContainsString('/auto/s3/aws4_request', $putAuthorization);
        $this->assertStringContainsString(
            'SignedHeaders=content-type;host;x-amz-content-sha256;x-amz-date',
            $putAuthorization
        );
        $this->assertStringContainsString('Signature=', $putAuthorization);

        $this->assertSame('DELETE', $delete->method());
        $this->assertSame($put->url(), $delete->url(), 'DELETE harus memakai URL objek uji yang sama.');

        $deleteAuthorization = $delete->header('Authorization')[0] ?? '';
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAZZTEST/', $deleteAuthorization);
        $this->assertStringContainsString('/auto/s3/aws4_request', $deleteAuthorization);
        $this->assertStringContainsString('Signature=', $deleteAuthorization);
    }

    public function test_connection_test_reports_http_status_failure_without_throwing(): void
    {
        $this->configureCdn();
        $service = app(ImageUploadService::class);

        Http::fake(['*' => Http::response('AccessDenied', 403)]);

        $result = $service->testConnection();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('403', $result['message']);
        $this->assertStringNotContainsString('zz-cdn-secret', $result['message']);
        Http::assertSentCount(1);
    }

    public function test_connection_test_accepts_complete_overrides_without_db_config(): void
    {
        $service = app(ImageUploadService::class);

        Http::fake(function (ClientRequest $request) {
            return $request->method() === 'DELETE'
                ? Http::response('', 204)
                : Http::response('', 200);
        });

        $result = $service->testConnection([
            'cdn_url' => 'https://cdn-override.test',
            'cdn_endpoint' => 'https://r2-override.test',
            'cdn_bucket' => 'bucket-override',
            'cdn_region' => '',
            'cdn_access_key_id' => 'AKIAZZOVERRIDE',
            'cdn_secret_access_key' => 'zz-override-secret',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame('Koneksi CDN berhasil.', $result['message']);
        $this->assertStringNotContainsString('zz-override-secret', $result['message']);

        $putRequests = [];
        $deleteRequests = [];

        Http::assertSent(function (ClientRequest $request) use (&$putRequests, &$deleteRequests): bool {
            if ($request->method() === 'PUT') {
                $putRequests[] = $request;
            } elseif ($request->method() === 'DELETE') {
                $deleteRequests[] = $request;
            }

            return true;
        });

        $this->assertCount(1, $putRequests);
        $this->assertCount(1, $deleteRequests);

        $put = $putRequests[0];
        $this->assertStringStartsWith(
            'https://r2-override.test/bucket-override/assets/upload/.connection-test-',
            $put->url()
        );
        $this->assertStringEndsWith('.txt', $put->url());

        $authorization = $put->header('Authorization')[0] ?? '';
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAZZOVERRIDE/', $authorization);
        $this->assertStringContainsString('/auto/s3/aws4_request', $authorization);
        $this->assertSame($put->url(), $deleteRequests[0]->url());
    }

    public function test_connection_test_uses_stored_secret_when_override_secret_is_empty(): void
    {
        $storedSecret = 'zz-stored-secret-value';
        $this->configureCdn(['cdn_secret_access_key' => $storedSecret]);
        $service = app(ImageUploadService::class);

        Http::fake(function (ClientRequest $request) {
            return $request->method() === 'DELETE'
                ? Http::response('', 204)
                : Http::response('', 200);
        });

        $result = $service->testConnection([
            'cdn_url' => 'https://cdn.test',
            'cdn_endpoint' => 'https://r2.test',
            'cdn_bucket' => 'bucket-from-form',
            'cdn_region' => 'auto',
            'cdn_access_key_id' => 'AKIAZZTEST',
            'cdn_secret_access_key' => '',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame('Koneksi CDN berhasil.', $result['message']);
        $this->assertStringNotContainsString($storedSecret, $result['message']);

        Http::assertSent(function (ClientRequest $request): bool {
            if ($request->method() !== 'PUT') {
                return false;
            }

            $this->assertStringStartsWith(
                'https://r2.test/bucket-from-form/assets/upload/.connection-test-',
                $request->url()
            );

            return true;
        });
        Http::assertSentCount(2);
    }

    public function test_connection_test_rejects_incomplete_or_invalid_config_without_http(): void
    {
        $service = app(ImageUploadService::class);
        Http::fake();

        $missing = $service->testConnection();
        $this->assertFalse($missing['ok']);
        $this->assertSame('Konfigurasi CDN belum lengkap.', $missing['message']);

        $this->configureCdn();

        // Override non-secret kosong dipakai apa adanya (tidak fallback DB).
        $emptyOverride = $service->testConnection(['cdn_bucket' => '']);
        $this->assertFalse($emptyOverride['ok']);
        $this->assertSame('Konfigurasi CDN belum lengkap.', $emptyOverride['message']);

        foreach (['not-a-url', 'ftp://r2.test'] as $endpoint) {
            $this->configureCdn(['cdn_endpoint' => $endpoint]);

            $invalid = $service->testConnection();
            $this->assertFalse($invalid['ok']);
            $this->assertSame('Endpoint CDN tidak valid atau tidak diizinkan.', $invalid['message']);
        }

        Http::assertNothingSent();
    }

    public function test_admin_cdn_test_route_reports_failure_and_success_without_leaking_secret(): void
    {
        $this->assertTrue(Route::has('admin.website-config.cdn-test'));

        Http::fake(function (ClientRequest $request) {
            return $request->method() === 'DELETE'
                ? Http::response('', 204)
                : Http::response('', 200);
        });

        $missing = $this->post('/admin/website-config/cdn-test');
        $missing->assertRedirect();
        $missing->assertSessionHas('responseError', 'Konfigurasi CDN belum lengkap.');
        Http::assertNothingSent();

        $secret = 'zz-controller-secret';
        $this->configureCdn(['cdn_secret_access_key' => $secret]);

        $invalid = $this->post('/admin/website-config/cdn-test', [
            'values' => [
                'cdn' => [
                    'cdn_url' => 'https://cdn.test',
                    'cdn_endpoint' => 'bukan-url',
                    'cdn_bucket' => 'bucket-cdn',
                    'cdn_region' => 'auto',
                    'cdn_access_key_id' => 'AKIAZZTEST',
                    'cdn_secret_access_key' => '',
                ],
            ],
        ]);
        $invalid->assertRedirect();
        $invalid->assertSessionHas('responseError', 'Endpoint CDN tidak valid atau tidak diizinkan.');
        Http::assertNothingSent();

        $success = $this->post('/admin/website-config/cdn-test', [
            'values' => [
                'cdn' => [
                    'cdn_url' => 'https://cdn.test',
                    'cdn_endpoint' => 'https://r2.test',
                    'cdn_bucket' => 'bucket-from-form',
                    'cdn_region' => 'auto',
                    'cdn_access_key_id' => 'AKIAZZTEST',
                    'cdn_secret_access_key' => '',
                ],
            ],
        ]);

        $success->assertRedirect();
        $success->assertSessionHas('responseSuccess', 'Koneksi CDN berhasil.');
        $this->assertStringNotContainsString($secret, json_encode(session()->all()));

        Http::assertSent(function (ClientRequest $request): bool {
            if ($request->method() !== 'PUT') {
                return false;
            }

            $this->assertStringStartsWith(
                'https://r2.test/bucket-from-form/assets/upload/.connection-test-',
                $request->url()
            );
            $authorization = $request->header('Authorization')[0] ?? '';
            $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAZZTEST/', $authorization);
            $this->assertStringContainsString('/auto/s3/aws4_request', $authorization);

            return true;
        });

        // Form lengkap tanpa config DB (secret baru dari form).
        DB::table('website_config')->whereIn('name', self::CDN_KEYS)->delete();

        $formSecret = 'zz-form-only-secret';
        $formOnly = $this->post('/admin/website-config/cdn-test', [
            'values' => [
                'cdn' => [
                    'cdn_url' => 'https://cdn-form.test',
                    'cdn_endpoint' => 'https://r2-form.test',
                    'cdn_bucket' => 'bucket-form-only',
                    'cdn_region' => '',
                    'cdn_access_key_id' => 'AKIAZZFORM',
                    'cdn_secret_access_key' => $formSecret,
                ],
            ],
        ]);

        $formOnly->assertRedirect();
        $formOnly->assertSessionHas('responseSuccess', 'Koneksi CDN berhasil.');
        $this->assertStringNotContainsString($formSecret, json_encode(session()->all()));

        Http::assertSent(function (ClientRequest $request): bool {
            if ($request->method() !== 'PUT') {
                return false;
            }

            $authorization = $request->header('Authorization')[0] ?? '';

            return str_starts_with($request->url(), 'https://r2-form.test/bucket-form-only/assets/upload/.connection-test-')
                && str_starts_with($authorization, 'AWS4-HMAC-SHA256 Credential=AKIAZZFORM/')
                && str_contains($authorization, '/auto/s3/aws4_request');
        });
    }

    /** @param array<string, string> $overrides */
    private function configureCdn(array $overrides = []): void
    {
        $values = array_merge([
            'cdn_url' => 'https://cdn.test',
            'cdn_endpoint' => 'https://r2.test',
            'cdn_bucket' => 'bucket-cdn',
            'cdn_region' => 'auto',
            'cdn_access_key_id' => 'AKIAZZTEST',
            'cdn_secret_access_key' => 'zz-cdn-secret',
        ], $overrides);

        foreach ($values as $name => $value) {
            if ($value === '') {
                DB::table('website_config')->updateOrInsert(['name' => $name], ['value' => '']);
            } else {
                DB::table('website_config')->updateOrInsert(['name' => $name], ['value' => $value]);
            }
        }
    }

    /** @return array<string, string> */
    private function profileRequiredValues(): array
    {
        return [
            'title' => 'ZZ CDN Website',
            'short_title' => 'ZZ CDN',
            'footer' => 'Footer uji CDN',
            'meta_tags_description' => 'Deskripsi uji CDN upload.',
            'meta_tags_keywords' => 'uji, cdn, upload',
            'meta_tags_author' => 'ZZ Tester',
        ];
    }

    private function snapshotWebsiteConfig(): void
    {
        $this->snapshot = [];

        foreach (self::SNAPSHOT_KEYS as $name) {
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

        foreach (self::SNAPSHOT_KEYS as $name) {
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

    /** @return list<string> */
    private function listUploadFiles(): array
    {
        $names = [];

        foreach (glob($this->uploadDir.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (is_file($path)) {
                $names[] = basename($path);
            }
        }

        sort($names);

        return $names;
    }

    private function cleanupUploadFiles(): void
    {
        foreach ($this->cleanupFiles as $path) {
            if (is_string($path) && $path !== '' && is_file($path)) {
                @unlink($path);
            }
        }

        foreach (glob($this->uploadDir.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (! is_file($path)) {
                continue;
            }

            $base = basename($path);

            if (in_array($base, $this->uploadBaseline, true)) {
                continue;
            }

            if (preg_match('/^[0-9a-f]{32}\.[a-z0-9]+$/', $base) !== 1) {
                continue;
            }

            $referenced = DB::table('website_config')
                ->where('value', 'assets/upload/'.$base)
                ->exists();

            if (! $referenced) {
                @unlink($path);
            }
        }

        $this->cleanupFiles = [];
    }

    private function cleanupTestAdmin(): void
    {
        DB::table('admin')->where('username', self::TEST_USERNAME)->delete();
    }
}
