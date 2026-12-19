<?php

namespace Tests\Feature;

use App\Http\Controllers\User\OrderController;
use App\Models\Admin;
use App\Support\ServiceCategoryOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji urutan kustom kategori layanan (website_config key
 * `service_category_order`) pada endpoint reorder, admin index, /order,
 * dan /price-list.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test SKIP bila bukan, dan MENGASSERT
 * database terpilih. Baris website_config key tersebut di-snapshot di
 * setUp, dihapus selama test, dan di-restore persis di tearDown. Data
 * disposable berawalan "ZZ Order Uji" dibersihkan di setUp/tearDown.
 */
class ServiceCategoryOrderTest extends TestCase
{
    private const DISPOSABLE_PREFIX = 'ZZ Order Uji';

    /** @var array{id: int, value: ?string}|null */
    private ?array $orderConfigSnapshot = null;

    private bool $orderConfigSnapshotTaken = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ServiceCategoryOrderTest requires DB_DATABASE=fp_test_dev.');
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

    public function test_reorder_endpoint_persists_sequence_and_subset_merge(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        $ids = [$fixtures['A']['id'], $fixtures['B']['id'], $fixtures['C']['id']];

        $response = $this->actingAs($admin, 'admin')
            ->postJson('/admin/service-category/reorder', ['ids' => $ids]);

        $response->assertOk();
        $response->assertJson([
            'status' => true,
            'message' => 'Urutan kategori berhasil disimpan.',
        ]);
        $payloadOrder = array_map('intval', $response->json('order') ?? []);
        $this->assertSame($ids, array_slice($payloadOrder, 0, 3));
        $this->assertSame($ids, array_slice($this->decodePersistedOrder(), 0, 3));

        // Subset merge: global [A,B,C,...], submit [C,A] -> [C,B,A,...].
        $response = $this->actingAs($admin, 'admin')
            ->postJson('/admin/service-category/reorder', [
                'ids' => [$fixtures['C']['id'], $fixtures['A']['id']],
            ]);

        $response->assertOk();
        $response->assertJson(['status' => true]);
        $expectedPrefix = [$fixtures['C']['id'], $fixtures['B']['id'], $fixtures['A']['id']];
        $this->assertSame($expectedPrefix, array_slice($this->decodePersistedOrder(), 0, 3));

        // Payload kosong / tanpa ids -> 422.
        $this->actingAs($admin, 'admin')
            ->postJson('/admin/service-category/reorder', [])
            ->assertStatus(422);
        $this->actingAs($admin, 'admin')
            ->postJson('/admin/service-category/reorder', ['ids' => []])
            ->assertStatus(422);

        // ID yang tidak ada -> 422 dan urutan tersimpan tidak berubah.
        $missingId = (int) DB::table('service_category')->max('id') + 1000000;
        $this->actingAs($admin, 'admin')
            ->postJson('/admin/service-category/reorder', ['ids' => [$missingId]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ids');
        $this->assertSame($expectedPrefix, array_slice($this->decodePersistedOrder(), 0, 3));
    }

    public function test_admin_index_follows_stored_order(): void
    {
        $admin = $this->requireAdmin();
        $fixtures = $this->createDisposableFixtures();
        $expectedOrder = [$fixtures['C']['id'], $fixtures['A']['id'], $fixtures['B']['id']];

        $saved = ServiceCategoryOrder::saveOrder($expectedOrder);
        $this->assertSame($expectedOrder, array_slice($saved, 0, 3));

        // Admin index default (tanpa parameter sort) mengikuti urutan manual tersimpan.
        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/service-category?search='.urlencode(self::DISPOSABLE_PREFIX));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/service-categories/Index')
            ->where('filters.sort', 'manual')
            ->where('filters.direction', 'asc')
            ->where('categories.data', function ($data) use ($expectedOrder): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;
                $ids = array_map(static fn ($row): int => (int) ($row['id'] ?? 0), $rows);

                return $ids === $expectedOrder;
            }));

