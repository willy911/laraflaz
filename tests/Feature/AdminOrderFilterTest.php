<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\OrderController;
use App\Models\Admin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji filter backend daftar admin order (`GET /admin/order`): filter
 * `search`, `category_id` (+ alias legacy `service_category_id`), `service_id`,
 * `api_id`, `status`, `rows`, props opsi dropdown (categories/services/
 * providers hanya id+name), whitelist rows, pagination, dan keamanan field
 * sensitif baris order.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test SKIP bila bukan, dan MENGASSERT
 * database terpilih. Data disposable berawalan "ZZ ORDER FILTER" /
 * "zz_order_filter_" / "zz-order-filter-" dibuat di setUp dan selalu
 * dibersihkan di tearDown, termasuk saat test gagal.
 */
class AdminOrderFilterTest extends TestCase
{
    private const ADMIN_USERNAME = 'zz_order_filter_admin';

    private const USER_USERNAME = 'zz_order_filter_user';

    private const CATEGORY_PREFIX = 'ZZ ORDER FILTER CAT';

    private const SERVICE_PREFIX = 'ZZ ORDER FILTER SVC';

    private const PROVIDER_PREFIX = 'ZZ ORDER FILTER PROV';

    private const ORDER_TARGET_PREFIX = 'zz-order-filter-';

    private const ROWS_OPTIONS = [10, 15, 25, 50, 100];

    private const SENSITIVE_ROW_FIELDS = [
        'api_id',
        'api_log_order',
        'api_log_status',
        'profit',
        'total_refund',
        'custom_comments',
        'custom_link',
        'next_refill',
        'next_cancel',
        'ip_address',
    ];

    private const OLD_TIMESTAMP = '2020-01-01 00:00:00';

    private Admin $admin;

    private int $userId;

    private string $suffix;

    /** @var array{id: int, name: string} */
    private array $categoryA;

    /** @var array{id: int, name: string} */
    private array $categoryB;

    /** @var array{id: int, name: string} */
    private array $providerA;

    /** @var array{id: int, name: string} */
    private array $providerB;

    /** @var array{id: int, name: string} */
    private array $serviceA;

    /** @var array{id: int, name: string} */
    private array $serviceB;

    private int $orderPending;

    private int $orderSuccess;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin order filter tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->admin = $this->makeAdmin();
        $this->userId = $this->makeUser();
        $this->suffix = Str::lower(Str::random(8));

        $this->categoryA = $this->makeCategory('A');
        $this->categoryB = $this->makeCategory('B');
        $this->providerA = $this->makeProvider('A');
        $this->providerB = $this->makeProvider('B');
        $this->serviceA = $this->makeService('A', $this->categoryA['id'], $this->providerA['id']);
        $this->serviceB = $this->makeService('B', $this->categoryB['id'], $this->providerB['id']);

