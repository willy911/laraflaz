<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Uji persistensi query list (`search` + `rows`) pada redirect sukses aksi
 * mutasi admin kategori layanan (`store`, `update`, `destroy`, `bulkDestroy`)
 * agar pilihan baris per halaman tidak kembali ke default setelah delete.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test SKIP bila bukan, dan MENGASSERT
 * database terpilih. Data disposable berawalan "ZZ RS" dibersihkan di
 * setUp/tearDown.
 */
class ServiceCategoryRowsPersistenceTest extends TestCase
{
    private const DISPOSABLE_PREFIX = 'ZZ RS';

    private const INDEX_PATH = '/admin/service-category';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ServiceCategoryRowsPersistenceTest requires DB_DATABASE=fp_test_dev.');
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

    public function test_destroy_redirect_preserves_search_and_rows_and_deletes_services(): void
    {
        $admin = $this->requireAdmin();
        $category = $this->createDisposableCategory('Destroy');
        $serviceIds = [
            $this->createDisposableService($category['id'], 'Destroy 1'),
            $this->createDisposableService($category['id'], 'Destroy 2'),
        ];

        $query = ['search' => self::DISPOSABLE_PREFIX, 'rows' => '25'];
        $response = $this->actingAs($admin, 'admin')
            ->delete(self::INDEX_PATH.'/'.$category['id'].'?'.http_build_query($query));

        $this->assertRedirectQuery($response, self::INDEX_PATH, $query);
        $response->assertSessionHas('responseSuccess', function ($message) use ($category): bool {
            return is_string($message) && str_contains($message, 'Data #'.$category['id'].' berhasil dihapus.');
        });

        $this->assertNull(DB::table('service_category')->where('id', $category['id'])->first());

        foreach ($serviceIds as $serviceId) {
            $this->assertNull(DB::table('service')->where('id', $serviceId)->first());
        }
    }

    public function test_bulk_destroy_redirect_preserves_search_and_rows_and_deletes_data(): void
    {
        $admin = $this->requireAdmin();
        $first = $this->createDisposableCategory('Bulk A');
        $second = $this->createDisposableCategory('Bulk B');
        $serviceFirst = $this->createDisposableService($first['id'], 'Bulk 1');
        $serviceSecond = $this->createDisposableService($second['id'], 'Bulk 2');

        $query = ['search' => self::DISPOSABLE_PREFIX, 'rows' => '25'];
        $response = $this->actingAs($admin, 'admin')
            ->post(self::INDEX_PATH.'/bulk-delete?'.http_build_query($query), [
                'ids' => [$first['id'], $second['id']],
            ]);

        $this->assertRedirectQuery($response, self::INDEX_PATH, $query);
        $response->assertSessionHas('responseSuccess', function ($message): bool {
            return is_string($message)
                && str_contains($message, '2 kategori berhasil dihapus beserta 2 layanan terkait.');
        });

        $this->assertNull(DB::table('service_category')->where('id', $first['id'])->first());
        $this->assertNull(DB::table('service_category')->where('id', $second['id'])->first());
        $this->assertNull(DB::table('service')->where('id', $serviceFirst)->first());
        $this->assertNull(DB::table('service')->where('id', $serviceSecond)->first());
    }

    public function test_store_redirect_preserves_search_and_rows(): void
    {
        $admin = $this->requireAdmin();
        $name = self::DISPOSABLE_PREFIX.' Store '.Str::lower(Str::random(6));

        $query = ['search' => self::DISPOSABLE_PREFIX, 'rows' => '25'];
        $response = $this->actingAs($admin, 'admin')
            ->post(self::INDEX_PATH.'?'.http_build_query($query), ['name' => $name]);

        $this->assertRedirectQuery($response, self::INDEX_PATH, $query);
        $response->assertSessionHas('responseSuccess', function ($message): bool {
            return is_string($message) && str_contains($message, 'berhasil ditambahkan.');
        });

        $created = DB::table('service_category')->where('name', $name)->first();
        $this->assertNotNull($created, 'store() must create the disposable category.');
    }