        // Parameter sort kolom tidak mengubah urutan manual tersimpan.
        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/service-category?sort=name&direction=desc&search='.urlencode(self::DISPOSABLE_PREFIX));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/service-categories/Index')
            ->where('filters.sort', 'manual')
            ->where('filters.direction', 'asc')
            ->where('categories.data', function ($data) use ($expectedOrder): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;
                $ids = array_map(static fn ($row): int => (int) ($row['id'] ?? 0), $rows);

                return $ids === $expectedOrder;
            }));
    }

    public function test_order_page_services_follow_stored_category_order(): void
    {
        $fixtures = $this->createDisposableFixtures();
        $expectedOrder = [$fixtures['C']['id'], $fixtures['A']['id'], $fixtures['B']['id']];
        $expectedCategoryNames = [
            $fixtures['C']['name'],
            $fixtures['A']['name'],
            $fixtures['B']['name'],
        ];

        ServiceCategoryOrder::saveOrder($expectedOrder);

        $request = Request::create('/order', 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true']);
        $inertia = app(OrderController::class)->create($request);

        $this->assertInstanceOf(InertiaResponse::class, $inertia);
        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('user/order/single', $payload['component'] ?? null);

        $services = $payload['props']['services'] ?? [];
        $this->assertIsArray($services);
        $firstThree = array_slice(array_map(
            static fn (array $service): string => (string) ($service['category_name'] ?? ''),
            $services
        ), 0, 3);

        $this->assertSame($expectedCategoryNames, $firstThree);
    }

    public function test_price_list_follows_stored_order_for_categories_and_services(): void
    {
        $fixtures = $this->createDisposableFixtures();
        $expectedOrder = [$fixtures['C']['id'], $fixtures['A']['id'], $fixtures['B']['id']];
        $expectedCategoryNames = [
            $fixtures['C']['name'],
            $fixtures['A']['name'],
            $fixtures['B']['name'],
        ];

        ServiceCategoryOrder::saveOrder($expectedOrder);

        $response = $this->get('/price-list');
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('guest/PriceList')
            ->where('categories', function ($categories) use ($expectedOrder): bool {
                $rows = $categories instanceof Collection ? $categories->all() : (array) $categories;
                $ids = array_map(static fn ($row): int => (int) ($row['id'] ?? 0), $rows);

                return array_slice($ids, 0, 3) === $expectedOrder;
            })
            ->where('services.data', function ($services) use ($expectedCategoryNames): bool {
                $rows = $services instanceof Collection ? $services->all() : (array) $services;
                $names = array_slice(array_map(
                    static fn ($row): string => (string) ($row['category'] ?? ''),
                    $rows
                ), 0, 3);

                return $names === $expectedCategoryNames;
            }));
    }

    public function test_fallback_without_order_key_uses_legacy_ordering(): void
    {
        $fixtures = $this->createDisposableFixtures();
        $this->assertNull(ServiceCategoryOrder::customOrder());

        // Fallback price-list: kategori tetap urut nama (sama dengan query lama).
        $expectedCategoryIds = DB::table('service_category')
            ->orderBy('name')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $response = $this->get('/price-list');
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('guest/PriceList')
            ->where('categories', function ($categories) use ($expectedCategoryIds): bool {
                $rows = $categories instanceof Collection ? $categories->all() : (array) $categories;
                $ids = array_map(static fn ($row): int => (int) ($row['id'] ?? 0), $rows);

                return $ids === $expectedCategoryIds;
            }));

        // Fallback admin index default tanpa order key: hanya 3 kategori
        // disposable, urut id ASC (A,B,C).
        $admin = $this->requireAdmin();
        $expectedFallbackOrder = [$fixtures['A']['id'], $fixtures['B']['id'], $fixtures['C']['id']];

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/service-category?search='.urlencode(self::DISPOSABLE_PREFIX));
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/service-categories/Index')
            ->where('filters.sort', 'manual')
            ->where('filters.direction', 'asc')
            ->where('categories.data', function ($data) use ($expectedFallbackOrder): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;
                $ids = array_map(static fn ($row): int => (int) ($row['id'] ?? 0), $rows);

                return $ids === $expectedFallbackOrder;
            }));
    }

    private function requireAdmin(): Admin
    {
        $admin = Admin::query()->first();

        if ($admin === null) {
            $this->markTestSkipped('ServiceCategoryOrderTest needs at least one existing admin row.');
        }

        return $admin;
    }

    /**
     * @return array<string, array{id: int, name: string, service_id: int}>
     */
    private function createDisposableFixtures(): array
    {
        $suffix = Str::lower(Str::random(6));
        $fixtures = [];

        foreach (['A', 'B', 'C'] as $index => $label) {
            $name = self::DISPOSABLE_PREFIX.' '.$label.' '.$suffix;

            $categoryId = (int) DB::table('service_category')->insertGetId([
                'slug' => 'zz-order-uji-'.Str::lower($label).'-'.$suffix,
                'name' => $name,
            ]);

            $serviceId = (int) DB::table('service')->insertGetId([
                'service_category_id' => $categoryId,
                'api_id' => 0,
                'api_service_id' => 0,
                'name' => self::DISPOSABLE_PREFIX.' Layanan '.$label.' '.$suffix,
                'description' => 'Layanan disposable ZZ Order Uji.',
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

            $fixtures[$label] = [
                'id' => $categoryId,
                'name' => $name,
                'service_id' => $serviceId,
            ];
        }

        return $fixtures;
    }

    /**
     * @return array<int, int>
     */
    private function decodePersistedOrder(): array
    {
        $value = DB::table('website_config')
            ->where('name', ServiceCategoryOrder::CONFIG_KEY)
            ->orderBy('id')
            ->value('value');

        $this->assertIsString($value, 'service_category_order config value must be persisted.');
        $decoded = json_decode($value, true);
        $this->assertIsArray($decoded, 'service_category_order config value must be valid JSON array.');

        return array_map('intval', $decoded);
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
