<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AutoDescController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\InfoController;
use App\Http\Controllers\Admin\PageController;
use App\Http\Controllers\Admin\ReplaceKeywordController;
use App\Http\Controllers\Admin\ServiceRecommendedController;
use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji enam modul CRUD konten admin (banner, page, info, auto_desc,
 * replace_keyword, service_recommended) dengan memanggil controller
 * langsung. WAJIB DB_DATABASE=fp_test_dev pada proses — test SKIP bila
 * bukan, dan MENGASSERT nama database terpilih. Test membuat admin
 * disposable `zz_admin_content` serta baris disposable berawalan
 * "zz_content"/"ZZ Content", dan selalu membersihkan semuanya di
 * tearDown termasuk berkas banner hasil unggahan (disk fake).
 */
class AdminContentCrudTest extends TestCase
{
    private const ADMIN_USERNAME = 'zz_admin_content';

    private Admin $admin;

    /** @var array<int, int> */
    private array $bannerIds = [];

    /** @var array<int, string> */
    private array $bannerPaths = [];

    /** @var array<int, int> */
    private array $recommendationIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin content CRUD tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Content Test',
            'level' => 'owner',
        ]);

        $this->admin = Admin::query()
            ->where('username', self::ADMIN_USERNAME)
            ->firstOrFail();

        $this->actingAs($this->admin, 'admin');
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_banner_create_update_destroy_on_disposable_row(): void
    {
        Storage::fake('public');

        $url = 'https://example.test/zz_content_banner_'.Str::random(8);
        $file = UploadedFile::fake()->image('zz-content-banner.jpg', 32, 32);

        $storeRequest = $this->makeRequest('POST', '/admin/banner', ['url' => $url], ['image' => $file]);
        $response = app(BannerController::class)->store($storeRequest);

        $this->assertRedirectTo($response, '/admin/banner');
        $this->assertFlashSuccess($response);

        $row = DB::table('banner')->where('url', $url)->first();
        $this->assertNotNull($row, 'Disposable banner must be created.');
        $bannerId = (int) $row->id;
        $this->bannerIds[] = $bannerId;
        $imagePath = (string) $row->image;
        $this->bannerPaths[] = $imagePath;

        $this->assertStringStartsWith('images/uploads/banner/', $imagePath);
        $this->assertTrue(Storage::disk('public')->exists($imagePath), 'Uploaded banner file must be stored.');
        $this->assertNotNull($row->created_at);

        // Update tanpa berkas baru: URL berubah, gambar dipertahankan.
        $newUrl = 'https://example.test/zz_content_banner_updated_'.Str::random(8);
        $updateResponse = app(BannerController::class)->update(
            $this->makeRequest('PUT', "/admin/banner/{$bannerId}", ['url' => $newUrl]),
            $bannerId
        );

        $this->assertRedirectTo($updateResponse, '/admin/banner');
        $updated = DB::table('banner')->where('id', $bannerId)->first();
        $this->assertSame($newUrl, $updated->url);
        $this->assertSame($imagePath, $updated->image, 'Banner image must be kept when no file is uploaded.');

        $destroyResponse = app(BannerController::class)->destroy($bannerId);
        $this->assertFlashSuccess($destroyResponse);
        $this->assertNull(DB::table('banner')->where('id', $bannerId)->first(), 'Disposable banner must be deleted.');
    }

    public function test_page_create_update_destroy_with_unique_slug(): void
    {
        $title = 'ZZ Content Page '.Str::random(8);

        $response = app(PageController::class)->store(
            $this->makeRequest('POST', '/admin/page', [
                'title' => $title,
                'content' => 'Konten disposable ZZ Content.',
            ])
        );

        $this->assertRedirectTo($response, '/admin/page');
        $this->assertFlashSuccess($response);

        $row = DB::table('page')->where('title', $title)->first();
        $this->assertNotNull($row, 'Disposable page must be created.');
        $pageId = (int) $row->id;
        $this->assertSame(Str::slug($title), $row->slug);

        $newTitle = 'ZZ Content Page Updated '.Str::random(8);
        $updateResponse = app(PageController::class)->update(
            $this->makeRequest('PUT', "/admin/page/{$pageId}", [
                'title' => $newTitle,
                'content' => 'Konten disposable ZZ Content diperbarui.',
            ]),
            $pageId
        );

        $this->assertRedirectTo($updateResponse, '/admin/page');
        $updated = DB::table('page')->where('id', $pageId)->first();
        $this->assertSame($newTitle, $updated->title);
        $this->assertSame(Str::slug($newTitle), $updated->slug, 'Slug must follow the updated title.');

        $destroyResponse = app(PageController::class)->destroy($pageId);
        $this->assertFlashSuccess($destroyResponse);
        $this->assertNull(DB::table('page')->where('id', $pageId)->first(), 'Disposable page must be deleted.');
    }

    public function test_info_create_and_destroy(): void
    {
        $content = 'ZZ Content Info '.Str::random(8);

        $response = app(InfoController::class)->store(
            $this->makeRequest('POST', '/admin/info', [
                'category' => 'info',
                'content' => $content,
                'is_popup' => 0,
            ])
        );

        $this->assertRedirectTo($response, '/admin/info');
        $this->assertFlashSuccess($response);

        $row = DB::table('info')->where('content', $content)->first();
        $this->assertNotNull($row, 'Disposable info must be created.');
        $this->assertSame('info', $row->category);
        $this->assertSame(0, (int) $row->is_popup);

        $destroyResponse = app(InfoController::class)->destroy((int) $row->id);
        $this->assertFlashSuccess($destroyResponse);
        $this->assertNull(DB::table('info')->where('id', $row->id)->first(), 'Disposable info must be deleted.');
    }

    public function test_auto_desc_create_and_destroy(): void
    {
        $name = 'zz_content_auto_'.Str::random(8);

        $response = app(AutoDescController::class)->store(
            $this->makeRequest('POST', '/admin/auto-desc', [
                'name' => $name,
                'description' => 'Deskripsi disposable ZZ Content.',
            ])
        );

        $this->assertRedirectTo($response, '/admin/auto-desc');
        $this->assertFlashSuccess($response);

        $row = DB::table('auto_desc')->where('name', $name)->first();
        $this->assertNotNull($row, 'Disposable auto_desc must be created.');

        $destroyResponse = app(AutoDescController::class)->destroy((int) $row->id);
        $this->assertFlashSuccess($destroyResponse);
        $this->assertNull(DB::table('auto_desc')->where('id', $row->id)->first(), 'Disposable auto_desc must be deleted.');
    }

    public function test_replace_keyword_create_and_destroy(): void
    {
        $name = 'zz_content_kw_'.Str::random(8);

        $response = app(ReplaceKeywordController::class)->store(
            $this->makeRequest('POST', '/admin/replace-keyword', [
                'name' => $name,
                'target' => 'zz_content_target',
            ])
        );

        $this->assertRedirectTo($response, '/admin/replace-keyword');
        $this->assertFlashSuccess($response);

        $row = DB::table('replace_keyword')->where('name', $name)->first();
        $this->assertNotNull($row, 'Disposable replace_keyword must be created.');
        $this->assertSame('zz_content_target', $row->target);

        $destroyResponse = app(ReplaceKeywordController::class)->destroy((int) $row->id);
        $this->assertFlashSuccess($destroyResponse);
        $this->assertNull(DB::table('replace_keyword')->where('id', $row->id)->first(), 'Disposable replace_keyword must be deleted.');
    }

    public function test_service_recommended_create_service_list_and_destroy(): void
    {
        // Layanan nyata read-only: aktif dan belum menjadi rekomendasi.
        $service = DB::table('service')
            ->where('status', 1)
            ->whereNotIn('id', DB::table('service_recommended')->select('service_id'))
            ->orderBy('id')
            ->first(['id', 'service_category_id', 'name']);

        $this->assertNotNull($service, 'fp_test_dev must have an active non-recommended service.');

        $response = app(ServiceRecommendedController::class)->store(
            $this->makeRequest('POST', '/admin/service-recommended', [
                'service_id' => (int) $service->id,
            ])
        );

        $this->assertRedirectTo($response, '/admin/service-recommended');
        $this->assertFlashSuccess($response);

        $row = DB::table('service_recommended')->where('service_id', $service->id)->first();
        $this->assertNotNull($row, 'Disposable service_recommended must be created.');
        $recommendationId = (int) $row->id;
        $this->recommendationIds[] = $recommendationId;

        $listResponse = app(ServiceRecommendedController::class)->serviceList(
            $this->makeRequest('GET', '/admin/service-recommended/service-list', [
                'service_category_id' => (int) $service->service_category_id,
            ])
        );
        $payload = $listResponse->getData(true);
        $this->assertIsArray($payload['data'] ?? null, 'serviceList must return a data array.');

        $ids = array_map(static fn (array $item): int => (int) $item['id'], $payload['data']);
        $this->assertContains((int) $service->id, $ids, 'serviceList must contain the active service of the category.');
        foreach ($payload['data'] as $item) {
            $this->assertArrayHasKey('id', $item);
            $this->assertArrayHasKey('name', $item);
        }

        $destroyResponse = app(ServiceRecommendedController::class)->destroy($recommendationId);
        $this->assertFlashSuccess($destroyResponse);
        $this->assertNull(
            DB::table('service_recommended')->where('id', $recommendationId)->first(),
            'Disposable service_recommended must be deleted.'
        );
    }

    private function assertRedirectTo(RedirectResponse $response, string $path): void
    {
        $this->assertSame(302, $response->getStatusCode(), 'Store/update must redirect.');
        $this->assertStringEndsWith($path, (string) $response->getTargetUrl(), "Redirect target must end with {$path}.");
    }

    private function assertFlashSuccess(RedirectResponse $response): void
    {
        if (method_exists($response, 'getSession') && $response->getSession() !== null) {
            $this->assertStringContainsString(
                'berhasil',
                (string) $response->getSession()->get('responseSuccess', '')
            );
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $files
     */
    private function makeRequest(string $method, string $uri, array $parameters = [], array $files = []): Request
    {
        return Request::create($uri, $method, $parameters, [], $files, ['HTTP_X_INERTIA' => 'true']);
    }

    private function cleanupDisposableData(): void
    {
        if ($this->bannerPaths !== []) {
            try {
                Storage::disk('public')->delete($this->bannerPaths);
            } catch (\Throwable) {
                // Disk fake hanya terpasang pada test banner; abaikan bila tidak.
            }
            $this->bannerPaths = [];
        }

        if ($this->bannerIds !== []) {
            DB::table('banner')->whereIn('id', $this->bannerIds)->delete();
            $this->bannerIds = [];
        }

        if ($this->recommendationIds !== []) {
            DB::table('service_recommended')->whereIn('id', $this->recommendationIds)->delete();
            $this->recommendationIds = [];
        }

        DB::table('banner')->where('url', 'like', 'https://example.test/zz_content_banner_%')->delete();
        DB::table('page')->where('title', 'like', 'ZZ Content Page %')->delete();
        DB::table('info')->where('content', 'like', 'ZZ Content Info %')->delete();
        DB::table('auto_desc')->where('name', 'like', 'zz_content_auto_%')->delete();
        DB::table('replace_keyword')->where('name', 'like', 'zz_content_kw_%')->delete();

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
