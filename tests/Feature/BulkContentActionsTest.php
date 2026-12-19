<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AutoDescController;
use App\Http\Controllers\Admin\ReplaceKeywordController;
use App\Http\Controllers\Admin\ServiceCategoryController;
use App\Http\Controllers\Admin\ServiceRecommendedController;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Uji aksi hapus massal (bulkDestroy) untuk replace_keyword, auto_desc,
 * service_recommended, dan service_category dengan memanggil controller
 * langsung (route bulk diwiring terpisah). WAJIB DB_DATABASE=fp_test_dev —
 * test SKIP bila bukan, dan MENGASSERT nama database terpilih. Semua data
 * uji memakai prefix "zz_bulk_" dan dibersihkan di setUp/tearDown.
 */
class BulkContentActionsTest extends TestCase
{
    private const ADMIN_USERNAME = 'zz_bulk_owner';

    /** @var array<int, int> */
    private array $recommendationIds = [];

    /** @var array<int, int> */
    private array $serviceIds = [];

    /** @var array<int, int> */
    private array $categoryIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Bulk content action tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->actingAs($this->makeOwnerAdmin(), 'admin');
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

    public function test_replace_keyword_bulk_destroy_deletes_selected_rows_and_flashes_success(): void
    {
        $first = $this->insertKeyword();
        $second = $this->insertKeyword();
        $untouched = $this->insertKeyword();

        $response = app(ReplaceKeywordController::class)->bulkDestroy(
            $this->makeRequest('POST', '/admin/replace-keyword/bulk-delete', [
                'ids' => [$first, $second],
            ], ['HTTP_X_INERTIA' => 'true'])
        );

        $this->assertRedirectTo($response, '/admin/replace-keyword');
        $this->assertFlashSuccess($response, '2 data replace keyword berhasil dihapus.');

        $this->assertNull(DB::table('replace_keyword')->where('id', $first)->first());
        $this->assertNull(DB::table('replace_keyword')->where('id', $second)->first());
        $this->assertNotNull(
            DB::table('replace_keyword')->where('id', $untouched)->first(),
            'Unselected replace_keyword row must remain.'
        );
    }

    public function test_auto_desc_bulk_destroy_returns_json_when_requested(): void
    {
        $first = $this->insertAutoDesc();
        $second = $this->insertAutoDesc();
        $untouched = $this->insertAutoDesc();

        $response = app(AutoDescController::class)->bulkDestroy(
            $this->makeRequest('POST', '/admin/auto-desc/bulk-delete', [
                'ids' => [$first, $second],
            ], ['HTTP_ACCEPT' => 'application/json'])
        );

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertTrue($payload['status'] ?? null);
        $this->assertStringContainsString('2 data auto desc berhasil dihapus.', (string) ($payload['message'] ?? ''));

        $this->assertNull(DB::table('auto_desc')->where('id', $first)->first());
        $this->assertNull(DB::table('auto_desc')->where('id', $second)->first());
        $this->assertNotNull(DB::table('auto_desc')->where('id', $untouched)->first());
    }

    public function test_service_recommended_bulk_destroy_deletes_selected_rows(): void
    {
        $categoryId = $this->insertCategory();
        $serviceA = $this->insertService($categoryId);
        $serviceB = $this->insertService($categoryId);
        $serviceC = $this->insertService($categoryId);

        $first = $this->insertRecommendation($serviceA);
        $second = $this->insertRecommendation($serviceB);
        $untouched = $this->insertRecommendation($serviceC);

        $response = app(ServiceRecommendedController::class)->bulkDestroy(
            $this->makeRequest('POST', '/admin/service-recommended/bulk-delete', [
                'ids' => [$first, $second],
            ], ['HTTP_X_INERTIA' => 'true'])
        );

        $this->assertRedirectTo($response, '/admin/service-recommended');
        $this->assertFlashSuccess($response, '2 layanan rekomendasi berhasil dihapus.');

        $this->assertNull(DB::table('service_recommended')->where('id', $first)->first());
        $this->assertNull(DB::table('service_recommended')->where('id', $second)->first());
        $this->assertNotNull(DB::table('service_recommended')->where('id', $untouched)->first());
        $this->assertNotNull(DB::table('service')->where('id', $serviceA)->first());
        $this->assertNotNull(DB::table('service')->where('id', $serviceB)->first());
    }

