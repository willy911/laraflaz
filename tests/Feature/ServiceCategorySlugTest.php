<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ServiceCategoryController;
use App\Models\Admin;
use App\Models\ServiceCategory;
use App\Support\LegacyText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji slug kategori layanan bersih dari mojibake/entitas HTML/bracket.
 * WAJIB DB_DATABASE=fp_test_dev — data disposable berawalan "ZZ Slug Uji"
 * selalu dibersihkan di tearDown, termasuk saat test gagal.
 */
class ServiceCategorySlugTest extends TestCase
{
    private const DISPOSABLE_PREFIX = 'ZZ Slug Uji';

    private const ADMIN_USERNAME = 'zz_slug_owner';

    /** @var array<int, int> */
    private array $createdIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ServiceCategorySlugTest requires DB_DATABASE=fp_test_dev.');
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

    public function test_legacy_category_slugs_are_read_clean(): void
    {
        $category = ServiceCategory::query()->find(1483);
        $this->assertNotNull($category, 'fp_test_dev must contain service_category id 1483.');
        $this->assertSame('tiktok-followers-almost-non-drop', $category->slug);
        $this->assertStringNotContainsString('á', (string) $category->slug);
        $this->assertStringNotContainsString('&amp;', (string) $category->slug);
        $this->assertStringNotContainsString('[', (string) $category->slug);

        $liveLikes = ServiceCategory::query()->find(1474);
        $this->assertNotNull($liveLikes, 'fp_test_dev must contain service_category id 1474.');
        $this->assertSame('tiktok-live-likes-pk-provider', $liveLikes->slug);
        $this->assertStringNotContainsString('&amp;', (string) $liveLikes->slug);

        $threads = ServiceCategory::query()->find(1354);
        $this->assertNotNull($threads, 'fp_test_dev must contain service_category id 1354.');
        $this->assertSame('threads-services-main-provider', $threads->slug);
    }

    public function test_store_cleans_name_and_slug(): void
    {
        $input = self::DISPOSABLE_PREFIX.' &amp; á´ºá´±áµ‚ '.Str::random(5);

        app(ServiceCategoryController::class)->store($this->makeRequest('POST', '/admin/service-category', [
            'name' => $input,
        ]));

        $expectedName = (string) LegacyText::repairName(trim($input));
        $row = DB::table('service_category')->where('name', $expectedName)->first();
        $this->assertNotNull($row, 'Category must be created via store() with a repaired name.');
        $this->createdIds[] = (int) $row->id;

        $this->assertSame($expectedName, $row->name);
        $this->assertStringNotContainsString('á´º', (string) $row->name);
        $this->assertStringNotContainsString('&amp;', (string) $row->name);
        $this->assertStringContainsString('&', (string) $row->name);
        $this->assertStringContainsString('ᴺᴱᵂ', (string) $row->name);

        $this->assertSame(Str::slug($expectedName), $row->slug);
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) $row->slug);
        $this->assertStringNotContainsString('á', (string) $row->slug);
        $this->assertStringNotContainsString('&', (string) $row->slug);
        $this->assertStringNotContainsString('[', (string) $row->slug);

        $model = ServiceCategory::query()->find($row->id);
        $this->assertNotNull($model);
        $this->assertSame($row->slug, $model->slug);

        app(ServiceCategoryController::class)->destroy(
            $this->makeRequest('DELETE', "/admin/service-category/{$row->id}"),
            (int) $row->id
        );

        $this->assertFalse(DB::table('service_category')->where('id', $row->id)->exists());
    }

    public function test_update_cleans_name_and_slug(): void
    {
        $initialName = self::DISPOSABLE_PREFIX.' Awal '.Str::random(5);

        app(ServiceCategoryController::class)->store($this->makeRequest('POST', '/admin/service-category', [
            'name' => $initialName,
        ]));

        $row = DB::table('service_category')->where('name', $initialName)->first();
        $this->assertNotNull($row, 'Category must be created via store() before update.');
        $this->createdIds[] = (int) $row->id;

        // Simulasikan slug legacy kotor di DB untuk memastikan update menimpanya bersih.
        DB::table('service_category')->where('id', $row->id)->update([
            'slug' => 'legacy-á´ºá´±áµ‚-&amp;-[-provider-]',
        ]);

        $updateInput = self::DISPOSABLE_PREFIX.' Edit &amp; á´ºá´±áµ‚ '.Str::random(5);
        app(ServiceCategoryController::class)->update($this->makeRequest('PUT', "/admin/service-category/{$row->id}", [
            'name' => $updateInput,
        ]), (int) $row->id);

        $updated = DB::table('service_category')->where('id', $row->id)->first();
        $this->assertNotNull($updated);

        $expectedName = (string) LegacyText::repairName(trim($updateInput));
        $this->assertSame($expectedName, $updated->name);
        $this->assertStringNotContainsString('á´º', (string) $updated->name);
        $this->assertStringNotContainsString('&amp;', (string) $updated->name);
        $this->assertStringContainsString('&', (string) $updated->name);
        $this->assertStringContainsString('ᴺᴱᵂ', (string) $updated->name);

        $this->assertSame(Str::slug($expectedName), $updated->slug);
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) $updated->slug);
        $this->assertStringNotContainsString('á', (string) $updated->slug);
        $this->assertStringNotContainsString('&', (string) $updated->slug);
        $this->assertStringNotContainsString('[', (string) $updated->slug);

        $model = ServiceCategory::query()->find($row->id);
        $this->assertNotNull($model);
        $this->assertSame($updated->slug, $model->slug);

        app(ServiceCategoryController::class)->destroy(
            $this->makeRequest('DELETE', "/admin/service-category/{$row->id}"),
            (int) $row->id
        );

        $this->assertFalse(DB::table('service_category')->where('id', $row->id)->exists());
    }

    private function makeOwnerAdmin(): Admin
    {
        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Service Category Slug Test Owner',
            'level' => 'owner',
        ]);

        return Admin::query()->where('username', self::ADMIN_USERNAME)->firstOrFail();
    }

    private function makeRequest(string $method, string $uri, array $parameters = []): Request
    {
        return Request::create($uri, $method, $parameters, server: ['HTTP_X_INERTIA' => 'true']);
    }

    private function cleanupDisposableData(): void
    {
        if ($this->createdIds !== []) {
            $ids = $this->createdIds;
            DB::table('service')->whereIn('service_category_id', $ids)->delete();
            DB::table('service_category')->whereIn('id', $ids)->delete();
            $this->createdIds = [];
        }

        $categoryIds = DB::table('service_category')
            ->where('name', 'like', self::DISPOSABLE_PREFIX.'%')
            ->pluck('id');
        if ($categoryIds->isNotEmpty()) {
            DB::table('service')->whereIn('service_category_id', $categoryIds)->delete();
            DB::table('service_category')->whereIn('id', $categoryIds)->delete();
        }

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