        $this->orderPending = $this->makeOrder(
            'Pending',
            $this->serviceA['id'],
            $this->providerA['id'],
            ['target' => self::ORDER_TARGET_PREFIX.'pending-'.$this->suffix]
        );
        $this->orderSuccess = $this->makeOrder(
            'Success',
            $this->serviceB['id'],
            $this->providerB['id'],
            ['target' => self::ORDER_TARGET_PREFIX.'success-'.$this->suffix]
        );
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_default_index_props_include_filters_options_and_rows(): void
    {
        $response = $this->indexRequest();
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters', [
                'status' => '',
                'search' => '',
                'username' => '',
                'target' => '',
                'category_id' => '',
                'service_id' => '',
                'api_id' => '',
                'rows' => '15',
            ])
            ->where('statuses', OrderController::STATUSES)
            ->where('rowsOptions', self::ROWS_OPTIONS)
            ->where('orders.per_page', 15)
            ->where('categories', function ($options): bool {
                $this->assertOptionList($options, 'categories');
                $this->assertOptionPresent($options, $this->categoryA, 'categories');
                $this->assertOptionPresent($options, $this->categoryB, 'categories');

                return true;
            })
            ->where('services', function ($options): bool {
                $this->assertOptionList($options, 'services');
                $this->assertOptionPresent($options, $this->serviceA, 'services');
                $this->assertOptionPresent($options, $this->serviceB, 'services');

                return true;
            })
            ->where('providers', function ($options): bool {
                $this->assertOptionList($options, 'providers');
                $this->assertOptionPresent($options, $this->providerA, 'providers');
                $this->assertOptionPresent($options, $this->providerB, 'providers');

                return true;
            }));
    }

    public function test_category_filter_and_legacy_alias(): void
    {
        foreach (['category_id', 'service_category_id'] as $param) {
            $response = $this->indexRequest([
                'target' => self::ORDER_TARGET_PREFIX,
                $param => (string) $this->categoryA['id'],
            ]);
            $response->assertOk();
            $response->assertInertia(fn (Assert $page) => $page
                ->component('admin/orders/Index')
                ->where('filters.category_id', (string) $this->categoryA['id'])
                ->where('filters.target', self::ORDER_TARGET_PREFIX)
                ->where('orders.data', function ($data): bool {
                    $ids = $this->rowIds($data);

                    $this->assertContains($this->orderPending, $ids);
                    $this->assertNotContains($this->orderSuccess, $ids);

                    return true;
                }));
        }

        // Nilai non-numeric diabaikan dan filters.category_id kosong.
        $invalid = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'category_id' => 'abc',
        ]);
        $invalid->assertOk();
        $invalid->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.category_id', '')
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderPending, $ids);
                $this->assertContains($this->orderSuccess, $ids);

                return true;
            }));
    }

    public function test_service_filter(): void
    {
        $response = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'service_id' => (string) $this->serviceA['id'],
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.service_id', (string) $this->serviceA['id'])
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderPending, $ids);
                $this->assertNotContains($this->orderSuccess, $ids);

                return true;
            }));

        $invalid = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'service_id' => 'bukan-angka',
        ]);
        $invalid->assertOk();
        $invalid->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.service_id', '')
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderPending, $ids);
                $this->assertContains($this->orderSuccess, $ids);

                return true;
            }));
    }

    public function test_api_filter(): void
    {
        $response = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'api_id' => (string) $this->providerA['id'],
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.api_id', (string) $this->providerA['id'])
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderPending, $ids);
                $this->assertNotContains($this->orderSuccess, $ids);

                return true;
            }));

        $invalid = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'api_id' => '0x10',
        ]);
        $invalid->assertOk();
        $invalid->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.api_id', '')
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderPending, $ids);
                $this->assertContains($this->orderSuccess, $ids);

                return true;
            }));
    }

    public function test_status_filter(): void
    {
        $response = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'status' => 'Pending',
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.status', 'Pending')
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderPending, $ids);
                $this->assertNotContains($this->orderSuccess, $ids);

                return true;
            }));

        $success = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'status' => 'Success',
        ]);
        $success->assertOk();
        $success->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.status', 'Success')
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderSuccess, $ids);
                $this->assertNotContains($this->orderPending, $ids);

                return true;
            }));
    }

    public function test_search_matches_order_id_username_and_target_without_leaking_or_group(): void
    {
        // Pencarian ID numerik.
        $byId = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'search' => (string) $this->orderSuccess,
        ]);
        $byId->assertOk();
        $byId->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.search', (string) $this->orderSuccess)
            ->where('orders.data', function ($data): bool {
                $this->assertContains($this->orderSuccess, $this->rowIds($data));

                return true;
            }));

        // Pencarian username (dengan trim spasi).
        $usernameFragment = 'order_filter_user';
        $byUsername = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'search' => '  '.$usernameFragment.'  ',
        ]);
        $byUsername->assertOk();
        $byUsername->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.search', $usernameFragment)
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderPending, $ids);
                $this->assertContains($this->orderSuccess, $ids);

                return true;
            }));

        // Pencarian target unik hanya menemukan order terkait.
        $targetFragment = self::ORDER_TARGET_PREFIX.'pending-'.$this->suffix;
        $byTarget = $this->indexRequest(['search' => $targetFragment]);
        $byTarget->assertOk();
        $byTarget->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.search', $targetFragment)
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertContains($this->orderPending, $ids);
                $this->assertNotContains($this->orderSuccess, $ids);

                return true;
            }));

        // Grup OR search tidak boleh bocor melewati filter kategori.
        $leakCheck = $this->indexRequest([
            'search' => $targetFragment,
            'category_id' => (string) $this->categoryB['id'],
        ]);
        $leakCheck->assertOk();
        $leakCheck->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('orders.data', function ($data): bool {
                $ids = $this->rowIds($data);

                $this->assertNotContains($this->orderPending, $ids);
                $this->assertNotContains($this->orderSuccess, $ids);

                return true;
            }));
    }

    public function test_rows_whitelist_controls_per_page_and_preserves_query_string(): void
    {
        foreach (self::ROWS_OPTIONS as $rows) {
            $response = $this->indexRequest([
                'target' => self::ORDER_TARGET_PREFIX,
                'rows' => (string) $rows,
            ]);
            $response->assertOk();
            $response->assertInertia(fn (Assert $page) => $page
                ->component('admin/orders/Index')
                ->where('filters.rows', (string) $rows)
                ->where('orders.per_page', $rows)
                ->where('rowsOptions', self::ROWS_OPTIONS));
        }

        // Buat cukup banyak order disposable untuk memastikan link halaman 2
        // membawa query rows + filter lain (withQueryString).
        for ($i = 0; $i < 12; $i++) {
            $this->makeOrder('Pending', $this->serviceA['id'], $this->providerA['id']);
        }

        $response = $this->indexRequest([
            'target' => self::ORDER_TARGET_PREFIX,
            'rows' => '10',
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('filters.rows', '10')
            ->where('orders.per_page', 10)
            ->where('orders.total', 14)
            ->where('orders.last_page', 2)
            ->where('orders.links', function ($links): bool {
                $items = $links instanceof Collection ? $links->all() : (array) $links;
                $checked = 0;

                foreach ($items as $link) {
                    $url = (string) ($link['url'] ?? '');

                    if ($url === '') {
                        continue;
                    }

                    $query = [];
                    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                    if (($query['rows'] ?? null) !== '10'
                        || ($query['target'] ?? null) !== self::ORDER_TARGET_PREFIX) {
                        return false;
                    }

                    $checked++;
                }

                return $checked > 0;
            }));
    }

    public function test_invalid_rows_falls_back_to_default_15(): void
    {
        foreach (['999', '0', '-5', 'abc', '25; DROP TABLE order_list', '', '10.0'] as $invalidRows) {
            $response = $this->indexRequest([
                'target' => self::ORDER_TARGET_PREFIX,
                'rows' => $invalidRows,
            ]);
            $response->assertOk();
            $response->assertInertia(fn (Assert $page) => $page
                ->component('admin/orders/Index')
                ->where('filters.rows', '15')
                ->where('orders.per_page', 15)
                ->where('rowsOptions', self::ROWS_OPTIONS));
        }
    }

    public function test_index_rows_do_not_expose_sensitive_fields(): void
    {
        $expectedPoid = (string) DB::table('order_list')
            ->where('id', $this->orderPending)
            ->value('api_order_id');

        $response = $this->indexRequest(['target' => self::ORDER_TARGET_PREFIX]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/Index')
            ->where('orders.data', function ($data) use ($expectedPoid): bool {
                $rows = $data instanceof Collection ? $data->all() : (array) $data;

                $this->assertNotEmpty($rows);
                $pendingRow = null;

                foreach ($rows as $row) {
                    $this->assertIsArray($row);
                    $this->assertArrayHasKey('api_order_id', $row);

                    foreach (self::SENSITIVE_ROW_FIELDS as $sensitive) {
                        $this->assertArrayNotHasKey($sensitive, $row, "Index order row must not expose {$sensitive}.");
                    }

                    if ((int) ($row['id'] ?? 0) === $this->orderPending) {
                        $pendingRow = $row;
                    }
                }

                // Order fixture punya api_order_id non-kosong: nilainya tetap boleh tampil.
                $this->assertNotNull($pendingRow);
                $this->assertSame($expectedPoid, $pendingRow['api_order_id'] ?? null);

                return true;
            }));
    }

    private function indexRequest(array $query = []): TestResponse
    {
        $qs = http_build_query($query);

        return $this->actingAs($this->admin, 'admin')
            ->get('/admin/order'.($qs !== '' ? '?'.$qs : ''));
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

    /**
     * @param  mixed  $options
     */
    private function assertOptionList($options, string $label): void
    {
        $items = $options instanceof Collection ? $options->all() : (array) $options;

        foreach ($items as $item) {
            $this->assertIsArray($item, "{$label} option must be an array.");
            $this->assertSame(['id', 'name'], array_keys($item), "{$label} option must only expose id and name.");
            $this->assertIsInt($item['id']);
            $this->assertIsString($item['name']);
        }
    }

    /**
     * @param  mixed  $options
     * @param  array{id: int, name: string}  $expected
     */
    private function assertOptionPresent($options, array $expected, string $label): void
    {
        $items = $options instanceof Collection ? $options->all() : (array) $options;
        $found = false;

        foreach ($items as $item) {
            if ((int) ($item['id'] ?? 0) === $expected['id']) {
                $found = true;
                $this->assertSame($expected['name'], $item['name'] ?? null, "{$label} option name mismatch.");
            }
        }

        $this->assertTrue($found, "{$label} options must include disposable fixture #{$expected['id']}.");
    }

    private function makeAdmin(): Admin
    {
        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Order Filter Admin',
            'level' => 'admin',
        ]);

        return Admin::query()->where('username', self::ADMIN_USERNAME)->firstOrFail();
    }

    private function makeUser(): int
    {
        return (int) DB::table('user')->insertGetId([
            'username' => self::USER_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Order Filter User',
            'email' => self::USER_USERNAME.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000000',
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);
    }

    /**
     * @return array{id: int, name: string}
     */
    private function makeCategory(string $label): array
    {
        $name = self::CATEGORY_PREFIX.' '.$label.' '.$this->suffix;

        $id = (int) DB::table('service_category')->insertGetId([
            'slug' => 'zz-order-filter-'.Str::lower($label).'-'.$this->suffix,
            'name' => $name,
        ]);

        return ['id' => $id, 'name' => $name];
    }

    /**
     * @return array{id: int, name: string}
     */
    private function makeProvider(string $label): array
    {
        $name = self::PROVIDER_PREFIX.' '.$label.' '.$this->suffix;

        $id = (int) DB::table('api')->insertGetId([
            'name' => $name,
            'api_id' => 'zz-order-filter-api-'.Str::lower($label).'-'.$this->suffix,
            'api_key' => 'zz-order-filter-key-'.$this->suffix,
            'secret_key' => 'zz-order-filter-secret-'.$this->suffix,
            'currency' => 'idr',
            'kurs' => 1,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_auto_update' => 0,
            'balance' => 0,
            'status' => 1,
            'is_manual' => 0,
        ]);

        return ['id' => $id, 'name' => $name];
    }

    /**
     * @return array{id: int, name: string}
     */
    private function makeService(string $label, int $categoryId, int $providerId): array
    {
        $name = self::SERVICE_PREFIX.' '.$label.' '.$this->suffix;

        $id = (int) DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => $providerId,
            'api_service_id' => random_int(900_000_000, 999_999_999),
            'name' => $name,
            'description' => 'Layanan disposable ZZ ORDER FILTER.',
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

        return ['id' => $id, 'name' => $name];
    }

    private function makeOrder(string $status, int $serviceId, int $apiId, array $overrides = []): int
    {
        return (int) DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $this->userId,
            'service_id' => $serviceId,
            'service' => 'ZZ Order Filter Service',
            'target' => self::ORDER_TARGET_PREFIX.Str::lower(Str::random(16)),
            'quantity' => 10,
            'price' => 1000.0,
            'profit' => 100.0,
            'status' => $status,
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'total_refund' => 0.0,
            'api_id' => $apiId,
            'api_order_id' => 'ZZ-OF-POID-'.Str::upper(Str::random(10)),
            'api_log_order' => null,
            'api_log_status' => null,
            'start_count' => 3,
            'remains' => 7,
            'ip_address' => '10.20.30.40',
            'custom_comments' => 'zz order filter comment',
            'custom_link' => 'https://example.test/zz-order-filter',
            'next_refill' => null,
            'next_cancel' => null,
            'created_at' => self::OLD_TIMESTAMP,
            'updated_at' => self::OLD_TIMESTAMP,
        ], $overrides));
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', self::USER_USERNAME)
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        // Jaring pengaman bila ada baris disposable tersisa tanpa user terkait.
        DB::table('order_list')
            ->where('target', 'like', self::ORDER_TARGET_PREFIX.'%')
            ->delete();

        $categoryIds = DB::table('service_category')
            ->where('name', 'like', self::CATEGORY_PREFIX.'%')
            ->pluck('id')
            ->all();

        DB::table('service')
            ->where('name', 'like', self::SERVICE_PREFIX.'%')
            ->delete();

        if ($categoryIds !== []) {
            DB::table('service')->whereIn('service_category_id', $categoryIds)->delete();
            DB::table('service_category')->whereIn('id', $categoryIds)->delete();
        }

        DB::table('api')
            ->where('name', 'like', self::PROVIDER_PREFIX.'%')
            ->delete();

        DB::table('admin')
            ->where('username', self::ADMIN_USERNAME)
            ->delete();
    }
}
