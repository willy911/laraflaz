<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Support\ServiceCategoryOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji kontrak datatable admin kategori layanan (`GET /admin/service-category`):
 * sorting whitelist (`id`, `name`, `slug`, `services_count`), mode urutan
 * manual tersimpan (`sort=manual`), default `id ASC` saat sort kosong/tidak
 * valid, normalisasi `direction`, props `filters`, serta terjemahan
 * pagination Indonesia.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test SKIP bila bukan, dan MENGASSERT
 * database terpilih. Baris website_config key `service_category_order`
 * di-snapshot di setUp, dihapus selama test, dan di-restore persis di
 * tearDown. Data disposable berawalan "ZZ DT" dibersihkan di setUp/tearDown.
 */
class ServiceCategoryDatatableTest extends TestCase
{
    private const DISPOSABLE_PREFIX = 'ZZ DT';

    /** @var array{id: int, value: ?string}|null */
    private ?array $orderConfigSnapshot = null;

    private bool $orderConfigSnapshotTaken = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ServiceCategoryDatatableTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();
        $this->snapshotOrderConfig();
        DB::table('website_config')
            ->where('name', ServiceCategoryOrder::CONFIG_KEY)
            ->delete();
        $this->cleanupDisposableData();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        }

        try {
            $this->restoreOrderConfig();
        } catch (\Throwable) {
            // Restore best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_sort_by_name_asc_and_desc(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();

        // Urutan manual tersimpan berbeda; sort valid harus mengabaikannya.
        ServiceCategoryOrder::saveOrder([$fixtures['C']['id'], $fixtures['A']['id'], $fixtures['B']['id']]);

        $expectedAsc = [$fixtures['A']['id'], $fixtures['B']['id'], $fixtures['C']['id']];
        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'name',
            'direction' => 'asc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, $expectedAsc);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'name')
            ->where('filters.direction', 'asc'));

        $expectedDesc = [$fixtures['C']['id'], $fixtures['B']['id'], $fixtures['A']['id']];
        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'name',
            'direction' => 'desc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, $expectedDesc);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'name')
            ->where('filters.direction', 'desc'));
    }

    public function test_sort_by_slug_asc_and_desc(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'slug',
            'direction' => 'asc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['A']['id'],
            $fixtures['B']['id'],
            $fixtures['C']['id'],
        ]);

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'slug',
            'direction' => 'desc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['C']['id'],
            $fixtures['B']['id'],
            $fixtures['A']['id'],
        ]);
    }

    public function test_sort_by_id_asc_and_desc(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'id',
            'direction' => 'asc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['A']['id'],
            $fixtures['B']['id'],
            $fixtures['C']['id'],
        ]);

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'id',
            'direction' => 'desc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['C']['id'],
            $fixtures['B']['id'],
            $fixtures['A']['id'],
        ]);
    }

    public function test_sort_by_services_count_asc_and_desc(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        // Fixtures: A=2 layanan, B=0 layanan, C=1 layanan.

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'services_count',
            'direction' => 'desc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['A']['id'],
            $fixtures['C']['id'],
            $fixtures['B']['id'],
        ]);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('categories.data', function ($data): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;
                $counts = array_map(static fn ($row): int => (int) ($row['services_count'] ?? -1), $rows);

                return $counts === [2, 1, 0];
            }));

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'services_count',
            'direction' => 'asc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['B']['id'],
            $fixtures['C']['id'],
            $fixtures['A']['id'],
        ]);
    }

    public function test_invalid_direction_is_normalized_to_asc(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'name',
            'direction' => 'sideways',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['A']['id'],
            $fixtures['B']['id'],
            $fixtures['C']['id'],
        ]);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'name')
            ->where('filters.direction', 'asc'));
    }

    public function test_manual_sort_uses_stored_order_and_ignores_direction(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        $expectedOrder = [$fixtures['C']['id'], $fixtures['A']['id'], $fixtures['B']['id']];

        ServiceCategoryOrder::saveOrder($expectedOrder);

        // direction input desc diabaikan pada mode manual.
        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'manual',
            'direction' => 'desc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, $expectedOrder);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.search', self::DISPOSABLE_PREFIX)
            ->where('filters.sort', 'manual')
            ->where('filters.direction', 'asc'));

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'manual',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, $expectedOrder);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'manual')
            ->where('filters.direction', 'asc'));
    }

    public function test_manual_sort_without_stored_order_falls_back_to_id_asc(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'manual',
            'direction' => 'desc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['A']['id'],
            $fixtures['B']['id'],
            $fixtures['C']['id'],
        ]);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'manual')
            ->where('filters.direction', 'asc'));
    }

    public function test_default_index_orders_by_id_asc_even_with_stored_manual_order(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();

        // Urutan manual tersimpan berbeda; default tanpa sort harus tetap id ASC.
        ServiceCategoryOrder::saveOrder([$fixtures['C']['id'], $fixtures['A']['id'], $fixtures['B']['id']]);

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['A']['id'],
            $fixtures['B']['id'],
            $fixtures['C']['id'],
        ]);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'id')
            ->where('filters.direction', 'asc'));
    }

    public function test_invalid_sort_falls_back_to_id_with_normalized_direction(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();

        // Urutan manual tersimpan tidak dipakai untuk sort tidak valid.
        ServiceCategoryOrder::saveOrder([$fixtures['C']['id'], $fixtures['A']['id'], $fixtures['B']['id']]);

        // Direction tidak desc -> asc.
        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'not_a_sortable_column',
            'direction' => 'sideways',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['A']['id'],
            $fixtures['B']['id'],
            $fixtures['C']['id'],
        ]);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.search', self::DISPOSABLE_PREFIX)
            ->where('filters.sort', 'id')
            ->where('filters.direction', 'asc'));

        // Direction explicit desc -> id DESC.
        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'services_count; DROP TABLE service_category',
            'direction' => 'desc',
        ]);
        $response->assertOk();
        $this->assertOrderedIds($response, [
            $fixtures['C']['id'],
            $fixtures['B']['id'],
            $fixtures['A']['id'],
        ]);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'id')
            ->where('filters.direction', 'desc'));
        $this->assertTrue(DB::table('service_category')->where('id', $fixtures['A']['id'])->exists());
    }

    public function test_filters_props_present_with_defaults(): void
    {
        $admin = $this->requireAdmin();

        $response = $this->actingAs($admin, 'admin')->get('/admin/service-category');
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/service-categories/Index')
            ->where('filters.search', '')
            ->where('filters.sort', 'id')
            ->where('filters.direction', 'asc')
            ->where('filters.rows', '15'));
    }

    public function test_rows_options_prop_contains_whitelist(): void
    {
        $admin = $this->requireAdmin();

        $response = $this->actingAs($admin, 'admin')->get('/admin/service-category');
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/service-categories/Index')
            ->where('rowsOptions', [10, 15, 25, 50, 100]));
    }

    public function test_rows_whitelist_controls_per_page_and_filters_rows(): void
    {
        $admin = $this->requireAdmin();
        $this->createDisposableRowFixtures(30);

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'rows' => '25',
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.rows', '25')
            ->where('categories.per_page', 25)
            ->where('categories.total', 30)
            ->where('categories.data', function ($data): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;

                return count($rows) === 25;
            }));

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'rows' => '10',
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.rows', '10')
            ->where('categories.per_page', 10)
            ->where('categories.total', 30)
            ->where('categories.data', function ($data): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;

                return count($rows) === 10;
            }));
    }

    public function test_invalid_rows_falls_back_to_default_15(): void
    {
        $admin = $this->requireAdmin();
        $this->createDisposableRowFixtures(20);

        foreach (['999', '0', '-5', 'abc', '25; DROP TABLE service_category', ''] as $invalidRows) {
            $response = $this->indexRequest($admin, [
                'search' => self::DISPOSABLE_PREFIX,
                'rows' => $invalidRows,
            ]);
            $response->assertOk();
            $response->assertInertia(fn (Assert $page) => $page
                ->where('filters.rows', '15')
                ->where('categories.per_page', 15)
                ->where('categories.total', 20)
                ->where('categories.data', function ($data): bool {
                    $rows = $data instanceof Collection ? $data->all() : (array) $data;

                    return count($rows) === 15;
                }));
        }

        // Tanpa parameter rows juga memakai default 15.
        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.rows', '15')
            ->where('categories.per_page', 15)
            ->where('categories.total', 20));
    }

    public function test_pagination_links_preserve_query_string(): void
    {
        $admin = $this->requireAdmin();
        $this->createDisposableRowFixtures(12);

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
            'sort' => 'name',
            'direction' => 'desc',
            'rows' => '10',
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->where('filters.rows', '10')
            ->where('categories.per_page', 10)
            ->where('categories.last_page', 2)
            ->where('categories.data', function ($data): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;

                return count($rows) === 10;
            })
            ->where('categories.links', function ($links): bool {
                $rows = $links instanceof Collection ? $links->all() : (array) $links;

                foreach ($rows as $link) {
                    $url = (string) ($link['url'] ?? '');

                    if ($url === '') {
                        continue;
                    }

                    $query = [];
                    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                    if (($query['page'] ?? null) !== '2') {
                        continue;
                    }

                    return ($query['search'] ?? null) === self::DISPOSABLE_PREFIX
                        && ($query['sort'] ?? null) === 'name'
                        && ($query['direction'] ?? null) === 'desc'
                        && ($query['rows'] ?? null) === '10';
                }

                return false;
            }));
    }

    public function test_pagination_translation_returns_indonesian_labels(): void
    {
        $this->assertSame('Sebelumnya', __('pagination.previous'));
        $this->assertSame('Berikutnya', __('pagination.next'));

        $admin = $this->requireAdmin();
        $this->createDisposableFixtures();

        $response = $this->indexRequest($admin, [
            'search' => self::DISPOSABLE_PREFIX,
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->where('categories.links', function ($links): bool {
                $rows = $links instanceof Collection ? $links->all() : (array) $links;
                $labels = array_map(static fn ($link): string => (string) ($link['label'] ?? ''), $rows);

                return in_array('Sebelumnya', $labels, true) && in_array('Berikutnya', $labels, true);
            }));
    }

    private function indexRequest(Admin $admin, array $query): TestResponse
    {
        $qs = http_build_query($query);

        return $this->actingAs($admin, 'admin')
            ->get('/admin/service-category'.($qs !== '' ? '?'.$qs : ''));
    }

    private function assertOrderedIds(TestResponse $response, array $expectedIds): void
    {
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/service-categories/Index')
            ->where('categories.data', function ($data) use ($expectedIds): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;
                $ids = array_map(static fn ($row): int => (int) ($row['id'] ?? 0), $rows);

                return $ids === $expectedIds;
            }));
    }

    private function requireAdmin(): Admin
    {
        $admin = Admin::query()->first();

        if ($admin === null) {
            $this->markTestSkipped('ServiceCategoryDatatableTest needs at least one existing admin row.');
        }

        return $admin;
    }

    /**
     * @return array<string, array{id: int, name: string}>
     */
    private function createDisposableFixtures(): array
    {
        $suffix = Str::lower(Str::random(6));
        $fixtures = [];
        $serviceCounts = ['A' => 2, 'B' => 0, 'C' => 1];

        foreach (['A', 'B', 'C'] as $index => $label) {
            $name = self::DISPOSABLE_PREFIX.' '.$label.' '.$suffix;

            $categoryId = (int) DB::table('service_category')->insertGetId([
                'slug' => 'zz-dt-'.Str::lower($label).'-'.$suffix,
                'name' => $name,
            ]);

            for ($i = 0; $i < $serviceCounts[$label]; $i++) {
                DB::table('service')->insert([
                    'service_category_id' => $categoryId,
                    'api_id' => 0,
                    'api_service_id' => 0,
                    'name' => self::DISPOSABLE_PREFIX.' Layanan '.$label.' '.$index.' '.$i.' '.$suffix,
                    'description' => 'Layanan disposable ZZ DT.',
                    'price' => 10000 + $index,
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

            $fixtures[$label] = [
                'id' => $categoryId,
                'name' => $name,
            ];
        }

        return $fixtures;
    }

    /**
     * Kategori disposable tambahan untuk uji `rows`/pagination (tanpa layanan).
     *
     * @return array<int, int>
     */
    private function createDisposableRowFixtures(int $count): array
    {
        $suffix = Str::lower(Str::random(6));
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = (int) DB::table('service_category')->insertGetId([
                'slug' => 'zz-dt-rows-'.$suffix.'-'.$i,
                'name' => sprintf('%s Rows %02d %s', self::DISPOSABLE_PREFIX, $i, $suffix),
            ]);
        }

        return $ids;
    }

    private function snapshotOrderConfig(): void
    {
        $row = DB::table('website_config')
            ->where('name', ServiceCategoryOrder::CONFIG_KEY)
            ->orderBy('id')
            ->first(['id', 'value']);

        $this->orderConfigSnapshot = $row === null
            ? null
            : [
                'id' => (int) $row->id,
                'value' => $row->value === null ? null : (string) $row->value,
            ];
        $this->orderConfigSnapshotTaken = true;
    }

    private function restoreOrderConfig(): void
    {
        if (! $this->orderConfigSnapshotTaken) {
            return;
        }

        DB::table('website_config')
            ->where('name', ServiceCategoryOrder::CONFIG_KEY)
            ->delete();

        if ($this->orderConfigSnapshot !== null) {
            DB::table('website_config')->insert([
                'id' => $this->orderConfigSnapshot['id'],
                'name' => ServiceCategoryOrder::CONFIG_KEY,
                'value' => $this->orderConfigSnapshot['value'],
            ]);
        }

        $this->orderConfigSnapshotTaken = false;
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
