<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\DepositMethodController;
use App\Models\Admin;
use App\Services\Media\ImageUploadService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Uji T13: unggahan SVG ditolak di validasi Banner/DepositMethod dan
 * dipertahankan sebagai pertahanan berlapis di ImageUploadService.
 *
 * Test memakai SQLite in-memory (bukan koneksi database aplikasi) serta
 * Http::fake(), sehingga tidak menulis DB nyata dan tidak memanggil jaringan.
 */
class UploadSvgRejectionTest extends TestCase
{
    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $this->assertSame('sqlite', DB::connection()->getDriverName());

        Schema::create('website_config', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('value')->nullable();
        });

        Schema::create('banner', function (Blueprint $table): void {
            $table->id();
            $table->string('image')->nullable();
            $table->string('url')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('deposit_method', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('type')->nullable();
            $table->string('category')->nullable();
            $table->float('rate')->nullable();
            $table->text('description')->nullable();
            $table->float('min_deposit')->nullable();
            $table->string('payment_gateway')->nullable();
            $table->string('payment_gateway_code')->nullable();
            $table->text('image')->nullable();
            $table->integer('status')->nullable();
        });

        $this->admin = new Admin;
        $this->admin->id = 1;
        $this->admin->level = 'owner';

        Storage::fake('public');
        Http::fake();
    }

    public function test_banner_rejects_svg_on_store_and_update_but_accepts_png(): void
    {
        $controller = app(BannerController::class);

        try {
            $controller->store($this->makeRequest(
                'POST',
                '/admin/banner',
                ['url' => 'https://example.test/zz-svg-banner'],
                ['image' => $this->fakeSvg()]
            ));
            $this->fail('Banner store harus menolak SVG.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('image', $exception->errors());
        }

        $this->assertSame(0, DB::table('banner')->count(), 'Banner SVG tidak boleh tersimpan.');

        $existingUrl = 'https://example.test/zz-existing-banner';
        DB::table('banner')->insert([
            'image' => 'images/uploads/banner/old.png',
            'url' => $existingUrl,
            'created_at' => now()->toDateTimeString(),
        ]);
        $bannerId = (int) DB::table('banner')->value('id');

        try {
            $controller->update($this->makeRequest(
                'PUT',
                "/admin/banner/{$bannerId}",
                ['url' => 'https://example.test/zz-changed-banner'],
                ['image' => $this->fakeSvg()]
            ), $bannerId);
            $this->fail('Banner update harus menolak SVG.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('image', $exception->errors());
        }

        $row = DB::table('banner')->where('id', $bannerId)->first();
        $this->assertSame($existingUrl, $row->url);
        $this->assertSame('images/uploads/banner/old.png', $row->image);

        $response = $controller->store($this->makeRequest(
            'POST',
            '/admin/banner',
            ['url' => 'https://example.test/zz-png-banner'],
            ['image' => UploadedFile::fake()->image('valid-banner.png', 16, 16)]
        ));

        $this->assertSame(302, $response->getStatusCode());

        $created = DB::table('banner')->where('url', 'https://example.test/zz-png-banner')->first();
        $this->assertNotNull($created, 'Banner PNG valid harus tersimpan.');
        $this->assertStringStartsWith('images/uploads/banner/', (string) $created->image);
    }

    public function test_deposit_method_rejects_svg_on_store_and_update_but_accepts_png(): void
    {
        $controller = app(DepositMethodController::class);

        $payload = [
            'name' => 'zz_svg_method',
            'type' => 'manual',
            'category' => 'bank',
            'rate' => 1,
            'description' => 'Metode uji disposable.',
            'min_deposit' => 10000,
            'status' => 1,
        ];

        try {
            $controller->store($this->makeRequest(
                'POST',
                '/admin/deposit-method',
                $payload,
                ['image' => $this->fakeSvg()]
            ));
            $this->fail('DepositMethod store harus menolak SVG.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('image', $exception->errors());
        }

        $this->assertSame(0, DB::table('deposit_method')->count(), 'Deposit method SVG tidak boleh tersimpan.');

        DB::table('deposit_method')->insert([
            'name' => 'zz_existing_method',
            'type' => 'manual',
            'category' => 'bank',
            'rate' => 1,
            'description' => 'Metode uji disposable.',
            'min_deposit' => 10000,
            'image' => 'assets/upload/old.png',
            'status' => 1,
        ]);
        $methodId = (int) DB::table('deposit_method')->value('id');

        try {
            $controller->update($this->makeRequest(
                'PUT',
                "/admin/deposit-method/{$methodId}",
                array_merge($payload, ['name' => 'zz_existing_method', 'description' => 'Diubah.']),
                ['image' => $this->fakeSvg()]
            ), $methodId);
            $this->fail('DepositMethod update harus menolak SVG.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('image', $exception->errors());
        }

        $row = DB::table('deposit_method')->where('id', $methodId)->first();
        $this->assertSame('assets/upload/old.png', $row->image);
        $this->assertSame('Metode uji disposable.', $row->description);

        $response = $controller->store($this->makeRequest(
            'POST',
            '/admin/deposit-method',
            array_merge($payload, ['name' => 'zz_png_method']),
            ['image' => UploadedFile::fake()->image('valid-method.png', 16, 16)]
        ));

        $this->assertSame(302, $response->getStatusCode());

        $created = DB::table('deposit_method')->where('name', 'zz_png_method')->first();
        $this->assertNotNull($created, 'Deposit method PNG valid harus tersimpan.');
        $this->assertStringStartsWith('assets/upload/', (string) $created->image);
    }

    public function test_image_upload_service_rejects_svg_before_http_even_when_cdn_configured(): void
    {
        $this->configureCdn();
        Http::fake(['*' => Http::response('', 200)]);

        $service = app(ImageUploadService::class);
        $this->assertTrue($service->isConfigured(), 'Fixture CDN in-memory harus lengkap.');

        $files = [
            'ekstensi .svg' => UploadedFile::fake()->createWithContent(
                'x.svg',
                '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'
            ),
            'ekstensi .SVG' => UploadedFile::fake()->createWithContent(
                'X.SVG',
                '<svg xmlns="http://www.w3.org/2000/svg"></svg>'
            ),
            'MIME image/svg+xml' => UploadedFile::fake()->create('disguised.png', 5, 'image/svg+xml'),
        ];

        foreach ($files as $label => $file) {
            $this->assertNull(
                $service->upload($file, 'assets/upload'),
                "SVG ({$label}) harus ditolak ImageUploadService."
            );
        }

        Http::assertNothingSent();
    }

    public function test_image_upload_service_still_uploads_png_when_configured(): void
    {
        $this->configureCdn();
        Http::fake(['*' => Http::response('', 200)]);

        $service = app(ImageUploadService::class);
        $url = $service->upload(UploadedFile::fake()->image('valid.png', 12, 12), 'assets/upload');

        $this->assertNotNull($url);
        $this->assertStringStartsWith('https://cdn.test/assets/upload/', $url);
        Http::assertSentCount(1);
    }

    private function fakeSvg(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'x.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'
        );
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $files
     */
    private function makeRequest(string $method, string $uri, array $parameters = [], array $files = []): Request
    {
        $request = Request::create($uri, $method, $parameters, [], $files);
        $request->setUserResolver(fn ($guard = null) => $this->admin);

        return $request;
    }

    private function configureCdn(): void
    {
        $values = [
            'cdn_url' => 'https://cdn.test',
            'cdn_endpoint' => 'https://r2.test',
            'cdn_bucket' => 'bucket-test',
            'cdn_region' => 'auto',
            'cdn_access_key_id' => 'AKIAZZTEST',
            'cdn_secret_access_key' => 'zz-test-secret',
        ];

        foreach ($values as $name => $value) {
            DB::table('website_config')->insert([
                'name' => $name,
                'value' => $value,
            ]);
        }
    }
}
