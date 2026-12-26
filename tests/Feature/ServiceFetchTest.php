<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ServiceFetchController;
use App\Models\Admin;
use App\Models\ApiService;
use App\Services\Fetch\ProviderDescriptionFetcher;
use App\Services\Fetch\ProviderServiceFetchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji backend ambil layanan provider (ServiceFetchController +
 * ProviderServiceFetchService) langsung tanpa route (route diwiring mandor).
 *
 * WAJIB DB_DATABASE=fp_test_dev — setUp menolak jalan di database lain.
 * Semua HTTP provider di-fake (Http::fake), tidak ada panggilan jaringan.
 * Data disposable: provider 'ZZ Fetch Provider *' + api_service +
 * api_request_param + service + service_log, kategori 'ZZ Fetch *' /
 * slug 'zz-fetch*', dan admin zz_fetch_owner / zz_fetch_staff. Semua
 * dibersihkan di setUp + tearDown.
 */
class ServiceFetchTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_fetch_owner';

    private const STAFF_USERNAME = 'zz_fetch_staff';

    private const PROVIDER_PREFIX = 'ZZ Fetch Provider';

    private const CATEGORY_PREFIX = 'ZZ Fetch ';

    private const ENDPOINT = 'https://zz-fetch.example.test/services';

    private Admin $owner;

    private Admin $staff;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Service fetch tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();
        $this->createAdmins();

        $this->actingAs($this->owner, 'admin');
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

    public function test_owner_gate_redirects_pages_and_returns_403_json_for_non_owner(): void
    {
        $this->actingAs($this->staff, 'admin');

        $page = $this->controller()->byId($this->makeRequest('GET', '/admin/fetch-service/by-id'));
        $this->assertInstanceOf(RedirectResponse::class, $page);
        $this->assertSame(url('/admin'), $page->getTargetUrl());
        $this->assertStringContainsString(
            'Akses Tidak Sah',
            (string) $page->getSession()->get('responseError', '')
        );

        $json = $this->controller()->singleCategories(
            $this->postRequest('/admin/fetch-service/single/categories', ['api_id' => 1])
        );
        $this->assertSame(403, $json->getStatusCode());
        $data = $this->jsonData($json);
        $this->assertSame('error', $data['status'] ?? null);
        $this->assertSame('Akses Tidak Sah!', $data['message'] ?? null);

        $this->actingAs($this->owner, 'admin');
        $ownerPage = $this->controller()->byId($this->makeRequest('GET', '/admin/fetch-service/by-id'));
        $this->assertInstanceOf(InertiaResponse::class, $ownerPage);
    }

    public function test_inertia_pages_render_expected_components_and_safe_provider_props(): void
    {
        $apiId = $this->makeReadyProvider();
        $categoryId = $this->makeExplicitCategory('ZZ Fetch Page Cat');

        $pages = [
            ['byId', 'admin/fetch-service/ById', true],
            ['single', 'admin/fetch-service/Single', true],
            ['catOnCat', 'admin/fetch-service/CatOnCat', true],
            ['massalByCategory', 'admin/fetch-service/MassalByCategory', false],
            ['massal', 'admin/fetch-service/Massal', false],
            ['getServices', 'admin/fetch-service/GetServices', true],
        ];

        foreach ($pages as [$method, $component, $withCategories]) {
            $request = $this->makeRequest('GET', '/admin/fetch-service/page');
            $inertia = $this->controller()->{$method}($request);
            $this->assertInstanceOf(InertiaResponse::class, $inertia, $method);

            $payload = $this->inertiaPayload($inertia, $request);
            $this->assertSame($component, $payload['component'] ?? null, $method);

            $providers = $payload['props']['providers'] ?? null;
            $this->assertIsArray($providers, $method);
            $this->assertNotEmpty($providers, $method);

            foreach ($providers as $provider) {
                $this->assertSame(
                    ['id', 'name', 'currency', 'kurs', 'profit', 'profit_type'],
                    array_keys($provider),
                    $method
                );
            }

            $this->assertContains($apiId, array_column($providers, 'id'), $method);

            if ($withCategories) {
                $categories = $payload['props']['categories'] ?? null;
                $this->assertIsArray($categories, $method);
                $this->assertNotEmpty($categories, $method);

                foreach ($categories as $category) {
                    $this->assertSame(['id', 'name'], array_keys($category), $method);
                }

                $this->assertContains($categoryId, array_column($categories, 'id'), $method);
            } else {
                $this->assertArrayNotHasKey('categories', $payload['props'] ?? [], $method);
            }
        }
    }

    public function test_mapping_profit_persen_biasa_and_dollar_us_kurs_conversion(): void
    {
        $apiId = $this->makeReadyProvider('dollar_us', 15000, 'persen', 10);

        $services = $this->sampleServices();
        $services[0]['price'] = '2';
        $services[1]['price'] = '4';
        $services[2]['price'] = '6';
        Http::fakeSequence()
            ->push(['data' => $services], 200)
            ->push(['data' => $services], 200)
            ->push(['data' => $this->sampleServices()], 200);

        // Persen + dollar_us: 2 * 15000 = 30000; profit 10% = 3000; jual 33000.
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'currency' => 'dollar_us',
            'kurs' => 15000,
            'profit_type' => 'persen',
            'profit' => 10,
        ]));

        $this->assertSame(200, $res->getStatusCode());
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertCount(3, $data['services']);

        $first = $data['services'][0];
        $this->assertSame('101', $first['service_id']);
        $this->assertSame('ZZ Fetch Service A', $first['name']);
        $this->assertSame('ZZ Fetch Cat One', $first['category']);
        $this->assertSame('Desc A', $first['description']);
        $this->assertEquals(33000.0, $first['price']);
        $this->assertEquals(30000.0, $first['base_price']);
        $this->assertEquals(3000.0, $first['profit_amount']);
        $this->assertSame(10, $first['min']);
        $this->assertSame(100, $first['max']);
        $this->assertSame('Default', $first['type']);
        $this->assertSame(1, $first['is_refill']);
        $this->assertSame(0, $first['is_cancel']);

        $second = $data['services'][1];
        $this->assertEquals(66000.0, $second['price']);
        $this->assertSame(0, $second['is_refill']);
        $this->assertSame(1, $second['is_cancel']);
        $this->assertSame('Custom', $second['type']);

        // Hanya param_type custom yang dikirim ke provider.
        Http::assertSent(function ($request): bool {
            return $request->url() === self::ENDPOINT
                && $request->method() === 'POST'
                && $request->data() === ['zz_fetch_token' => 'zz-fetch-token'];
        });

        // Biasa + dollar_us: 2 * 15000 = 30000; profit tetap 2500; jual 32500.
        $resBiasa = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'currency' => 'dollar_us',
            'kurs' => 15000,
            'profit_type' => 'biasa',
            'profit' => 2500,
        ]));
        $dataBiasa = $this->jsonData($resBiasa);
        $this->assertSame('success', $dataBiasa['status'] ?? null);
        $this->assertEquals(32500.0, $dataBiasa['services'][0]['price']);
        $this->assertEquals(30000.0, $dataBiasa['services'][0]['base_price']);
        $this->assertEquals(2500.0, $dataBiasa['services'][0]['profit_amount']);

        // Override ke idr: kurs diabaikan, profit biasa ditambahkan ke harga asli.
        $resIdr = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'kurs' => 99999,
            'profit_type' => 'biasa',
            'profit' => 1500,
        ]));
        $dataIdr = $this->jsonData($resIdr);
        $this->assertEquals(11500.0, $dataIdr['services'][0]['price']);
        $this->assertEquals(10000.0, $dataIdr['services'][0]['base_price']);
        $this->assertEquals(1500.0, $dataIdr['services'][0]['profit_amount']);
    }

    public function test_response_normalization_map_keyed_id_root_list_and_category_filter(): void
    {
        $apiId = $this->makeReadyProvider();

        // Root list (data_service_key '-').
        DB::table('api_service')->where('api_id', $apiId)->update(['data_service_key' => '-']);
        $rootList = [
            ['id' => '201', 'name' => 'ZZ Fetch Root A', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => 1000, 'refill' => 0, 'cancel' => 0],
            ['id' => '202', 'name' => 'ZZ Fetch Root B', 'category' => 'ZZ Fetch Cat Two', 'description' => 'D', 'min' => 2, 'max' => 8, 'price' => 2000, 'refill' => 1, 'cancel' => 1],
        ];
        $mapResponse = [
            'data' => [
                '301' => ['name' => 'ZZ Fetch Map A', 'category' => 'ZZ Fetch Cat One', 'description' => 'M', 'min' => 2, 'max' => 20, 'price' => 5000, 'refill' => '1', 'cancel' => '0'],
                '302' => ['name' => 'ZZ Fetch Map B', 'category' => 'ZZ Fetch Cat One', 'description' => 'M2', 'min' => 2, 'max' => 20, 'price' => 6000, 'refill' => true, 'cancel' => true],
            ],
        ];
        $listCalls = 0;
        Http::fake(function ($request) use (&$listCalls, $rootList, $mapResponse) {
            if ($request->url() === 'https://zz-fetch.example.test/services/get-service-description/201') {
                return Http::response(['description' => 'Baris 1<br>Baris 2'], 200);
            }

            if ($request->url() === self::ENDPOINT) {
                $listCalls++;

                return Http::response($listCalls >= 4 ? $mapResponse : $rootList, 200);
            }

            return Http::response([], 404);
        });

        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));
        $data = $this->jsonData($res);
        $this->assertSame(['201', '202'], array_column($data['services'], 'service_id'));
        $this->assertSame("Baris 1\nBaris 2", $data['services'][0]['description']);
        $this->assertSame('D', $data['services'][1]['description']);
        $this->assertSame('ZZ Fetch Cat One', $data['services'][0]['category']);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://zz-fetch.example.test/services/get-service-description/201'
                && $request->method() === 'GET'
                && $request->hasHeader('X-Requested-With', 'XMLHttpRequest')
                && $request->hasHeader('User-Agent');
        });

        // Filter kategori.
        $filtered = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'category' => 'ZZ Fetch Cat Two',
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));
        $filteredData = $this->jsonData($filtered);
        $this->assertSame(['202'], array_column($filteredData['services'], 'service_id'));

        // Daftar kategori unik provider.
        $catRes = $this->controller()->singleCategories($this->postRequest('/admin/fetch-service/single/categories', [
            'api_id' => $apiId,
        ]));
        $catData = $this->jsonData($catRes);
        $this->assertSame('success', $catData['status'] ?? null);
        $this->assertSame([
            ['value' => 'ZZ Fetch Cat One', 'label' => 'ZZ Fetch Cat One'],
            ['value' => 'ZZ Fetch Cat Two', 'label' => 'ZZ Fetch Cat Two'],
        ], $catData['categories']);

        // Nested data_service_key berisi map keyed-id (id ada di key, bukan di item).
        DB::table('api_service')->where('api_id', $apiId)->update(['data_service_key' => 'data']);

        $mapRes = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));
        $mapData = $this->jsonData($mapRes);
        $this->assertSame(['301', '302'], array_column($mapData['services'], 'service_id'));
        $this->assertSame('ZZ Fetch Map A', $mapData['services'][0]['name']);
        $this->assertSame(1, $mapData['services'][0]['is_refill']);
        $this->assertSame(0, $mapData['services'][0]['is_cancel']);
        $this->assertSame(1, $mapData['services'][1]['is_refill']);
        $this->assertSame(1, $mapData['services'][1]['is_cancel']);
    }

    public function test_missing_descriptions_are_filled_from_perfect_panel_endpoint(): void
    {
        $apiId = $this->makeReadyProvider();
        $services = [
            ['id' => '401', 'name' => 'ZZ Fetch Desc Empty', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '402', 'name' => 'ZZ Fetch Desc Dash', 'category' => 'ZZ Fetch Cat One', 'description' => ' - ', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '403', 'name' => 'ZZ Fetch Desc Present', 'category' => 'ZZ Fetch Cat One', 'description' => 'Deskripsi asli', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
        ];

        Http::fake(function ($request) use ($services) {
            if ($request->url() === self::ENDPOINT) {
                return Http::response(['data' => $services], 200);
            }

            if ($request->url() === 'https://zz-fetch.example.test/services/get-service-description/401') {
                return Http::response(['description' => 'Baris 1<br>Baris 2'], 200);
            }

            if ($request->url() === 'https://zz-fetch.example.test/services/get-service-description/402') {
                return Http::response(['description' => '<p>Paragraf</p><p>Kedua &amp; akhir</p>'], 200);
            }

            return Http::response([], 404);
        });

        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));

        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(['401', '402', '403'], array_column($data['services'], 'service_id'));
        $this->assertSame("Baris 1\nBaris 2", $data['services'][0]['description']);
        $this->assertSame("Paragraf\n\nKedua & akhir", $data['services'][1]['description']);
        $this->assertSame('Deskripsi asli', $data['services'][2]['description']);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://zz-fetch.example.test/services/get-service-description/401'
                && $request->method() === 'GET'
                && $request->hasHeader('X-Requested-With', 'XMLHttpRequest')
                && $request->hasHeader('User-Agent');
        });
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://zz-fetch.example.test/services/get-service-description/402'
                && $request->method() === 'GET';
        });
        Http::assertNotSent(function ($request): bool {
            return $request->url() === 'https://zz-fetch.example.test/services/get-service-description/403';
        });
        Http::assertSentCount(3);
    }

    public function test_description_endpoint_failures_are_non_fatal_and_keep_dash(): void
    {
        $apiId = $this->makeReadyProvider();
        $services = [
            ['id' => '411', 'name' => 'ZZ Fetch Desc 500', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '412', 'name' => 'ZZ Fetch Desc Invalid', 'category' => 'ZZ Fetch Cat One', 'description' => '-', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '413', 'name' => 'ZZ Fetch Desc Bad Type', 'category' => 'ZZ Fetch Cat One', 'description' => '-', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
        ];

        Http::fake(function ($request) use ($services) {
            if ($request->url() === self::ENDPOINT) {
                return Http::response(['data' => $services], 200);
            }

            if (str_ends_with($request->url(), '/411')) {
                return Http::response(['error' => 'boom'], 500);
            }

            if (str_ends_with($request->url(), '/412')) {
                return Http::response(['foo' => 'bar'], 200);
            }

            if (str_ends_with($request->url(), '/413')) {
                return Http::response(['description' => ['bukan string']], 200);
            }

            return Http::response([], 404);
        });

        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));

        $this->assertSame(200, $res->getStatusCode());
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(['411', '412', '413'], array_column($data['services'], 'service_id'));
        $this->assertSame('-', $data['services'][0]['description']);
        $this->assertSame('-', $data['services'][1]['description']);
        $this->assertSame('-', $data['services'][2]['description']);

        foreach (['411', '412', '413'] as $id) {
            Http::assertSent(function ($request) use ($id): bool {
                return $request->url() === 'https://zz-fetch.example.test/services/get-service-description/'.$id
                    && $request->method() === 'GET';
            });
        }
    }

    public function test_unsafe_description_endpoint_is_rejected_without_http_or_exception(): void
    {
        Http::fake();
        $fetcher = app(ProviderDescriptionFetcher::class);

        $unsafeEndpoints = [
            'http://127.0.0.1/services',
            'http://169.254.169.254/latest/meta-data',
            'http://localhost/services',
            '/services',
            'ftp://zz-fetch.example.test/services',
            '',
        ];

        foreach ($unsafeEndpoints as $endpoint) {
            $config = new ApiService(['end_point' => $endpoint]);
            $mapped = [
                ['service_id' => '421', 'description' => '-'],
                ['service_id' => '422', 'description' => null],
                ['service_id' => '423', 'description' => 'Tetap'],
            ];

            $filled = $fetcher->fillMissingDescriptions($config, $mapped);

            $this->assertSame(0, $filled, $endpoint);
            $this->assertSame('-', $mapped[0]['description'], $endpoint);
            $this->assertNull($mapped[1]['description'], $endpoint);
            $this->assertSame('Tetap', $mapped[2]['description'], $endpoint);
        }

        Http::assertNothingSent();
    }

    public function test_existing_description_does_not_trigger_additional_description_requests(): void
    {
        $apiId = $this->makeReadyProvider();
        $services = $this->sampleServices();
        $services[0]['description'] = 'Desc A<br>Baris 2';

        Http::fake(function ($request) use ($services) {
            if ($request->url() === self::ENDPOINT) {
                return Http::response(['data' => $services], 200);
            }

            return Http::response(['description' => 'Tidak boleh terpakai'], 200);
        });

        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));

        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(
            ["Desc A\nBaris 2", 'Desc B', 'Desc C'],
            array_column($data['services'], 'description')
        );

        Http::assertNotSent(function ($request): bool {
            return str_contains($request->url(), '/services/get-service-description/');
        });
        Http::assertSentCount(1);
    }

    public function test_fetch_by_id_filters_ids_inserts_with_explicit_category_and_skips_duplicates(): void
    {
        $apiId = $this->makeReadyProvider();
        $categoryId = $this->makeExplicitCategory('ZZ Fetch Explicit');
        $this->fakeProvider($this->sampleServices());

        $payload = [
            'api_id' => $apiId,
            'service_ids' => "101, 103\n999",
            'with_category' => false,
            'service_category_id' => $categoryId,
            'currency' => 'idr',
            'kurs' => 1,
            'profit_type' => 'biasa',
            'profit' => 1000,
        ];

        $res = $this->controller()->fetchById($this->postRequest('/admin/fetch-service/by-id/fetch', $payload));
        $this->assertSame(200, $res->getStatusCode());
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(2, $data['inserted']);
        $this->assertSame(0, $data['skipped']);
        $this->assertSame(['101', '103'], array_column($data['services'], 'service_id'));
        $this->assertEquals(11000.0, $data['services'][0]['price']);

        $rows = DB::table('service')->where('api_id', $apiId)->orderBy('api_service_id')->get();
        $this->assertCount(2, $rows);

        $row101 = $rows->firstWhere('api_service_id', 101);
        $this->assertNotNull($row101);
        $this->assertSame($categoryId, (int) $row101->service_category_id);
        $this->assertSame('ZZ Fetch Service A', $row101->name);
        $this->assertSame('Desc A', $row101->description);
        $this->assertEquals(11000.0, (float) $row101->price);
        $this->assertEquals(1000.0, (float) $row101->profit);
        $this->assertSame(10, (int) $row101->min);
        $this->assertSame(100, (int) $row101->max);
        $this->assertSame(1, (int) $row101->api);
        $this->assertSame(1, (int) $row101->status);
        $this->assertSame(1, (int) $row101->is_auto_update);
        $this->assertSame(1, (int) $row101->is_refill);
        $this->assertSame(0, (int) $row101->is_cancel);
        $this->assertSame('Default', $row101->type);
        $this->assertSame('New Service', $row101->time);
        $this->assertNotNull($row101->updated_at);

        $row103 = $rows->firstWhere('api_service_id', 103);
        $this->assertNotNull($row103);
        $this->assertEquals(31000.0, (float) $row103->price);
        $this->assertSame(1, (int) $row103->is_refill);
        $this->assertSame(0, (int) $row103->is_cancel);

        foreach ($rows as $row) {
            $this->assertTrue(
                DB::table('service_log')
                    ->where('service_id', (string) $row->id)
                    ->where('type', 'LAYANAN BARU')
                    ->exists(),
                'New service must write service_log.'
            );
        }

        // Import ulang: duplikat api_id + api_service_id dilewati.
        $resAgain = $this->controller()->fetchById($this->postRequest('/admin/fetch-service/by-id/fetch', $payload));
        $dataAgain = $this->jsonData($resAgain);
        $this->assertSame(0, $dataAgain['inserted']);
        $this->assertSame(2, $dataAgain['skipped']);
        $this->assertSame(2, DB::table('service')->where('api_id', $apiId)->count());
    }

    public function test_fetch_by_id_with_category_auto_creates_clean_categories_with_unique_slug(): void
    {
        $apiId = $this->makeReadyProvider();

        $services = $this->sampleServices();
        $services[0]['category'] = 'ZZ Fetch Auto &amp; One';
        $services[2]['category'] = 'ZZ Fetch Auto &amp; One';
        $services[1]['category'] = 'ZZ Fetch Auto Two';
        Http::fakeSequence()
            ->push(['data' => $services], 200)
            ->push(['data' => [
                ['id' => '104', 'name' => 'ZZ Fetch Auto D', 'category' => 'ZZ Fetch Auto &amp; One', 'description' => 'D', 'min' => 1, 'max' => 2, 'price' => 500, 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ]], 200);

        // Kategori lain yang sudah memakai slug dasar yang sama.
        DB::table('service_category')->insert([
            'name' => 'ZZ Fetch Other',
            'slug' => 'zz-fetch-auto-one',
        ]);

        $payload = [
            'api_id' => $apiId,
            'service_ids' => '101,102,103',
            'with_category' => true,
            'service_category_id' => null,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ];

        $res = $this->controller()->fetchById($this->postRequest('/admin/fetch-service/by-id/fetch', $payload));
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(3, $data['inserted']);
        $this->assertSame(0, $data['skipped']);

        $catOne = DB::table('service_category')->where('name', 'ZZ Fetch Auto & One')->first();
        $this->assertNotNull($catOne, 'Nama kategori harus dibersihkan dari entitas HTML.');
        $this->assertSame('zz-fetch-auto-one-2', $catOne->slug, 'Slug harus unik bila sudah dipakai.');

        $catTwo = DB::table('service_category')->where('name', 'ZZ Fetch Auto Two')->first();
        $this->assertNotNull($catTwo);
        $this->assertSame('zz-fetch-auto-two', $catTwo->slug);

        $row101 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 101)->first();
        $row102 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 102)->first();
        $row103 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 103)->first();
        $this->assertSame((int) $catOne->id, (int) $row101->service_category_id);
        $this->assertSame((int) $catOne->id, (int) $row103->service_category_id);
        $this->assertSame((int) $catTwo->id, (int) $row102->service_category_id);

        // Layanan baru dengan kategori sama memakai ulang kategori lokal (tidak duplikat).
        $resReuse = $this->controller()->fetchById($this->postRequest('/admin/fetch-service/by-id/fetch', [
            'api_id' => $apiId,
            'service_ids' => '104',
            'with_category' => true,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));
        $dataReuse = $this->jsonData($resReuse);
        $this->assertSame(1, $dataReuse['inserted']);
        $this->assertSame(1, DB::table('service_category')->where('name', 'ZZ Fetch Auto & One')->count());

        $row104 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 104)->first();
        $this->assertSame((int) $catOne->id, (int) $row104->service_category_id);
    }

    public function test_single_import_and_cat_on_cat_import_use_explicit_category(): void
    {
        $apiId = $this->makeReadyProvider();
        $categoryId = $this->makeExplicitCategory('ZZ Fetch Explicit');
        $this->fakeProvider($this->sampleServices());

        // single/categories & cat-on-cat/categories sama-sama unik.
        foreach (['singleCategories', 'catOnCatCategories', 'massalByCategoryCategories'] as $method) {
            $catRes = $this->controller()->{$method}($this->postRequest('/admin/fetch-service/categories', [
                'api_id' => $apiId,
            ]));
            $catData = $this->jsonData($catRes);
            $this->assertSame('success', $catData['status'] ?? null, $method);
            $this->assertSame(
                ['ZZ Fetch Cat One', 'ZZ Fetch Cat Two'],
                array_column($catData['categories'], 'value'),
                $method
            );
        }

        $singlePayload = [
            'api_id' => $apiId,
            'service_ids' => ['101'],
            'service_category_id' => $categoryId,
            'currency' => 'idr',
            'profit_type' => 'persen',
            'profit' => 10,
        ];

        $res = $this->controller()->singleImport($this->postRequest('/admin/fetch-service/single/import', $singlePayload));
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(1, $data['inserted']);
        $this->assertSame(0, $data['skipped']);

        $row101 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 101)->first();
        $this->assertNotNull($row101);
        $this->assertSame($categoryId, (int) $row101->service_category_id);
        $this->assertEquals(11000.0, (float) $row101->price);
        $this->assertEquals(1000.0, (float) $row101->profit);

        $again = $this->controller()->singleImport($this->postRequest('/admin/fetch-service/single/import', $singlePayload));
        $againData = $this->jsonData($again);
        $this->assertSame(0, $againData['inserted']);
        $this->assertSame(1, $againData['skipped']);

        // cat-on-cat: kategori Cat One berisi 101 (duplikat -> skipped) & 103 (baru).
        $catOnCat = $this->controller()->catOnCatImport($this->postRequest('/admin/fetch-service/cat-on-cat/import', [
            'api_id' => $apiId,
            'category_api' => 'ZZ Fetch Cat One',
            'service_category_id' => $categoryId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 500,
        ]));
        $catOnCatData = $this->jsonData($catOnCat);
        $this->assertSame('success', $catOnCatData['status'] ?? null);
        $this->assertSame(1, $catOnCatData['inserted']);
        $this->assertSame(1, $catOnCatData['skipped']);

        $row103 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 103)->first();
        $this->assertNotNull($row103);
        $this->assertSame($categoryId, (int) $row103->service_category_id);
        $this->assertEquals(30500.0, (float) $row103->price);

        $empty = $this->controller()->catOnCatImport($this->postRequest('/admin/fetch-service/cat-on-cat/import', [
            'api_id' => $apiId,
            'category_api' => 'ZZ Fetch Missing Category',
            'service_category_id' => $categoryId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));
        $emptyData = $this->jsonData($empty);
        $this->assertSame('success', $emptyData['status'] ?? null);
        $this->assertSame(0, $emptyData['inserted']);
        $this->assertSame(0, $emptyData['skipped']);
    }

    public function test_massal_by_category_and_massal_import_auto_create_categories(): void
    {
        // Massal berdasarkan kategori: auto-create kategori lokal dari nama kategori provider.
        $apiA = $this->makeReadyProvider();
        $this->fakeProvider($this->sampleServices());

        $byCatPayload = [
            'api_id' => $apiA,
            'category_api' => 'ZZ Fetch Cat Two',
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 250,
        ];

        $res = $this->controller()->massalByCategoryImport(
            $this->postRequest('/admin/fetch-service/massal-by-category/import', $byCatPayload)
        );
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(1, $data['inserted']);
        $this->assertSame(0, $data['skipped']);

        $catTwo = DB::table('service_category')->where('name', 'ZZ Fetch Cat Two')->first();
        $this->assertNotNull($catTwo);
        $this->assertSame('zz-fetch-cat-two', $catTwo->slug);

        $row102 = DB::table('service')->where('api_id', $apiA)->where('api_service_id', 102)->first();
        $this->assertNotNull($row102);
        $this->assertSame((int) $catTwo->id, (int) $row102->service_category_id);
        $this->assertEquals(20250.0, (float) $row102->price);
        $this->assertEquals(250.0, (float) $row102->profit);

        $again = $this->controller()->massalByCategoryImport(
            $this->postRequest('/admin/fetch-service/massal-by-category/import', $byCatPayload)
        );
        $againData = $this->jsonData($again);
        $this->assertSame(0, $againData['inserted']);
        $this->assertSame(1, $againData['skipped']);

        // Massal semua layanan + auto kategori.
        $apiB = $this->makeReadyProvider();
        $this->fakeProvider($this->sampleServices());

        $massal = $this->controller()->massalImport($this->postRequest('/admin/fetch-service/massal/import', [
            'api_id' => $apiB,
            'currency' => 'idr',
            'profit_type' => 'persen',
            'profit' => 10,
        ]));
        $massalData = $this->jsonData($massal);
        $this->assertSame('success', $massalData['status'] ?? null);
        $this->assertSame(3, $massalData['inserted']);
        $this->assertSame(0, $massalData['skipped']);

        $this->assertSame(1, DB::table('service_category')->where('name', 'ZZ Fetch Cat One')->count());
        $this->assertSame(1, DB::table('service_category')->where('name', 'ZZ Fetch Cat Two')->count());

        $rows = DB::table('service')->where('api_id', $apiB)->orderBy('api_service_id')->get();
        $this->assertCount(3, $rows);
        $this->assertEquals(11000.0, (float) $rows[0]->price);
        $this->assertEquals(22000.0, (float) $rows[1]->price);
        $this->assertEquals(33000.0, (float) $rows[2]->price);
    }

    public function test_get_services_fetch_and_import_with_mappings(): void
    {
        $apiId = $this->makeReadyProvider();
        $this->fakeProvider($this->sampleServices());
        $explicitId = $this->makeExplicitCategory('ZZ Fetch Explicit');

        $fetch = $this->controller()->getServicesFetch($this->postRequest('/admin/fetch-service/get-services/fetch', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 100,
        ]));
        $fetchData = $this->jsonData($fetch);
        $this->assertSame('success', $fetchData['status'] ?? null);
        $this->assertCount(3, $fetchData['services']);
        $this->assertSame([
            ['name' => 'ZZ Fetch Cat One', 'count' => 2],
            ['name' => 'ZZ Fetch Cat Two', 'count' => 1],
        ], $fetchData['provider_categories']);

        $mappings = [
            ['api_category' => 'ZZ Fetch Cat One', 'service_category_id' => $explicitId],
            ['api_category' => 'ZZ Fetch Cat Two', 'new_category_name' => 'ZZ Fetch New Local'],
            ['api_category' => 'ZZ Fetch Cat Three', 'import' => false],
        ];

        $import = $this->controller()->getServicesImport($this->postRequest('/admin/fetch-service/get-services/import', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 100,
            'mappings' => $mappings,
        ]));
        $importData = $this->jsonData($import);
        $this->assertSame('success', $importData['status'] ?? null);
        $this->assertSame(3, $importData['inserted']);
        $this->assertSame(0, $importData['skipped']);

        $newLocal = DB::table('service_category')->where('name', 'ZZ Fetch New Local')->first();
        $this->assertNotNull($newLocal);
        $this->assertSame('zz-fetch-new-local', $newLocal->slug);

        $row101 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 101)->first();
        $row102 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 102)->first();
        $row103 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 103)->first();
        $this->assertSame($explicitId, (int) $row101->service_category_id);
        $this->assertSame((int) $newLocal->id, (int) $row102->service_category_id);
        $this->assertSame($explicitId, (int) $row103->service_category_id);

        $again = $this->controller()->getServicesImport($this->postRequest('/admin/fetch-service/get-services/import', [
            'api_id' => $apiId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 100,
            'mappings' => $mappings,
        ]));
        $againData = $this->jsonData($again);
        $this->assertSame(0, $againData['inserted']);
        $this->assertSame(3, $againData['skipped']);
    }

    public function test_provider_configuration_and_validation_errors_return_friendly_json_without_500(): void
    {
        // Provider tanpa konfigurasi api_service.
        $noConfig = $this->makeProvider();
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $noConfig,
        ]));
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('error', $this->jsonData($res)['status'] ?? null);
        $this->assertStringContainsString('API service tidak ditemukan', $this->jsonData($res)['message']);

        // Provider tanpa api_request_param service.
        $noParam = $this->makeProvider();
        $this->makeConfig($noParam);
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $noParam,
        ]));
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('error', $this->jsonData($res)['status'] ?? null);
        $this->assertStringContainsString('parameter', $this->jsonData($res)['message']);

        // Provider tanpa end_point.
        $noEndPoint = $this->makeProvider();
        $this->makeConfig($noEndPoint, ['end_point' => '']);
        $this->makeParams($noEndPoint);
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $noEndPoint,
        ]));
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('error', $this->jsonData($res)['status'] ?? null);
        $this->assertStringContainsString('end_point', $this->jsonData($res)['message']);

        // Provider tanpa category_key untuk endpoint kategori.
        $noCategory = $this->makeProvider();
        $this->makeConfig($noCategory, ['category_key' => '-']);
        $this->makeParams($noCategory);
        $res = $this->controller()->singleCategories($this->postRequest('/admin/fetch-service/single/categories', [
            'api_id' => $noCategory,
        ]));
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('error', $this->jsonData($res)['status'] ?? null);
        $this->assertStringContainsString('kategori', $this->jsonData($res)['message']);

        // HTTP provider 500 lalu respons bukan JSON lalu sukses (untuk kasus kurs).
        $apiId = $this->makeReadyProvider();
        Http::fakeSequence()
            ->push(['error' => 'boom'], 500)
            ->push('not-json', 200, ['Content-Type' => 'text/plain'])
            ->push(['data' => $this->sampleServices()], 200);
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
        ]));
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('error', $this->jsonData($res)['status'] ?? null);
        $this->assertStringContainsString('HTTP 500', $this->jsonData($res)['message']);

        // Respons provider bukan JSON.
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $apiId,
        ]));
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('error', $this->jsonData($res)['status'] ?? null);
        $this->assertStringContainsString('Format respons', $this->jsonData($res)['message']);

        // Validasi input: api_id wajib.
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', []));
        $this->assertSame(422, $res->getStatusCode());
        $data = $this->jsonData($res);
        $this->assertSame('error', $data['status'] ?? null);
        $this->assertArrayHasKey('api_id', $data['errors'] ?? []);
        $this->assertIsString($data['message'] ?? null);

        // Validasi input: api_id tidak ada di tabel api.
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => 999999999,
        ]));
        $this->assertSame(422, $res->getStatusCode());
        $this->assertArrayHasKey('api_id', $this->jsonData($res)['errors'] ?? []);

        // Validasi fetchById: tanpa kategori eksplisit dan with_category false.
        $res = $this->controller()->fetchById($this->postRequest('/admin/fetch-service/by-id/fetch', [
            'api_id' => $apiId,
            'service_ids' => '101',
            'with_category' => false,
        ]));
        $this->assertSame(422, $res->getStatusCode());
        $this->assertArrayHasKey('service_category_id', $this->jsonData($res)['errors'] ?? []);

        // dollar_us tanpa kurs & provider kurs 0 => error validasi ramah.
        $noKurs = $this->makeReadyProvider('dollar_us', 0, 'persen', 10);
        $res = $this->controller()->singleServices($this->postRequest('/admin/fetch-service/single/services', [
            'api_id' => $noKurs,
            'currency' => 'dollar_us',
            'kurs' => null,
            'profit_type' => 'persen',
            'profit' => 10,
        ]));
        $this->assertSame(422, $res->getStatusCode());
        $this->assertStringContainsString('Kurs', $this->jsonData($res)['message']);
    }

    public function test_fetch_by_id_resolves_descriptions_only_for_requested_ids(): void
    {
        $apiId = $this->makeReadyProvider();
        $categoryId = $this->makeExplicitCategory('ZZ Fetch Explicit');

        $services = [
            ['id' => '501', 'name' => 'ZZ Fetch Only A', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '502', 'name' => 'ZZ Fetch Only B', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '503', 'name' => 'ZZ Fetch Only C', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
        ];

        Http::fake(function ($request) use ($services) {
            if ($request->url() === self::ENDPOINT) {
                return Http::response(['data' => $services], 200);
            }

            foreach (['501', '502', '503'] as $id) {
                if ($request->url() === 'https://zz-fetch.example.test/services/get-service-description/'.$id) {
                    return Http::response(['description' => 'Per-ID '.$id], 200);
                }
            }

            return Http::response([], 404);
        });

        $res = $this->controller()->fetchById($this->postRequest('/admin/fetch-service/by-id/fetch', [
            'api_id' => $apiId,
            'service_ids' => '501',
            'with_category' => false,
            'service_category_id' => $categoryId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));

        $this->assertSame(200, $res->getStatusCode());
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(1, $data['inserted']);
        $this->assertSame(0, $data['skipped']);

        $row = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 501)->first();
        $this->assertNotNull($row);
        $this->assertSame('Per-ID 501', $row->description);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://zz-fetch.example.test/services/get-service-description/501'
                && $request->method() === 'GET';
        });
        Http::assertNotSent(function ($request): bool {
            return in_array($request->url(), [
                'https://zz-fetch.example.test/services/get-service-description/502',
                'https://zz-fetch.example.test/services/get-service-description/503',
            ], true);
        });
    }

    public function test_single_import_resolves_descriptions_only_for_selected_ids(): void
    {
        $apiId = $this->makeReadyProvider();
        $categoryId = $this->makeExplicitCategory('ZZ Fetch Explicit');

        $services = [
            ['id' => '511', 'name' => 'ZZ Fetch Import A', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '512', 'name' => 'ZZ Fetch Import B', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '513', 'name' => 'ZZ Fetch Import C', 'category' => 'ZZ Fetch Cat One', 'description' => '', 'min' => 1, 'max' => 5, 'price' => '1000', 'refill' => 0, 'cancel' => 0, 'type' => 'Default'],
        ];

        Http::fake(function ($request) use ($services) {
            if ($request->url() === self::ENDPOINT) {
                return Http::response(['data' => $services], 200);
            }

            foreach (['511', '512', '513'] as $id) {
                if ($request->url() === 'https://zz-fetch.example.test/services/get-service-description/'.$id) {
                    return Http::response(['description' => 'Per-ID '.$id], 200);
                }
            }

            return Http::response([], 404);
        });

        $res = $this->controller()->singleImport($this->postRequest('/admin/fetch-service/single/import', [
            'api_id' => $apiId,
            'service_ids' => ['512'],
            'service_category_id' => $categoryId,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));

        $this->assertSame(200, $res->getStatusCode());
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(1, $data['inserted']);
        $this->assertSame(0, $data['skipped']);

        $row = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 512)->first();
        $this->assertNotNull($row);
        $this->assertSame('Per-ID 512', $row->description);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://zz-fetch.example.test/services/get-service-description/512'
                && $request->method() === 'GET';
        });
        Http::assertNotSent(function ($request): bool {
            return in_array($request->url(), [
                'https://zz-fetch.example.test/services/get-service-description/511',
                'https://zz-fetch.example.test/services/get-service-description/513',
            ], true);
        });
    }

    public function test_fetch_by_id_strips_four_byte_chars_from_service_fields_and_category(): void
    {
        $apiId = $this->makeReadyProvider();

        $services = [
            [
                'id' => '601',
                'name' => 'ZZ Fetch Rocket 🚀',
                'category' => 'ZZ Fetch Earth 🔱',
                'description' => "Baris 1 🚀\nBaris 2 ⚠️ penting 🌍",
                'min' => '1',
                'max' => '10',
                'price' => '5000',
                'refill' => 0,
                'cancel' => 0,
                'type' => '🚀 Custom ⚠️',
            ],
            [
                'id' => '602',
                'name' => '🚀🔱',
                'category' => 'ZZ Fetch Earth 🔱',
                'description' => 'Deskripsi normal 602',
                'min' => '1',
                'max' => '5',
                'price' => '2500',
                'refill' => 0,
                'cancel' => 0,
                'type' => '🔱',
            ],
        ];
        $this->fakeProvider($services);

        $res = $this->controller()->fetchById($this->postRequest('/admin/fetch-service/by-id/fetch', [
            'api_id' => $apiId,
            'service_ids' => '601,602',
            'with_category' => true,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));

        $this->assertSame(200, $res->getStatusCode());
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(2, $data['inserted']);
        $this->assertSame(0, $data['skipped']);
        $this->assertSame(['601', '602'], array_column($data['services'], 'service_id'));
        $this->assertSame('ZZ Fetch Rocket', $data['services'][0]['name']);
        $this->assertSame('ZZ Fetch Earth', $data['services'][0]['category']);
        $this->assertSame('Custom ⚠️', $data['services'][0]['type']);
        $this->assertSame('Service 602', $data['services'][1]['name']);
        $this->assertSame('Default', $data['services'][1]['type']);

        $row601 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 601)->first();
        $row602 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 602)->first();
        $this->assertNotNull($row601);
        $this->assertNotNull($row602);

        $this->assertSame('ZZ Fetch Rocket', $row601->name);
        $this->assertStringContainsString('Baris 1', $row601->description);
        $this->assertStringContainsString('Baris 2 ⚠️ penting', $row601->description);
        $this->assertStringContainsString("\n", $row601->description);
        $this->assertSame('Custom ⚠️', $row601->type);
        $this->assertSame('Service 602', $row602->name);
        $this->assertSame('Default', $row602->type);

        foreach ([$row601, $row602] as $row) {
            $this->assertNoFourByteChars($row->name, 'service.name');
            $this->assertNoFourByteChars($row->description, 'service.description');
            $this->assertNoFourByteChars($row->type, 'service.type');

            $log = DB::table('service_log')->where('service_id', (string) $row->id)->first();
            $this->assertNotNull($log, 'Layanan baru harus menulis service_log.');
            $this->assertNoFourByteChars($log->name, 'service_log.name');
        }

        $category = DB::table('service_category')
            ->where('id', (int) $row601->service_category_id)
            ->first();
        $this->assertNotNull($category);
        $this->assertSame('ZZ Fetch Earth', $category->name);
        $this->assertNoFourByteChars($category->name, 'service_category.name');
        $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $category->slug);
    }

    public function test_fetch_by_id_reuses_existing_category_and_strips_emoji_from_new_categories(): void
    {
        $apiId = $this->makeReadyProvider();
        $existingId = $this->makeExplicitCategory('ZZ Fetch Emoji Cat');

        $services = [
            [
                'id' => '611',
                'name' => 'ZZ Fetch Cat Reuse',
                'category' => 'ZZ Fetch Emoji Cat 🔱',
                'description' => 'Desc reuse',
                'min' => '1',
                'max' => '5',
                'price' => '1000',
                'refill' => 0,
                'cancel' => 0,
                'type' => 'Default',
            ],
            [
                'id' => '612',
                'name' => 'ZZ Fetch Cat New',
                'category' => '🌍 ZZ Fetch Emoji Suffix',
                'description' => 'Desc new',
                'min' => '1',
                'max' => '5',
                'price' => '2000',
                'refill' => 0,
                'cancel' => 0,
                'type' => 'Default',
            ],
        ];
        $this->fakeProvider($services);

        $res = $this->controller()->fetchById($this->postRequest('/admin/fetch-service/by-id/fetch', [
            'api_id' => $apiId,
            'service_ids' => '611,612',
            'with_category' => true,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
        ]));

        $this->assertSame(200, $res->getStatusCode());
        $data = $this->jsonData($res);
        $this->assertSame('success', $data['status'] ?? null);
        $this->assertSame(2, $data['inserted']);
        $this->assertSame('ZZ Fetch Emoji Cat', $data['services'][0]['category']);
        $this->assertSame('ZZ Fetch Emoji Suffix', $data['services'][1]['category']);

        $row611 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 611)->first();
        $row612 = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 612)->first();
        $this->assertNotNull($row611);
        $this->assertNotNull($row612);
        $this->assertSame($existingId, (int) $row611->service_category_id, 'Kategori existing harus dipakai ulang.');
        $this->assertSame(1, DB::table('service_category')->where('name', 'ZZ Fetch Emoji Cat')->count());

        $newCategory = DB::table('service_category')
            ->where('id', (int) $row612->service_category_id)
            ->first();
        $this->assertNotNull($newCategory);
        $this->assertSame('ZZ Fetch Emoji Suffix', $newCategory->name);
        $this->assertNoFourByteChars($newCategory->name, 'service_category.name');
        $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $newCategory->slug);
        $this->assertSame(1, DB::table('service_category')->where('name', 'ZZ Fetch Emoji Suffix')->count());

        $fetch = app(ProviderServiceFetchService::class);
        $this->assertSame('Uncategorized', $fetch->normalizeCategoryName('🔱🚀'));
        $this->assertSame('Uncategorized', $fetch->normalizeCategoryName('🔱'));
        $this->assertSame('Uncategorized', $fetch->normalizeCategoryName('  🔱  '));
        $this->assertSame('ZZ Fetch Mixed', $fetch->normalizeCategoryName('ZZ Fetch Mixed 🌍'));
    }

    public function test_import_mapped_sanitizes_direct_items_with_four_byte_chars(): void
    {
        $apiId = $this->makeReadyProvider();
        $fetch = app(ProviderServiceFetchService::class);
        $provider = $fetch->provider($apiId);

        $mapped = [[
            'service_id' => '621',
            'name' => 'ZZ Fetch Direct 🚀',
            'category' => 'ZZ Fetch Direct Cat 🔱',
            'description' => "Langsung 🚀\nBaris ⚠️",
            'price' => 15000,
            'profit_amount' => 500,
            'min' => 1,
            'max' => 10,
            'type' => '🚀 Direct Type ⚠️',
            'is_refill' => 0,
            'is_cancel' => 0,
        ]];

        $result = $fetch->importMapped(
            $provider,
            $mapped,
            fn (array $item): int => $fetch->findOrCreateCategory((string) $item['category'])
        );

        $this->assertSame(1, $result['inserted']);
        $this->assertSame(0, $result['skipped']);

        $row = DB::table('service')->where('api_id', $apiId)->where('api_service_id', 621)->first();
        $this->assertNotNull($row);
        $this->assertSame('ZZ Fetch Direct', $row->name);
        $this->assertSame("Langsung \nBaris ⚠️", $row->description);
        $this->assertSame('Direct Type ⚠️', $row->type);
        $this->assertNoFourByteChars($row->name, 'service.name');
        $this->assertNoFourByteChars($row->description, 'service.description');
        $this->assertNoFourByteChars($row->type, 'service.type');

        $category = DB::table('service_category')
            ->where('id', (int) $row->service_category_id)
            ->first();
        $this->assertNotNull($category);
        $this->assertSame('ZZ Fetch Direct Cat', $category->name);
        $this->assertNoFourByteChars($category->name, 'service_category.name');
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    private function assertNoFourByteChars(?string $value, string $message = ''): void
    {
        $this->assertSame(
            0,
            preg_match('/[\x{10000}-\x{10FFFF}]/u', (string) $value),
            $message !== '' ? $message : 'Nilai tidak boleh mengandung code point 4-byte.'
        );
    }

    private function controller(): ServiceFetchController
    {
        return app(ServiceFetchController::class);
    }

    private function createAdmins(): void
    {
        DB::table('admin')->insert([
            [
                'username' => self::OWNER_USERNAME,
                'password' => Hash::make(Str::random(16)),
                'full_name' => 'ZZ Fetch Owner',
                'level' => 'owner',
            ],
            [
                'username' => self::STAFF_USERNAME,
                'password' => Hash::make(Str::random(16)),
                'full_name' => 'ZZ Fetch Staff',
                'level' => 'admin',
            ],
        ]);

        $this->owner = Admin::query()->where('username', self::OWNER_USERNAME)->firstOrFail();
        $this->staff = Admin::query()->where('username', self::STAFF_USERNAME)->firstOrFail();
    }

    private function makeProvider(string $currency = 'idr', float $kurs = 0, string $profitType = 'biasa', float $profit = 0): int
    {
        return (int) DB::table('api')->insertGetId([
            'name' => self::PROVIDER_PREFIX.' '.Str::random(6),
            'api_id' => 'zz-fetch-api-id',
            'api_key' => 'zz-fetch-api-key',
            'secret_key' => 'zz-fetch-secret-key',
            'currency' => $currency,
            'kurs' => $kurs,
            'profit_type' => $profitType,
            'profit' => $profit,
            'is_auto_update' => 0,
            'status' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeConfig(int $apiId, array $overrides = []): void
    {
        DB::table('api_service')->insert(array_merge([
            'api_id' => $apiId,
            'end_point' => self::ENDPOINT,
            'success_response' => '',
            'method' => 'POST',
            'data_service_key' => 'data',
            'service_id_key' => 'id',
            'service_type_key' => 'type',
            'category_key' => 'category',
            'service_name_key' => 'name',
            'description_key' => 'description',
            'min_key' => 'min',
            'max_key' => 'max',
            'price_key' => 'price',
            'refill_key' => 'refill',
            'cancel_key' => 'cancel',
        ], $overrides));
    }

    private function makeParams(int $apiId): void
    {
        DB::table('api_request_param')->insert([
            [
                'api_id' => $apiId,
                'api_type' => 'service',
                'param_type' => 'custom',
                'param_key' => 'zz_fetch_token',
                'param_value' => 'zz-fetch-token',
            ],
            [
                'api_id' => $apiId,
                'api_type' => 'service',
                'param_type' => 'table_column',
                'param_key' => 'zz_fetch_ignored',
                'param_value' => 'must-not-send',
            ],
        ]);
    }

    private function makeReadyProvider(string $currency = 'idr', float $kurs = 0, string $profitType = 'biasa', float $profit = 0): int
    {
        $apiId = $this->makeProvider($currency, $kurs, $profitType, $profit);
        $this->makeConfig($apiId);
        $this->makeParams($apiId);

        return $apiId;
    }

    private function makeExplicitCategory(string $name): int
    {
        return (int) DB::table('service_category')->insertGetId([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sampleServices(): array
    {
        return [
            ['id' => '101', 'name' => 'ZZ Fetch Service A', 'category' => 'ZZ Fetch Cat One', 'description' => 'Desc A', 'min' => '10', 'max' => '100', 'price' => '10000', 'refill' => 1, 'cancel' => 0, 'type' => 'Default'],
            ['id' => '102', 'name' => 'ZZ Fetch Service B', 'category' => 'ZZ Fetch Cat Two', 'description' => 'Desc B', 'min' => '5', 'max' => '50', 'price' => '20000', 'refill' => 0, 'cancel' => true, 'type' => 'Custom'],
            ['id' => '103', 'name' => 'ZZ Fetch Service C', 'category' => 'ZZ Fetch Cat One', 'description' => 'Desc C', 'min' => '1', 'max' => '10', 'price' => '30000', 'refill' => '1', 'cancel' => '0', 'type' => 'Default'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $services
     */
    private function fakeProvider(array $services, string $dataKey = 'data'): void
    {
        $payload = $dataKey === '-' ? $services : [$dataKey => $services];

        Http::fake([
            self::ENDPOINT => Http::response($payload, 200),
        ]);
    }

    private function makeRequest(string $method, string $uri, array $parameters = []): Request
    {
        return Request::create($uri, $method, $parameters, server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_INERTIA' => 'true',
        ]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function postRequest(string $uri, array $parameters = []): Request
    {
        return Request::create($uri, 'POST', $parameters, server: [
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonData(JsonResponse $response): array
    {
        $data = $response->getData(true);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function inertiaPayload(InertiaResponse $inertia, Request $request): array
    {
        $payload = $inertia->toResponse($request)->getData(true);

        return is_array($payload) ? $payload : [];
    }

    private function cleanupDisposableData(): void
    {
        $apiIds = DB::table('api')
            ->where('name', 'like', self::PROVIDER_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($apiIds !== []) {
            $serviceIds = DB::table('service')
                ->whereIn('api_id', $apiIds)
                ->pluck('id')
                ->map(fn ($id): string => (string) $id)
                ->all();

            if ($serviceIds !== []) {
                DB::table('service_log')->whereIn('service_id', $serviceIds)->delete();
            }

            DB::table('service')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_request_param')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_service')->whereIn('api_id', $apiIds)->delete();
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }

        DB::table('service_category')
            ->where(function ($query): void {
                $query->where('name', 'like', self::CATEGORY_PREFIX.'%')
                    ->orWhere('slug', 'like', 'zz-fetch%');
            })
            ->delete();

        DB::table('admin')
            ->whereIn('username', [self::OWNER_USERNAME, self::STAFF_USERNAME])
            ->delete();
    }
}
