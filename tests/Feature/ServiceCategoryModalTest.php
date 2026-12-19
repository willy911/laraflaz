<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji dukungan modal edit kategori layanan di halaman index:
 * `GET /admin/service-category/{id}/edit` mengembalikan JSON untuk request
 * AJAX dan redirect ke `/admin/service-category?edit={id}` untuk akses
 * langsung. Index meneruskan prop `openEditId` agar modal terbuka otomatis.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test SKIP bila bukan, dan MENGASSERT
 * database terpilih. Data disposable berawalan "ZZ MODAL" dibersihkan di
 * setUp/tearDown.
 */
class ServiceCategoryModalTest extends TestCase
{
    private const DISPOSABLE_PREFIX = 'ZZ MODAL';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ServiceCategoryModalTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();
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

    public function test_edit_endpoint_returns_json_for_ajax_request(): void
    {
        $admin = $this->requireAdmin();
        $category = $this->createDisposableCategory('A');

        $response = $this->actingAs($admin, 'admin')
            ->getJson('/admin/service-category/'.$category['id'].'/edit');

        $response->assertOk();
        $response->assertJsonPath('category.id', $category['id']);
        $response->assertJsonPath('category.name', $category['name']);
        $response->assertJsonPath('category.slug', $category['slug']);
    }

    public function test_edit_endpoint_redirects_direct_access_to_index_with_edit_query(): void
    {
        $admin = $this->requireAdmin();
        $category = $this->createDisposableCategory('B');

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/service-category/'.$category['id'].'/edit');

        $response->assertRedirect('/admin/service-category?edit='.$category['id']);
    }

    public function test_index_passes_open_edit_id_prop_from_edit_query(): void
    {
        $admin = $this->requireAdmin();
        $category = $this->createDisposableCategory('C');

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/service-category?edit='.$category['id']);

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/service-categories/Index')
            ->where('openEditId', $category['id']));

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/service-category');

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/service-categories/Index')
            ->where('openEditId', null));
    }

    public function test_update_redirects_to_index_with_flash_and_validates_name(): void
    {
        $admin = $this->requireAdmin();
        $category = $this->createDisposableCategory('D');
        $newName = self::DISPOSABLE_PREFIX.' Updated '.Str::random(5);

        $response = $this->actingAs($admin, 'admin')
            ->from('/admin/service-category?edit='.$category['id'])
            ->put('/admin/service-category/'.$category['id'], ['name' => $newName]);

        $response->assertRedirect('/admin/service-category');
        $response->assertSessionHas('responseSuccess', function ($message) use ($category): bool {
            return is_string($message) && str_contains($message, '#'.$category['id']);
        });

        $updated = DB::table('service_category')->where('id', $category['id'])->first();
        $this->assertNotNull($updated);
        $this->assertSame($newName, $updated->name);
        $this->assertSame(Str::slug($newName), $updated->slug);

        $response = $this->actingAs($admin, 'admin')
            ->from('/admin/service-category?edit='.$category['id'])
            ->put('/admin/service-category/'.$category['id'], ['name' => '']);

        $response->assertRedirect('/admin/service-category?edit='.$category['id']);
        $response->assertSessionHasErrors('name');

        $unchanged = DB::table('service_category')->where('id', $category['id'])->first();
        $this->assertNotNull($unchanged);
        $this->assertSame($newName, $unchanged->name);
    }

    private function requireAdmin(): Admin
    {
        $admin = Admin::query()->first();

        if ($admin === null) {
            $this->markTestSkipped('ServiceCategoryModalTest needs at least one existing admin row.');
        }

        return $admin;
    }

    /**
     * @return array{id: int, name: string, slug: string}
     */
    private function createDisposableCategory(string $label): array
    {
        $suffix = Str::lower(Str::random(6));
        $name = self::DISPOSABLE_PREFIX.' '.$label.' '.$suffix;
        $slug = 'zz-modal-'.Str::lower($label).'-'.$suffix;

        $id = (int) DB::table('service_category')->insertGetId([
            'slug' => $slug,
            'name' => $name,
        ]);

        return [
            'id' => $id,
            'name' => $name,
            'slug' => $slug,
        ];
    }

    private function cleanupDisposableData(): void
    {
        $categoryIds = DB::table('service_category')
            ->where('name', 'like', self::DISPOSABLE_PREFIX.'%')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($categoryIds !== []) {
            DB::table('service')->whereIn('service_category_id', $categoryIds)->delete();
            DB::table('service_category')->whereIn('id', $categoryIds)->delete();
        }
    }
}
