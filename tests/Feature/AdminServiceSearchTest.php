<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji pencarian daftar admin layanan (`GET /admin/service`): kata kunci
 * `search` harus mencocokkan ID layanan (`service.id`), API Layanan ID
 * (`service.api_service_id`), DAN nama layanan (`service.name`) — termasuk
 * pencarian parsial untuk kolom integer — tanpa membocorkan grup OR ke
 * filter kategori/status/rows.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test SKIP bila bukan, dan MENGASSERT
 * database terpilih. Data disposable berawalan "ZZ SEARCH" (kategori +
 * layanan dengan api_service_id unik) dibuat di test dan dibersihkan di
 * setUp/tearDown, termasuk saat test gagal.
 */
class AdminServiceSearchTest extends TestCase
{
    private const DISPOSABLE_PREFIX = 'ZZ SEARCH';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('AdminServiceSearchTest requires DB_DATABASE=fp_test_dev.');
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

    public function test_search_matches_service_id_partial(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        $serviceId = $fixtures['active']['id'];

        $response = $this->indexRequest($admin, ['search' => (string) $serviceId]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('filters.search', (string) $serviceId)
            ->where('services.data', function ($data) use ($serviceId): bool {
                return in_array($serviceId, $this->rowIds($data), true);
            }));

        // Pencarian parsial ID (potongan digit) juga harus menemukan layanan.
        $partialId = substr((string) $serviceId, -4);
        $partial = $this->indexRequest($admin, ['search' => $partialId]);
        $partial->assertOk();
        $partial->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('services.data', function ($data) use ($serviceId): bool {
                return in_array($serviceId, $this->rowIds($data), true);
            }));
    }

    public function test_search_matches_api_service_id(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        $service = $fixtures['active'];

        $response = $this->indexRequest($admin, ['search' => (string) $service['api_service_id']]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('filters.search', (string) $service['api_service_id'])
            ->where('services.data', function ($data) use ($service): bool {
                return in_array($service['id'], $this->rowIds($data), true);
            }));

        // Pencarian parsial api_service_id juga harus bekerja (CAST integer ke char).
        $partialApiServiceId = substr((string) $service['api_service_id'], 0, 5);
        $this->assertNotSame('', $partialApiServiceId);
        $partial = $this->indexRequest($admin, ['search' => $partialApiServiceId]);
        $partial->assertOk();
        $partial->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('services.data', function ($data) use ($service): bool {
                return in_array($service['id'], $this->rowIds($data), true);
            }));
    }

    public function test_search_matches_service_name_fragment_and_trims_search(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        $service = $fixtures['active'];
        $fragment = 'Fragment '.$fixtures['suffix'];

        // Spasi di awal/akhir harus di-trim dan tetap menemukan layanan.
        $response = $this->indexRequest($admin, ['search' => '  '.$fragment.'  ']);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('filters.search', $fragment)
            ->where('services.data', function ($data) use ($service): bool {
                return in_array($service['id'], $this->rowIds($data), true);
            }));
    }

    public function test_search_or_group_does_not_leak_into_category_filter(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        $service = $fixtures['active'];

        // Cocok lewat api_service_id + kategori yang benar -> ketemu.
        $matching = $this->indexRequest($admin, [
            'search' => (string) $service['api_service_id'],
            'category_id' => (string) $fixtures['category_id'],
        ]);
        $matching->assertOk();
        $matching->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('services.data', function ($data) use ($service): bool {
                return in_array($service['id'], $this->rowIds($data), true);
            }));

        // Cocok lewat api_service_id + kategori LAIN -> tidak boleh muncul.
        foreach (['category_id', 'service_category_id'] as $categoryParam) {
            $mismatch = $this->indexRequest($admin, [
                'search' => (string) $service['api_service_id'],
                $categoryParam => (string) $fixtures['other_category_id'],
            ]);
            $mismatch->assertOk();
            $mismatch->assertInertia(fn (Assert $page) => $page
                ->component('admin/services/Index')
                ->where('services.data', function ($data) use ($service): bool {
                    return ! in_array($service['id'], $this->rowIds($data), true);
                }));
        }
    }

    public function test_search_respects_status_and_rows_filters(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        $active = $fixtures['active'];
        $inactive = $fixtures['inactive'];

        // Cari nama + kategori + status=1: hanya yang aktif yang muncul.
        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'category_id' => (string) $fixtures['category_id'],
            'status' => '1',
            'rows' => '10',
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('filters.search', self::DISPOSABLE_PREFIX)
            ->where('filters.category_id', (string) $fixtures['category_id'])
            ->where('filters.status', '1')
            ->where('filters.rows', '10')
            ->where('services.per_page', 10)
            ->where('services.data', function ($data) use ($active, $inactive): bool {
                $ids = $this->rowIds($data);

                return in_array($active['id'], $ids, true)
                    && ! in_array($inactive['id'], $ids, true);
            }));

        // Cari api_service_id layanan nonaktif + status=1 -> tidak boleh muncul
        // (grup OR search tidak boleh bocor melewati filter status).
        $statusMismatch = $this->indexRequest($admin, [
            'search' => (string) $inactive['api_service_id'],
            'category_id' => (string) $fixtures['category_id'],
            'status' => '1',
        ]);
        $statusMismatch->assertOk();
        $statusMismatch->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('services.data', function ($data) use ($inactive): bool {
                return ! in_array($inactive['id'], $this->rowIds($data), true);
            }));
    }

    /**
     * @return array{
     *     suffix: string,
     *     category_id: int,
     *     other_category_id: int,
     *     active: array{id: int, api_service_id: int},
     *     inactive: array{id: int, api_service_id: int}
     * }
     */
    private function createDisposableFixtures(): array
    {
        $suffix = Str::lower(Str::random(8));

        $categoryId = (int) DB::table('service_category')->insertGetId([
            'slug' => 'zz-search-cat-'.$suffix,
            'name' => self::DISPOSABLE_PREFIX.' Kategori '.$suffix,
        ]);

        $otherCategoryId = (int) DB::table('service_category')->insertGetId([
            'slug' => 'zz-search-other-'.$suffix,
            'name' => self::DISPOSABLE_PREFIX.' Lain '.$suffix,
        ]);

        $activeApiServiceId = random_int(700_000_000, 749_999_999);
        $inactiveApiServiceId = random_int(750_000_000, 799_999_999);

        $activeId = (int) DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => 0,
            'api_service_id' => $activeApiServiceId,
            'name' => self::DISPOSABLE_PREFIX.' Active Fragment '.$suffix,
            'description' => 'Layanan disposable ZZ SEARCH (aktif).',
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

        $inactiveId = (int) DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => 0,
            'api_service_id' => $inactiveApiServiceId,
            'name' => self::DISPOSABLE_PREFIX.' Inactive '.$suffix,
            'description' => 'Layanan disposable ZZ SEARCH (nonaktif).',
            'price' => 12000,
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

        return [
            'suffix' => $suffix,
            'category_id' => $categoryId,
            'other_category_id' => $otherCategoryId,
            'active' => [
                'id' => $activeId,
                'api_service_id' => $activeApiServiceId,
            ],
            'inactive' => [
                'id' => $inactiveId,
                'api_service_id' => $inactiveApiServiceId,
            ],
        ];
    }

    private function indexRequest(Admin $admin, array $query = []): TestResponse
    {
        $qs = http_build_query($query);

        return $this->actingAs($admin, 'admin')
            ->get('/admin/service'.($qs !== '' ? '?'.$qs : ''));
    }

    /**
     * @param  mixed  $data
     * @return list<int>
     */
    private function rowIds($data): array
    {
        $rows = $data instanceof Collection ? $data->all() : (array) $data;

        return array_map(static fn ($row): int => (int) ($row['id'] ?? 0), $rows);
    }

    private function requireAdmin(): Admin
    {
        $admin = Admin::query()->first();

        if ($admin === null) {
            $this->markTestSkipped('AdminServiceSearchTest needs at least one existing admin row.');
        }

        return $admin;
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