    public function test_service_category_bulk_destroy_cascades_to_services(): void
    {
        $categoryA = $this->insertCategory();
        $categoryB = $this->insertCategory();
        $categoryC = $this->insertCategory();

        $serviceA1 = $this->insertService($categoryA);
        $serviceA2 = $this->insertService($categoryA);
        $serviceB1 = $this->insertService($categoryB);
        $serviceC1 = $this->insertService($categoryC);

        $response = app(ServiceCategoryController::class)->bulkDestroy(
            $this->makeRequest('POST', '/admin/service-category/bulk-delete', [
                'ids' => [$categoryA, $categoryB],
            ], ['HTTP_X_INERTIA' => 'true'])
        );

        $this->assertRedirectTo($response, '/admin/service-category');
        $this->assertFlashSuccess($response, '2 kategori berhasil dihapus beserta 3 layanan terkait.');

        $this->assertNull(DB::table('service_category')->where('id', $categoryA)->first());
        $this->assertNull(DB::table('service_category')->where('id', $categoryB)->first());
        $this->assertNull(DB::table('service')->where('id', $serviceA1)->first());
        $this->assertNull(DB::table('service')->where('id', $serviceA2)->first());
        $this->assertNull(DB::table('service')->where('id', $serviceB1)->first());

        $this->assertNotNull(
            DB::table('service_category')->where('id', $categoryC)->first(),
            'Unselected category must remain.'
        );
        $this->assertNotNull(
            DB::table('service')->where('id', $serviceC1)->first(),
            'Service in unselected category must remain.'
        );
    }

    public function test_bulk_destroy_validates_ids_array(): void
    {
        $this->expectException(ValidationException::class);

        app(ReplaceKeywordController::class)->bulkDestroy(
            $this->makeRequest('POST', '/admin/replace-keyword/bulk-delete', ['ids' => []])
        );
    }

    private function makeOwnerAdmin(): Admin
    {
        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Bulk Content Test Owner',
            'level' => 'owner',
        ]);

        return Admin::query()->where('username', self::ADMIN_USERNAME)->firstOrFail();
    }

    private function insertKeyword(): int
    {
        return (int) DB::table('replace_keyword')->insertGetId([
            'name' => 'zz_bulk_kw_'.Str::random(10),
            'target' => 'zz_bulk_target',
        ]);
    }

    private function insertAutoDesc(): int
    {
        return (int) DB::table('auto_desc')->insertGetId([
            'name' => 'zz_bulk_auto_'.Str::random(10),
            'description' => 'Deskripsi disposable ZZ bulk.',
        ]);
    }

    private function insertCategory(): int
    {
        $id = (int) DB::table('service_category')->insertGetId([
            'slug' => 'zz-bulk-cat-'.Str::lower(Str::random(10)),
            'name' => 'ZZ Bulk Category '.Str::random(10),
        ]);
        $this->categoryIds[] = $id;

        return $id;
    }

    private function insertService(int $categoryId): int
    {
        $id = (int) DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => 0,
            'api_service_id' => 0,
            'name' => 'zz_bulk_svc_'.Str::random(10),
            'description' => 'Layanan disposable ZZ bulk.',
            'price' => 1000,
            'profit' => 100,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 100,
            'status' => 0,
            'api' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 0,
            'type' => 'Default',
            'time' => 'New Service',
            'updated_at' => now(),
        ]);
        $this->serviceIds[] = $id;

        return $id;
    }

    private function insertRecommendation(int $serviceId): int
    {
        $id = (int) DB::table('service_recommended')->insertGetId([
            'service_id' => $serviceId,
            'created_at' => now(),
        ]);
        $this->recommendationIds[] = $id;

        return $id;
    }

    private function assertRedirectTo(RedirectResponse $response, string $path): void
    {
        $this->assertSame(302, $response->getStatusCode(), 'Bulk delete must redirect.');
        $this->assertStringEndsWith($path, (string) $response->getTargetUrl(), "Redirect target must end with {$path}.");
    }

    private function assertFlashSuccess(RedirectResponse $response, string $expectedFragment): void
    {
        if (method_exists($response, 'getSession') && $response->getSession() !== null) {
            $this->assertStringContainsString(
                $expectedFragment,
                (string) $response->getSession()->get('responseSuccess', '')
            );
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $headers
     */
    private function makeRequest(string $method, string $uri, array $parameters = [], array $headers = []): Request
    {
        return Request::create($uri, $method, $parameters, [], [], $headers);
    }

    private function cleanupDisposableData(): void
    {
        if ($this->recommendationIds !== []) {
            DB::table('service_recommended')->whereIn('id', $this->recommendationIds)->delete();
            $this->recommendationIds = [];
        }

        DB::table('service_recommended')
            ->whereIn('service_id', function ($query): void {
                $query->select('id')->from('service')->where('name', 'like', 'zz_bulk_svc_%');
            })
            ->delete();

        if ($this->serviceIds !== []) {
            DB::table('service')->whereIn('id', $this->serviceIds)->delete();
            $this->serviceIds = [];
        }

        DB::table('service')->where('name', 'like', 'zz_bulk_svc_%')->delete();

        if ($this->categoryIds !== []) {
            DB::table('service_category')->whereIn('id', $this->categoryIds)->delete();
            $this->categoryIds = [];
        }

        DB::table('service_category')->where('name', 'like', 'ZZ Bulk Category %')->delete();
        DB::table('replace_keyword')->where('name', 'like', 'zz_bulk_kw_%')->delete();
        DB::table('auto_desc')->where('name', 'like', 'zz_bulk_auto_%')->delete();
        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