    public function test_update_redirect_preserves_search_and_rows(): void
    {
        $admin = $this->requireAdmin();
        $category = $this->createDisposableCategory('Update');
        $newName = self::DISPOSABLE_PREFIX.' Updated '.Str::lower(Str::random(6));

        $query = ['search' => self::DISPOSABLE_PREFIX, 'rows' => '25'];
        $response = $this->actingAs($admin, 'admin')
            ->patch(self::INDEX_PATH.'/'.$category['id'].'?'.http_build_query($query), [
                'name' => $newName,
            ]);

        $this->assertRedirectQuery($response, self::INDEX_PATH, $query);
        $response->assertSessionHas('responseSuccess', function ($message) use ($category): bool {
            return is_string($message)
                && str_contains($message, 'Data #'.$category['id'].' berhasil diperbarui.');
        });

        $updated = DB::table('service_category')->where('id', $category['id'])->first();
        $this->assertNotNull($updated);
        $this->assertSame($newName, $updated->name);
    }

    public function test_invalid_rows_is_not_preserved_while_valid_search_is(): void
    {
        $admin = $this->requireAdmin();
        $category = $this->createDisposableCategory('Invalid Rows');
        $newName = self::DISPOSABLE_PREFIX.' Invalid Rows '.Str::lower(Str::random(6));

        $response = $this->actingAs($admin, 'admin')
            ->patch(
                self::INDEX_PATH.'/'.$category['id'].'?'.http_build_query([
                    'search' => self::DISPOSABLE_PREFIX,
                    'rows' => '999',
                ]),
                ['name' => $newName]
            );

        $this->assertRedirectQuery($response, self::INDEX_PATH, ['search' => self::DISPOSABLE_PREFIX]);
        $response->assertSessionHas('responseSuccess');
    }

    public function test_redirect_without_query_stays_plain_index(): void
    {
        $admin = $this->requireAdmin();
        $category = $this->createDisposableCategory('Plain');

        $response = $this->actingAs($admin, 'admin')
            ->delete(self::INDEX_PATH.'/'.$category['id']);

        $response->assertRedirect(self::INDEX_PATH);
        $this->assertRedirectQuery($response, self::INDEX_PATH, []);
        $response->assertSessionHas('responseSuccess', function ($message) use ($category): bool {
            return is_string($message) && str_contains($message, 'Data #'.$category['id'].' berhasil dihapus.');
        });
    }

    /**
     * @param  array<string, string>  $expectedQuery
     */
    private function assertRedirectQuery(TestResponse $response, string $expectedPath, array $expectedQuery): void
    {
        $response->assertStatus(302);

        $location = (string) $response->headers->get('Location');
        $this->assertNotSame('', $location, 'Redirect must carry a Location header.');

        $this->assertSame($expectedPath, parse_url($location, PHP_URL_PATH), 'Redirect path mismatch.');

        $actualQuery = [];
        parse_str((string) (parse_url($location, PHP_URL_QUERY) ?? ''), $actualQuery);

        ksort($actualQuery);
        ksort($expectedQuery);

        $this->assertSame($expectedQuery, $actualQuery, 'Redirect query mismatch.');
    }

    private function requireAdmin(): Admin
    {
        $admin = Admin::query()->first();

        if ($admin === null) {
            $this->markTestSkipped('ServiceCategoryRowsPersistenceTest needs at least one existing admin row.');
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
        $slug = 'zz-rs-'.Str::slug($label).'-'.$suffix;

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

    private function createDisposableService(int $categoryId, string $label): int
    {
        return (int) DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => 0,
            'api_service_id' => 0,
            'name' => self::DISPOSABLE_PREFIX.' Layanan '.$label.' '.Str::lower(Str::random(6)),
            'description' => 'Layanan disposable ZZ RS.',
            'price' => 10000,
            'profit' => 100,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 100,
            'status' => 1,
            'api' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 0,
            'type' => 'Default',
            'time' => 'New Service',
            'updated_at' => now(),
        ]);
    }

    private function cleanupDisposableData(): void
    {
        $categoryIds = DB::table('service_category')
            ->where('name', 'like', self::DISPOSABLE_PREFIX.'%')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        DB::table('service')
            ->where('name', 'like', self::DISPOSABLE_PREFIX.'%')
            ->delete();

        if ($categoryIds !== []) {
            DB::table('service')->whereIn('service_category_id', $categoryIds)->delete();
            DB::table('service_category')->whereIn('id', $categoryIds)->delete();
        }
    }
}
