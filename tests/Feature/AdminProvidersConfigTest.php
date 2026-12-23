<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ApiProviderController;
use App\Http\Controllers\Admin\WebsiteConfigController;
use App\Models\Admin;
use App\Support\ProviderParam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji WebsiteConfigController + ApiProviderController langsung (routing
 * diwiring mandor). WAJIB DB_DATABASE=fp_test_dev.
 *
 * Semua data yang disentuh adalah disposable dan dibersihkan di
 * tearDown (termasuk admin test, key website_config zz_test_*, dan
 * provider ZZ Test Provider*). Nilai secret asli dari DB tidak pernah
 * dicetak: pemeriksaan memakai perbandingan substring boolean.
 */
class AdminProvidersConfigTest extends TestCase
{
    private const TEST_USERNAME = 'zz_admin_prov';

    private const PROVIDER_PREFIX = 'ZZ Test Provider';

    private const TEST_KEY = 'zz_test_setting';

    private const SECRET_KEY_UNDER_TEST = 'cekmutasi_token';

    /** @var list<string> */
    private const SECRET_KEYS = [
        'smtp_password',
        'tripay_private_key',
        'tripay_api_key',
        'flazpay_client_secret',
        'flazpay_client_id',
        'recaptcha_secret_key',
        'turnstile_secret_key',
        'cekmutasi_token',
        'borneo_gateway_token',
        'waysender_api_key',
        'cdn_secret_access_key',
    ];

    private ?string $originalSecretValue = null;

    private bool $originalSecretExisted = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin providers/config tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupAll();
        $this->makeTestAdmin();

        $admin = Admin::query()->where('username', self::TEST_USERNAME)->first();
        $this->assertNotNull($admin);
        $this->actingAs($admin, 'admin');
        $this->assertTrue(auth('admin')->check());

        $row = DB::table('website_config')->where('name', self::SECRET_KEY_UNDER_TEST)->first();
        $this->originalSecretExisted = $row !== null;
        $this->originalSecretValue = $row !== null ? (string) $row->value : null;
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupAll();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_website_config_index_never_exposes_real_secret_values(): void
    {
        $token = 'zz-secret-'.Str::random(24);
        $this->setSecretUnderTest($token);

        try {
            $request = $this->inertiaRequest('/admin/website-config');
            $inertia = app(WebsiteConfigController::class)->index();
            $this->assertInstanceOf(InertiaResponse::class, $inertia);

            $payload = $inertia->toResponse($request)->getData(true);
            $this->assertSame('admin/settings/index', $payload['component'] ?? null);

            $props = $payload['props'] ?? [];
            $this->assertArrayHasKey('tabs', $props);
            $serialized = (string) json_encode($props);

            // Nilai secret asli (yang baru saja ditulis) tidak boleh
            // muncul di mana pun dalam props. Tanpa mencetak nilainya.
            $this->assertFalse(
                str_contains($serialized, $token),
                'Props must not contain the real secret value.'
            );

            // Begitu pula nilai asli semua secret lain yang terisi di DB.
            foreach (self::SECRET_KEYS as $secretKey) {
                if ($secretKey === self::SECRET_KEY_UNDER_TEST) {
                    continue;
                }

                $stored = DB::table('website_config')->where('name', $secretKey)->value('value');
                if ($stored !== null && (string) $stored !== '') {
                    $this->assertFalse(
                        str_contains($serialized, (string) $stored),
                        "Props must not contain the real value of {$secretKey}."
                    );
                }
            }

            $items = $this->flattenTabs($props['tabs']);
            $this->assertArrayHasKey(self::SECRET_KEY_UNDER_TEST, $items);
            $item = $items[self::SECRET_KEY_UNDER_TEST];
            $this->assertTrue($item['secret'] ?? false, 'Secret key must be marked secret=true.');
            $this->assertTrue($item['filled'] ?? false, 'Filled secret must be marked filled=true.');
            $this->assertSame('••••••••', $item['value'] ?? null);

            foreach (self::SECRET_KEYS as $secretKey) {
                $this->assertArrayHasKey($secretKey, $items, "Canonical key {$secretKey} must be mapped to a tab.");
                $this->assertTrue($items[$secretKey]['secret'] ?? false, "{$secretKey} must be secret=true.");
            }
        } finally {
            $this->restoreSecretUnderTest();
        }
    }

    public function test_website_config_update_saves_non_secret_and_preserves_secret_on_empty(): void
    {
        $token = 'zz-secret-'.Str::random(24);
        $this->setSecretUnderTest($token);

        try {
            DB::table('website_config')->updateOrInsert(
                ['name' => self::TEST_KEY],
                ['value' => 'initial']
            );

            $request = Request::create('/admin/website-config', 'POST', [
                'section' => 'others',
                'values' => [
                    'others' => [
                        self::TEST_KEY => 'updated-value',
                        self::SECRET_KEY_UNDER_TEST => '',
                    ],
                ],
            ]);

            $response = app(WebsiteConfigController::class)->update($request);
            $this->assertSame(302, $response->getStatusCode());
            $this->assertNull($response->getSession()->get('responseError'));

            $this->assertSame(
                'updated-value',
                (string) DB::table('website_config')->where('name', self::TEST_KEY)->value('value')
            );

            // Secret kosong tidak mengubah nilai lama.
            $this->assertSame(
                $token,
                (string) DB::table('website_config')->where('name', self::SECRET_KEY_UNDER_TEST)->value('value')
            );

            // Placeholder masking juga tidak mengubah nilai lama.
            $placeholderRequest = Request::create('/admin/website-config', 'POST', [
                'section' => 'others',
                'values' => [
                    'others' => [
                        self::SECRET_KEY_UNDER_TEST => '••••••••',
                    ],
                ],
            ]);
            $placeholderResponse = app(WebsiteConfigController::class)->update($placeholderRequest);
            $this->assertSame(302, $placeholderResponse->getStatusCode());
            $this->assertNull($placeholderResponse->getSession()->get('responseError'));
            $this->assertSame(
                $token,
                (string) DB::table('website_config')->where('name', self::SECRET_KEY_UNDER_TEST)->value('value')
            );

            // Key di luar whitelist (bukan §4, bukan ada di tabel) menolak
            // seluruh request: tidak ada key yang ditulis, nilai valid lama tetap.
            $unknownResponse = app(WebsiteConfigController::class)->update(
                Request::create('/admin/website-config', 'POST', [
                    'section' => 'others',
                    'values' => [
                        'others' => [
                            self::TEST_KEY => 'must-not-overwrite',
                            'zz_unknown_key_not_whitelisted' => 'must-not-be-stored',
                        ],
                    ],
                ])
            );
            $this->assertSame(302, $unknownResponse->getStatusCode());
            $this->assertStringContainsString(
                'zz_unknown_key_not_whitelisted',
                (string) $unknownResponse->getSession()->get('responseError')
            );
            $this->assertSame(
                0,
                DB::table('website_config')->where('name', 'zz_unknown_key_not_whitelisted')->count()
            );
            $this->assertSame(
                'updated-value',
                (string) DB::table('website_config')->where('name', self::TEST_KEY)->value('value'),
                'Rejected request with foreign key must not modify valid keys.'
            );

            // Nilai secret baru non-kosong tersimpan.
            $newRequest = Request::create('/admin/website-config', 'POST', [
                'section' => 'others',
                'values' => [
                    'others' => [
                        self::SECRET_KEY_UNDER_TEST => 'zz-secret-baru',
                    ],
                ],
            ]);
            $newResponse = app(WebsiteConfigController::class)->update($newRequest);
            $this->assertSame(302, $newResponse->getStatusCode());
            $this->assertSame(
                'Pengaturan website berhasil disimpan.',
                $newResponse->getSession()->get('responseSuccess')
            );
            $this->assertSame(
                'zz-secret-baru',
                (string) DB::table('website_config')->where('name', self::SECRET_KEY_UNDER_TEST)->value('value')
            );
        } finally {
            $this->restoreSecretUnderTest();
            DB::table('website_config')->where('name', self::TEST_KEY)->delete();
        }
    }

    public function test_api_provider_create_toggle_and_destroy(): void
    {
        $name = self::PROVIDER_PREFIX.' '.Str::random(8);
        $apiKey = 'zz-provider-key-'.Str::random(12);
        $secretKey = 'zz-provider-secret-'.Str::random(12);

        $storeRequest = Request::create('/admin/api-providers', 'POST', [
            'name' => $name,
            'api_id' => 'zz-api-id',
            'api_key' => $apiKey,
            'secret_key' => $secretKey,
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_manual' => 0,
            'is_auto_update' => 0,
            'status' => 1,
        ]);

        $storeResponse = app(ApiProviderController::class)->store($storeRequest);
        $this->assertSame(302, $storeResponse->getStatusCode());

        $row = DB::table('api')->where('name', $name)->first();
        $this->assertNotNull($row, 'Disposable provider must be created.');
        $id = (int) $row->id;
        $this->assertSame(1, (int) $row->status);

        // Props detail/edit tidak boleh memuat api_key/secret_key mentah.
        $showRequest = $this->inertiaRequest('/admin/api-providers/'.$id);
        $showPayload = app(ApiProviderController::class)->show($id)->toResponse($showRequest)->getData(true);
        $this->assertSame('admin/providers/show', $showPayload['component'] ?? null);
        $providerProps = $showPayload['props']['provider'] ?? [];
        $this->assertSame('••••••••', $providerProps['api_key'] ?? null);
        $this->assertSame('••••••••', $providerProps['secret_key'] ?? null);
        $this->assertTrue($providerProps['api_key_filled'] ?? false);
        $this->assertTrue($providerProps['secret_key_filled'] ?? false);

        $serialized = (string) json_encode($showPayload['props'] ?? []);
        $this->assertFalse(str_contains($serialized, $apiKey), 'Props must not contain the raw provider api_key.');
        $this->assertFalse(str_contains($serialized, $secretKey), 'Props must not contain the raw provider secret_key.');

        $toggleResponse = app(ApiProviderController::class)->toggleStatus($id);
        $this->assertSame(302, $toggleResponse->getStatusCode());
        $this->assertSame(0, (int) DB::table('api')->where('id', $id)->value('status'));

        $destroyResponse = app(ApiProviderController::class)->destroy($id);
        $this->assertSame(302, $destroyResponse->getStatusCode());
        $this->assertSame(0, DB::table('api')->where('id', $id)->count());
    }

    public function test_api_provider_profile_calls_endpoint_updates_balance_without_leaking_secret(): void
    {
        $name = self::PROVIDER_PREFIX.' Profile '.Str::random(8);
        $apiKey = 'zz-provider-key-profile-'.Str::random(8);
        $secretKey = 'zz-provider-secret-profile-'.Str::random(8);

        $storeRequest = Request::create('/admin/api-providers', 'POST', [
            'name' => $name,
            'api_id' => 'zz-api-id',
            'api_key' => $apiKey,
            'secret_key' => $secretKey,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
            'status' => 1,
            'endpoints' => [
                'profile' => [
                    'end_point' => 'https://example.test/profile',
                    'method' => 'POST',
                    'success_response' => '{"balance":"123.45","currency":"IDR"}',
                    'balance_key' => 'balance',
                    'params' => [
                        ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                    ],
                ],
            ],
        ]);
        app(ApiProviderController::class)->store($storeRequest);

        $row = DB::table('api')->where('name', $name)->first();
        $this->assertNotNull($row);
        $id = (int) $row->id;

        Http::fake(['*' => Http::response(['balance' => 123.45, 'currency' => 'IDR'], 200)]);

        try {
            $response = app(ApiProviderController::class)->profile($id);

            $this->assertSame(302, $response->getStatusCode());
            $this->assertNull($response->getSession()->get('responseError'));
            $this->assertNotNull($response->getSession()->get('responseSuccess'));
            $this->assertEqualsWithDelta(
                123.45,
                (float) DB::table('api')->where('id', $id)->value('balance'),
                0.0001,
                'Provider balance must be updated from profile response.'
            );
            Http::assertSent(fn ($request) => str_contains($request->url(), 'example.test/profile'));

            // Param profile tersimpan sebagai marker aman (bukan api_key
            // plaintext), dan profile() mengirim api_key hasil resolve.
            $storedParam = (string) DB::table('api_request_param')
                ->where('api_id', $id)
                ->where('api_type', 'profile')
                ->where('param_key', 'key')
                ->value('param_value');
            $this->assertSame(ProviderParam::markerFor('api_key'), $storedParam);
            $this->assertFalse(str_contains($storedParam, $apiKey));

            Http::assertSent(function ($request) use ($apiKey): bool {
                $data = $request->data();

                return str_contains($request->url(), 'example.test/profile')
                    && ($data['key'] ?? null) === $apiKey
                    && ! str_contains((string) json_encode($data), ProviderParam::MARKER_PREFIX);
            });
        } finally {
            app(ApiProviderController::class)->destroy($id);
        }
    }

    public function test_api_provider_profile_without_profile_endpoint_sends_no_http(): void
    {
        $name = self::PROVIDER_PREFIX.' No Profile '.Str::random(8);

        $storeRequest = Request::create('/admin/api-providers', 'POST', [
            'name' => $name,
            'api_id' => 'zz-api-id',
            'api_key' => 'zz-provider-key-noprofile-'.Str::random(8),
            'secret_key' => 'zz-provider-secret-noprofile-'.Str::random(8),
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
            'status' => 1,
        ]);
        app(ApiProviderController::class)->store($storeRequest);

        $row = DB::table('api')->where('name', $name)->first();
        $this->assertNotNull($row);
        $id = (int) $row->id;

        Http::fake();

        try {
            $response = app(ApiProviderController::class)->profile($id);

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame(
                'API Request profil tidak tersedia',
                $response->getSession()->get('responseError')
            );
            Http::assertNothingSent();
        } finally {
            app(ApiProviderController::class)->destroy($id);
        }
    }

    public function test_api_provider_index_includes_endpoints_without_raw_secrets(): void
    {
        $name = self::PROVIDER_PREFIX.' Index '.Str::random(8);
        $apiKey = 'zz-provider-key-index-'.Str::random(10);
        $secretKey = 'zz-provider-secret-index-'.Str::random(10);

        $storeRequest = Request::create('/admin/api-providers', 'POST', [
            'name' => $name,
            'api_id' => 'zz-api-id',
            'api_key' => $apiKey,
            'secret_key' => $secretKey,
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
            'status' => 1,
            'endpoints' => [
                'profile' => [
                    'end_point' => 'https://example.test/profile',
                    'method' => 'POST',
                    'success_response' => '{"balance":"10"}',
                    'balance_key' => 'balance',
                    'params' => [
                        ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                        ['param_key' => 'secret', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'secret_key'],
                    ],
                ],
            ],
        ]);
        app(ApiProviderController::class)->store($storeRequest);

        $row = DB::table('api')->where('name', $name)->first();
        $this->assertNotNull($row);
        $id = (int) $row->id;

        try {
            $request = $this->inertiaRequest('/admin/api-providers?search='.urlencode($name));
            $payload = app(ApiProviderController::class)->index($request)->toResponse($request)->getData(true);
            $this->assertSame('admin/providers/index', $payload['component'] ?? null);

            $props = $payload['props'] ?? [];
            $rows = $props['providers']['data'] ?? [];
            $provider = null;
            foreach ($rows as $candidate) {
                if ((int) ($candidate['id'] ?? 0) === $id) {
                    $provider = $candidate;
                    break;
                }
            }

            $this->assertNotNull($provider, 'Disposable provider must be present in index rows.');
            $this->assertSame(
                'https://example.test/profile',
                $provider['endpoints']['profile']['end_point'] ?? null
            );

            $targets = [];
            foreach ((array) ($provider['endpoints']['profile']['params'] ?? []) as $param) {
                if (($param['param_type'] ?? null) === 'default_parameter') {
                    $targets[] = $param['param_target'] ?? null;
                    $this->assertSame('', (string) ($param['param_value'] ?? ''));
                }
            }
            $this->assertContains('api_key', $targets);
            $this->assertContains('secret_key', $targets);

            $serialized = (string) json_encode($props);
            $this->assertFalse(str_contains($serialized, $apiKey), 'Index props must not contain raw api_key.');
            $this->assertFalse(str_contains($serialized, $secretKey), 'Index props must not contain raw secret_key.');
        } finally {
            app(ApiProviderController::class)->destroy($id);
        }
    }

    public function test_api_provider_create_and_edit_endpoint_configs_with_masked_default_parameters(): void
    {
        $name = self::PROVIDER_PREFIX.' Endpoints '.Str::random(8);
        $apiKey = 'zz-provider-key-'.Str::random(12);
        $secretKey = 'zz-provider-secret-'.Str::random(12);
        $apiId = 'zz-api-'.Str::random(6);

        $serviceEndpoint = [
            'end_point' => 'https://example.test/services',
            'method' => 'get',
            'success_response' => '[{"service":1,"name":"Followers"}]',
            'data_service_key' => '-',
            'service_id_key' => 'service',
            'service_type_key' => 'type',
            'category_key' => 'category',
            'service_name_key' => 'name',
            'description_key' => '',
            'min_key' => 'min',
            'max_key' => 'max',
            'price_key' => 'rate',
            'refill_key' => 'refill',
            'cancel_key' => 'cancel',
            'params' => [
                ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                ['param_key' => 'action', 'param_type' => 'custom', 'param_value' => 'services', 'param_target' => ''],
            ],
        ];

        $storeRequest = Request::create('/admin/api-providers', 'POST', [
            'name' => $name,
            'api_id' => $apiId,
            'api_key' => $apiKey,
            'secret_key' => $secretKey,
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'persen',
            'profit' => 10,
            'is_manual' => 0,
            'is_auto_update' => 0,
            'status' => 1,
            'endpoints' => [
                'profile' => [
                    'end_point' => 'https://example.test/profile',
                    'method' => 'post',
                    'success_response' => '{"balance":"10"}',
                    'balance_key' => 'balance',
                    'params' => [
                        ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                        ['param_key' => 'secret', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'secret_key'],
                        ['param_key' => 'token', 'param_type' => 'custom', 'param_value' => $secretKey, 'param_target' => ''],
                        ['param_key' => 'action', 'param_type' => 'custom', 'param_value' => 'balance', 'param_target' => ''],
                    ],
                ],
                'service' => $serviceEndpoint,
                'order' => [
                    'end_point' => 'https://example.test/order',
                    'method' => 'POST',
                    'success_response' => '{"order":23501}',
                    'order_id_key' => 'order',
                    'params' => [
                        ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                        ['param_key' => 'action', 'param_type' => 'custom', 'param_value' => 'add', 'param_target' => ''],
                        ['param_key' => 'link', 'param_type' => 'table_column', 'param_value' => 'target', 'param_target' => ''],
                        ['param_key' => 'service', 'param_type' => 'table_column', 'param_value' => 'service_id', 'param_target' => ''],
                        ['param_key' => 'quantity', 'param_type' => 'table_column', 'param_value' => 'quantity', 'param_target' => ''],
                    ],
                ],
            ],
        ]);

        $storeResponse = app(ApiProviderController::class)->store($storeRequest);
        $this->assertSame(302, $storeResponse->getStatusCode());

        $row = DB::table('api')->where('name', $name)->first();
        $this->assertNotNull($row, 'Disposable provider must be created.');
        $id = (int) $row->id;

        $profileRow = DB::table('api_profile')->where('api_id', $id)->first();
        $this->assertNotNull($profileRow, 'api_profile row must be stored.');
        $this->assertSame('https://example.test/profile', $profileRow->end_point);
        $this->assertSame('POST', $profileRow->method);
        $this->assertSame('balance', $profileRow->balance_key);
        $this->assertSame('{"balance":"10"}', $profileRow->success_response);

        $serviceRow = DB::table('api_service')->where('api_id', $id)->first();
        $this->assertNotNull($serviceRow, 'api_service row must be stored.');
        $this->assertSame('GET', $serviceRow->method);
        $this->assertSame('-', $serviceRow->description_key);

        $orderRow = DB::table('api_order')->where('api_id', $id)->first();
        $this->assertNotNull($orderRow, 'api_order row must be stored.');
        $this->assertSame('order', $orderRow->order_id_key);

        $params = DB::table('api_request_param')->where('api_id', $id)->get();
        $profileParams = $params->where('api_type', 'profile');
        $this->assertSame(
            ProviderParam::markerFor('api_key'),
            (string) $profileParams->firstWhere('param_key', 'key')?->param_value,
            'default_parameter api_key must be stored as a safe marker.'
        );
        $this->assertSame(
            ProviderParam::markerFor('secret_key'),
            (string) $profileParams->firstWhere('param_key', 'secret')?->param_value,
            'default_parameter secret_key must be stored as a safe marker.'
        );
        $this->assertSame($apiKey, ProviderParam::resolveValue($id, ProviderParam::markerFor('api_key')));
        $this->assertSame($secretKey, ProviderParam::resolveValue($id, ProviderParam::markerFor('secret_key')));
        $this->assertSame(
            ProviderParam::markerFor('secret_key'),
            (string) $profileParams->firstWhere('param_key', 'token')?->param_value,
            'Custom param equal to provider secret must be stored as a safe marker.'
        );
        $this->assertSame('custom', (string) $profileParams->firstWhere('param_key', 'action')?->param_type);
        $this->assertSame('balance', (string) $profileParams->firstWhere('param_key', 'action')?->param_value);

        $orderParams = $params->where('api_type', 'order');
        $this->assertSame(
            ProviderParam::markerFor('api_key'),
            (string) $orderParams->firstWhere('param_key', 'key')?->param_value
        );

        // Tidak ada nilai secret/API key provider plaintext di api_request_param.
        $storedValues = (string) $params->pluck('param_value')->implode("\n");
        $this->assertFalse(str_contains($storedValues, $apiKey), 'api_request_param must not store raw api_key.');
        $this->assertFalse(str_contains($storedValues, $secretKey), 'api_request_param must not store raw secret_key.');
        $this->assertSame('table_column', (string) $orderParams->firstWhere('param_key', 'link')?->param_type);
        $this->assertSame('target', (string) $orderParams->firstWhere('param_key', 'link')?->param_value);
        $this->assertSame('table_column', (string) $orderParams->firstWhere('param_key', 'service')?->param_type);
        $this->assertSame('service_id', (string) $orderParams->firstWhere('param_key', 'service')?->param_value);
        $this->assertSame(1, (int) DB::table('api_service')->where('api_id', $id)->count());

        $editRequest = $this->inertiaRequest('/admin/api-providers/'.$id.'/edit');
        $editPayload = app(ApiProviderController::class)->edit($id)->toResponse($editRequest)->getData(true);
        $this->assertSame('admin/providers/form', $editPayload['component'] ?? null);

        $props = $editPayload['props'] ?? [];
        $this->assertSame('••••••••', $props['provider']['api_key'] ?? null);
        $this->assertSame('••••••••', $props['provider']['secret_key'] ?? null);

        $editProfileParams = $props['endpoints']['profile']['params'] ?? [];
        $targets = [];
        foreach ($editProfileParams as $param) {
            if (($param['param_type'] ?? null) === 'default_parameter') {
                $targets[] = $param['param_target'] ?? null;
                $this->assertSame('', (string) ($param['param_value'] ?? ''));
            }
        }
        $this->assertContains('api_key', $targets);
        $this->assertContains('secret_key', $targets);

        $serializedProps = (string) json_encode($props);
        $this->assertFalse(str_contains($serializedProps, $apiKey), 'Edit props must not contain raw api_key.');
        $this->assertFalse(str_contains($serializedProps, $secretKey), 'Edit props must not contain raw secret_key.');

        $createRequest = $this->inertiaRequest('/admin/api-providers/create');
        $createPayload = app(ApiProviderController::class)->create()->toResponse($createRequest)->getData(true);
        $this->assertSame('admin/providers/form', $createPayload['component'] ?? null);
        $createEndpoints = $createPayload['props']['endpoints'] ?? [];
        $this->assertCount(7, $createEndpoints);
        foreach (['profile', 'service', 'order', 'status', 'refill', 'status_refill', 'cancel'] as $type) {
            $this->assertArrayHasKey($type, $createEndpoints);
        }
    }

    public function test_api_provider_update_endpoint_config_and_default_parameter_follows_new_key(): void
    {
        $name = self::PROVIDER_PREFIX.' Update '.Str::random(8);
        $initialKey = 'zz-provider-key-initial-'.Str::random(8);

        $storeRequest = Request::create('/admin/api-providers', 'POST', [
            'name' => $name,
            'api_id' => 'zz-api-id',
            'api_key' => $initialKey,
            'secret_key' => 'zz-provider-secret-initial',
            'currency' => 'idr',
            'profit_type' => 'biasa',
            'profit' => 0,
            'status' => 1,
        ]);
        app(ApiProviderController::class)->store($storeRequest);

        $row = DB::table('api')->where('name', $name)->first();
        $this->assertNotNull($row);
        $id = (int) $row->id;

        $profileEndpoint = static fn (string $endPoint): array => [
            'end_point' => $endPoint,
            'method' => 'post',
            'success_response' => '{"balance":"10"}',
            'balance_key' => 'balance',
            'params' => [
                ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                ['param_key' => 'action', 'param_type' => 'custom', 'param_value' => 'balance', 'param_target' => ''],
            ],
        ];

        $firstKey = 'zz-provider-key-first-'.Str::random(10);
        $orderEndpoint = [
            'end_point' => 'https://example.test/order',
            'method' => 'POST',
            'success_response' => '{"order":23501}',
            'order_id_key' => 'order',
            'params' => [
                ['param_key' => 'link', 'param_type' => 'table_column', 'param_value' => 'target', 'param_target' => ''],
                ['param_key' => 'service', 'param_type' => 'table_column', 'param_value' => 'service_id', 'param_target' => ''],
                ['param_key' => 'quantity', 'param_type' => 'table_column', 'param_value' => 'quantity', 'param_target' => ''],
            ],
        ];

        $updateFirst = Request::create('/admin/api-providers/'.$id, 'PUT', [
            'name' => $name,
            'api_key' => $firstKey,
            'endpoints' => [
                'profile' => $profileEndpoint('https://example.test/profile'),
                'order' => $orderEndpoint,
            ],
        ]);
        $firstResponse = app(ApiProviderController::class)->update($updateFirst, $id);
        $this->assertSame(302, $firstResponse->getStatusCode());

        $this->assertSame(
            'https://example.test/profile',
            (string) DB::table('api_profile')->where('api_id', $id)->value('end_point')
        );
        $this->assertSame(
            'order',
            (string) DB::table('api_order')->where('api_id', $id)->value('order_id_key')
        );
        $storedFirstParam = (string) DB::table('api_request_param')
            ->where('api_id', $id)
            ->where('api_type', 'profile')
            ->where('param_key', 'key')
            ->value('param_value');
        $this->assertSame(ProviderParam::markerFor('api_key'), $storedFirstParam);
        $this->assertFalse(str_contains($storedFirstParam, $firstKey), 'api_request_param must not store raw api_key.');
        $this->assertSame($firstKey, ProviderParam::resolveValue($id, $storedFirstParam));
        $this->assertSame(
            'table_column',
            (string) DB::table('api_request_param')
                ->where('api_id', $id)
                ->where('api_type', 'order')
                ->where('param_key', 'link')
                ->value('param_type')
        );

        // Update dengan api_key baru: default_parameter harus ikut nilai baru.
        $secondKey = 'zz-provider-key-second-'.Str::random(10);
        $updateSecond = Request::create('/admin/api-providers/'.$id, 'PUT', [
            'name' => $name,
            'api_key' => $secondKey,
            'endpoints' => [
                'profile' => $profileEndpoint('https://example.test/profile'),
            ],
        ]);
        app(ApiProviderController::class)->update($updateSecond, $id);

        $storedSecondParam = (string) DB::table('api_request_param')
            ->where('api_id', $id)
            ->where('api_type', 'profile')
            ->where('param_key', 'key')
            ->value('param_value');
        $this->assertSame(ProviderParam::markerFor('api_key'), $storedSecondParam);
        $this->assertFalse(str_contains($storedSecondParam, $secondKey), 'api_request_param must not store raw api_key.');
        $this->assertSame($secondKey, ProviderParam::resolveValue($id, $storedSecondParam));
        $this->assertSame($secondKey, (string) DB::table('api')->where('id', $id)->value('api_key'));

        // Endpoint dengan end_point kosong tidak menghapus baris lama / menambah params.
        $profileParamsBefore = DB::table('api_request_param')
            ->where('api_id', $id)
            ->where('api_type', 'profile')
            ->count();
        $updateEmpty = Request::create('/admin/api-providers/'.$id, 'PUT', [
            'name' => $name,
            'endpoints' => [
                'profile' => [
                    'end_point' => '',
                    'method' => 'POST',
                    'success_response' => '{}',
                    'balance_key' => '',
                    'params' => [
                        ['param_key' => 'should_not_exist', 'param_type' => 'custom', 'param_value' => 'x', 'param_target' => ''],
                    ],
                ],
            ],
        ]);
        $emptyResponse = app(ApiProviderController::class)->update($updateEmpty, $id);
        $this->assertSame(302, $emptyResponse->getStatusCode());

        $this->assertSame(
            'https://example.test/profile',
            (string) DB::table('api_profile')->where('api_id', $id)->value('end_point')
        );
        $this->assertSame(
            $profileParamsBefore,
            (int) DB::table('api_request_param')->where('api_id', $id)->where('api_type', 'profile')->count()
        );
        $this->assertSame(
            0,
            (int) DB::table('api_request_param')->where('api_id', $id)->where('param_key', 'should_not_exist')->count()
        );

        // Key field wajib kosong saat end_point terisi -> ValidationException.
        $invalidKeyField = Request::create('/admin/api-providers/'.$id, 'PUT', [
            'name' => $name,
            'endpoints' => [
                'profile' => [
                    'end_point' => 'https://example.test/profile',
                    'method' => 'POST',
                    'success_response' => '{}',
                    'balance_key' => '',
                    'params' => [],
                ],
            ],
        ]);
        $keyFieldFailed = false;
        try {
            app(ApiProviderController::class)->update($invalidKeyField, $id);
        } catch (ValidationException $exception) {
            $keyFieldFailed = true;
            $this->assertArrayHasKey('endpoints.profile.balance_key', $exception->errors());
        }
        $this->assertTrue($keyFieldFailed, 'Empty required key field must trigger validation error.');

        // default_parameter dengan target tidak valid -> ValidationException.
        $invalidTarget = Request::create('/admin/api-providers/'.$id, 'PUT', [
            'name' => $name,
            'endpoints' => [
                'profile' => [
                    'end_point' => 'https://example.test/profile',
                    'method' => 'POST',
                    'success_response' => '{}',
                    'balance_key' => 'balance',
                    'params' => [
                        ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'bogus'],
                    ],
                ],
            ],
        ]);
        $targetFailed = false;
        try {
            app(ApiProviderController::class)->update($invalidTarget, $id);
        } catch (ValidationException $exception) {
            $targetFailed = true;
            $this->assertArrayHasKey('endpoints.profile.params.0.param_target', $exception->errors());
        }
        $this->assertTrue($targetFailed, 'Invalid default_parameter target must trigger validation error.');

        // default_parameter tanpa target -> ValidationException dari normalisasi.
        $missingTarget = Request::create('/admin/api-providers/'.$id, 'PUT', [
            'name' => $name,
            'endpoints' => [
                'profile' => [
                    'end_point' => 'https://example.test/profile',
                    'method' => 'POST',
                    'success_response' => '{}',
                    'balance_key' => 'balance',
                    'params' => [
                        ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => ''],
                    ],
                ],
            ],
        ]);
        $missingFailed = false;
        try {
            app(ApiProviderController::class)->update($missingTarget, $id);
        } catch (ValidationException $exception) {
            $missingFailed = true;
            $this->assertArrayHasKey('endpoints.profile.params', $exception->errors());
        }
        $this->assertTrue($missingFailed, 'default_parameter without target must trigger validation error.');
    }

    public function test_api_provider_legacy_end_point_seeds_marked_params_without_raw_api_key(): void
    {
        $name = self::PROVIDER_PREFIX.' LegacySeed '.Str::random(8);
        $apiKey = 'zz-provider-key-seed-'.Str::random(10);
        $secretKey = 'zz-provider-secret-seed-'.Str::random(10);
        $controller = app(ApiProviderController::class);
        $id = null;

        try {
            $storeRequest = Request::create('/admin/api-providers', 'POST', [
                'name' => $name,
                'api_id' => 'zz-api-id',
                'api_key' => $apiKey,
                'secret_key' => $secretKey,
                'currency' => 'idr',
                'profit_type' => 'biasa',
                'profit' => 0,
                'is_manual' => 0,
                'is_auto_update' => 0,
                'status' => 0,
                'end_point' => 'https://example.test/legacy-seed',
            ]);
            $this->assertSame(302, $controller->store($storeRequest)->getStatusCode());

            $row = DB::table('api')->where('name', $name)->first();
            $this->assertNotNull($row);
            $id = (int) $row->id;

            $params = DB::table('api_request_param')->where('api_id', $id)->get();
            $this->assertNotEmpty($params, 'Legacy end_point must seed api_request_param rows.');

            $storedValues = (string) $params->pluck('param_value')->implode("\n");
            $this->assertFalse(str_contains($storedValues, $apiKey), 'Seeded params must not store raw api_key.');
            $this->assertFalse(str_contains($storedValues, $secretKey), 'Seeded params must not store raw secret_key.');

            foreach ($params as $param) {
                if ((string) $param->param_key === 'key' && (string) $param->param_type === 'custom') {
                    $this->assertSame(
                        ProviderParam::markerFor('api_key'),
                        (string) $param->param_value,
                        'Seeded key params must use the safe api_key marker.'
                    );
                    $this->assertSame($apiKey, ProviderParam::resolveValue($id, $param->param_value));
                }
            }

            $editRequest = $this->inertiaRequest('/admin/api-providers/'.$id.'/edit');
            $editPayload = $controller->edit($id)->toResponse($editRequest)->getData(true);
            $serializedProps = (string) json_encode($editPayload['props'] ?? []);
            $this->assertFalse(str_contains($serializedProps, $apiKey), 'Edit props must not contain raw api_key.');
            $this->assertFalse(str_contains($serializedProps, $secretKey), 'Edit props must not contain raw secret_key.');
        } finally {
            if ($id !== null) {
                $controller->destroy($id);
            }
        }
    }

    public function test_manual_api_provider_ignores_endpoint_payload(): void
    {
        $name = self::PROVIDER_PREFIX.' Manual '.Str::random(8);

        $storeRequest = Request::create('/admin/api-providers', 'POST', [
            'name' => $name,
            'api_key' => 'zz-manual-key-'.Str::random(8),
            'is_manual' => 1,
            'is_auto_update' => 0,
            'status' => 1,
            'end_point' => 'https://example.test/legacy-profile',
            'endpoints' => [
                'profile' => [
                    'end_point' => 'https://example.test/profile',
                    'method' => 'POST',
                    'success_response' => '{"balance":"10"}',
                    'balance_key' => 'balance',
                    'params' => [
                        ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                    ],
                ],
            ],
        ]);

        $response = app(ApiProviderController::class)->store($storeRequest);
        $this->assertSame(302, $response->getStatusCode());

        $row = DB::table('api')->where('name', $name)->first();
        $this->assertNotNull($row);
        $id = (int) $row->id;

        $this->assertSame(1, (int) $row->is_manual);
        $this->assertNull(DB::table('api_profile')->where('api_id', $id)->first(), 'Manual provider must not store endpoint config.');
        $this->assertSame(0, (int) DB::table('api_request_param')->where('api_id', $id)->count());
    }

    public function test_api_provider_default_parameters_store_update_delete_and_mask_semantics(): void
    {
        $name = self::PROVIDER_PREFIX.' DefaultParams '.Str::random(8);
        $controller = app(ApiProviderController::class);
        $id = null;

        try {
            // Store memakai default_parameters tanpa field top-level.
            $storeRequest = Request::create('/admin/api-providers', 'POST', [
                'name' => $name,
                'default_parameters' => [
                    ['key' => 'api_id', 'value' => 'zz-id'],
                    ['key' => 'api_key', 'value' => 'zz-key'],
                    ['key' => 'secret_key', 'value' => 'zz-secret'],
                ],
                'currency' => 'idr',
                'profit_type' => 'biasa',
                'profit' => 0,
                'is_manual' => 0,
                'is_auto_update' => 0,
                'status' => 1,
            ]);
            $storeResponse = $controller->store($storeRequest);
            $this->assertSame(302, $storeResponse->getStatusCode());

            $row = DB::table('api')->where('name', $name)->first();
            $this->assertNotNull($row, 'Disposable provider must be created.');
            $id = (int) $row->id;
            $this->assertSame('zz-id', (string) $row->api_id);
            $this->assertSame('zz-key', (string) $row->api_key);
            $this->assertSame('zz-secret', (string) $row->secret_key);

            // Update: secret_key dihapus (clear), api_key kosong (preserve), api_id berubah.
            $updateClearRequest = Request::create('/admin/api-providers/'.$id, 'PUT', [
                'name' => $name,
                'default_parameters' => [
                    ['key' => 'api_id', 'value' => 'zz-id-2'],
                    ['key' => 'api_key', 'value' => ''],
                ],
            ]);
            $this->assertSame(302, $controller->update($updateClearRequest, $id)->getStatusCode());

            $row = DB::table('api')->where('id', $id)->first();
            $this->assertSame('zz-id-2', (string) $row->api_id);
            $this->assertSame('zz-key', (string) $row->api_key, 'Empty api_key row must preserve stored value.');
            $this->assertSame('', (string) $row->secret_key, 'Removed secret_key row must clear stored value.');

            // Update tanpa api_id: api_id dikosongkan, api_key & secret_key ter-update.
            $updateSecondRequest = Request::create('/admin/api-providers/'.$id, 'PUT', [
                'name' => $name,
                'default_parameters' => [
                    ['key' => 'api_key', 'value' => 'zz-key-2'],
                    ['key' => 'secret_key', 'value' => 'zz-secret-2'],
                ],
            ]);
            $this->assertSame(302, $controller->update($updateSecondRequest, $id)->getStatusCode());

            $row = DB::table('api')->where('id', $id)->first();
            $this->assertSame('', (string) $row->api_id);
            $this->assertSame('zz-key-2', (string) $row->api_key);
            $this->assertSame('zz-secret-2', (string) $row->secret_key);

            // Value MASK = placeholder rahasia: nilai lama dipertahankan.
            $updateMaskRequest = Request::create('/admin/api-providers/'.$id, 'PUT', [
                'name' => $name,
                'default_parameters' => [
                    ['key' => 'api_key', 'value' => '••••••••'],
                    ['key' => 'secret_key', 'value' => '••••••••'],
                ],
            ]);
            $this->assertSame(302, $controller->update($updateMaskRequest, $id)->getStatusCode());

            $row = DB::table('api')->where('id', $id)->first();
            $this->assertSame('zz-key-2', (string) $row->api_key, 'MASK placeholder must preserve api_key.');
            $this->assertSame('zz-secret-2', (string) $row->secret_key, 'MASK placeholder must preserve secret_key.');
        } finally {
            if ($id !== null) {
                $controller->destroy($id);
            }
        }
    }

    public function test_api_provider_default_parameters_rejects_duplicate_keys(): void
    {
        $name = self::PROVIDER_PREFIX.' DuplicateParams '.Str::random(8);
        $controller = app(ApiProviderController::class);
        $id = null;

        try {
            $storeRequest = Request::create('/admin/api-providers', 'POST', [
                'name' => $name,
                'default_parameters' => [
                    ['key' => 'api_key', 'value' => 'zz-key'],
                ],
                'currency' => 'idr',
                'profit_type' => 'biasa',
                'profit' => 0,
                'is_manual' => 0,
                'is_auto_update' => 0,
                'status' => 1,
            ]);
            $controller->store($storeRequest);

            $row = DB::table('api')->where('name', $name)->first();
            $this->assertNotNull($row);
            $id = (int) $row->id;

            $duplicateRequest = Request::create('/admin/api-providers/'.$id, 'PUT', [
                'name' => $name,
                'default_parameters' => [
                    ['key' => 'api_key', 'value' => 'zz-key-a'],
                    ['key' => 'api_key', 'value' => 'zz-key-b'],
                ],
            ]);

            $validationFailed = false;
            try {
                $controller->update($duplicateRequest, $id);
            } catch (ValidationException $exception) {
                $validationFailed = true;
                $errors = $exception->errors();
                $this->assertArrayHasKey('default_parameters.0.key', $errors);
                $this->assertArrayHasKey('default_parameters.1.key', $errors);
            }

            $this->assertTrue($validationFailed, 'Duplicate default_parameters keys must be rejected.');
            $this->assertSame(
                'zz-key',
                (string) DB::table('api')->where('id', $id)->value('api_key'),
                'Rejected validation must not modify stored provider.'
            );
        } finally {
            if ($id !== null) {
                $controller->destroy($id);
            }
        }
    }

    public function test_api_provider_endpoint_update_rejects_raw_provider_markers(): void
    {
        $name = self::PROVIDER_PREFIX.' MarkerReject '.Str::random(8);
        $controller = app(ApiProviderController::class);
        $id = null;

        try {
            $storeRequest = Request::create('/admin/api-providers', 'POST', [
                'name' => $name,
                'api_id' => 'zz-api-id',
                'api_key' => 'zz-provider-key-'.Str::random(10),
                'secret_key' => 'zz-provider-secret-'.Str::random(10),
                'currency' => 'idr',
                'profit_type' => 'biasa',
                'profit' => 0,
                'is_manual' => 0,
                'is_auto_update' => 0,
                'status' => 1,
                'endpoints' => [
                    'profile' => [
                        'end_point' => 'https://example.test/profile-marker',
                        'method' => 'POST',
                        'success_response' => '{"balance":"10"}',
                        'balance_key' => 'balance',
                        'params' => [
                            ['param_key' => 'key', 'param_type' => 'default_parameter', 'param_value' => '', 'param_target' => 'api_key'],
                            ['param_key' => 'action', 'param_type' => 'custom', 'param_value' => 'balance', 'param_target' => ''],
                        ],
                    ],
                ],
            ]);
            $this->assertSame(302, $controller->store($storeRequest)->getStatusCode());

            $row = DB::table('api')->where('name', $name)->first();
            $this->assertNotNull($row, 'Disposable provider must be created.');
            $id = (int) $row->id;

            $before = DB::table('api_request_param')
                ->where('api_id', $id)
                ->where('api_type', 'profile')
                ->orderBy('id')
                ->get(['param_key', 'param_value', 'param_type'])
                ->map(fn ($param): array => [
                    'param_key' => (string) $param->param_key,
                    'param_value' => (string) $param->param_value,
                    'param_type' => (string) $param->param_type,
                ])
                ->all();
            $this->assertNotEmpty($before);

            $marker = ProviderParam::markerFor('secret_key');

            foreach (['custom', 'table_column'] as $type) {
                $updateRequest = Request::create('/admin/api-providers/'.$id, 'PUT', [
                    'name' => $name,
                    'endpoints' => [
                        'profile' => [
                            'end_point' => 'https://example.test/profile-marker-updated',
                            'method' => 'POST',
                            'success_response' => '{"balance":"20"}',
                            'balance_key' => 'balance',
                            'params' => [
                                ['param_key' => 'leak_'.$type, 'param_type' => $type, 'param_value' => $marker, 'param_target' => ''],
                            ],
                        ],
                    ],
                ]);

                $rejected = false;
                try {
                    $controller->update($updateRequest, $id);
                } catch (ValidationException $exception) {
                    $rejected = true;
                    $this->assertArrayHasKey('endpoints.profile.params', $exception->errors());
                }

                $this->assertTrue($rejected, "Raw marker input ({$type}) must be rejected on endpoint update.");

                $after = DB::table('api_request_param')
                    ->where('api_id', $id)
                    ->where('api_type', 'profile')
                    ->orderBy('id')
                    ->get(['param_key', 'param_value', 'param_type'])
                    ->map(fn ($param): array => [
                        'param_key' => (string) $param->param_key,
                        'param_value' => (string) $param->param_value,
                        'param_type' => (string) $param->param_type,
                    ])
                    ->all();
                $this->assertSame($before, $after, 'Rejected update must not change api_request_param.');
                $this->assertSame(
                    'https://example.test/profile-marker',
                    (string) DB::table('api_profile')->where('api_id', $id)->value('end_point'),
                    'Rejected update must not change endpoint config.'
                );
            }
        } finally {
            if ($id !== null) {
                $controller->destroy($id);
            }
        }
    }

    private function inertiaRequest(string $uri): Request
    {
        return Request::create($uri, 'GET', server: ['HTTP_X_INERTIA' => 'true']);
    }

    /** @param array<string, mixed> $tabs @return array<string, array<string, mixed>> */
    private function flattenTabs(array $tabs): array
    {
        $flat = [];
        foreach ($tabs as $items) {
            foreach ((array) $items as $item) {
                if (isset($item['name'])) {
                    $flat[(string) $item['name']] = $item;
                }
            }
        }

        return $flat;
    }

    private function setSecretUnderTest(string $token): void
    {
        DB::table('website_config')->updateOrInsert(
            ['name' => self::SECRET_KEY_UNDER_TEST],
            ['value' => $token]
        );
    }

    private function restoreSecretUnderTest(): void
    {
        if ($this->originalSecretExisted) {
            DB::table('website_config')->updateOrInsert(
                ['name' => self::SECRET_KEY_UNDER_TEST],
                ['value' => $this->originalSecretValue]
            );
        } else {
            DB::table('website_config')->where('name', self::SECRET_KEY_UNDER_TEST)->delete();
        }
    }

    private function makeTestAdmin(): void
    {
        DB::table('admin')->insert([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Providers Test',
            'level' => 'owner',
        ]);
    }

    private function cleanupAll(): void
    {
        $this->restoreSecretUnderTestQuietly();
        DB::table('website_config')->where('name', 'like', 'zz_test_%')->delete();
        DB::table('website_config')->where('name', 'zz_unknown_key_not_whitelisted')->delete();

        $providerIds = DB::table('api')
            ->where('name', 'like', self::PROVIDER_PREFIX.'%')
            ->pluck('id')
            ->all();
        foreach ($providerIds as $providerId) {
            foreach ([
                'api_order', 'api_profile', 'api_status', 'api_service',
                'api_refill', 'api_refill_status', 'api_cancel',
                'api_request_param', 'service',
            ] as $table) {
                DB::table($table)->where('api_id', $providerId)->delete();
            }
        }
        DB::table('api')->where('name', 'like', self::PROVIDER_PREFIX.'%')->delete();

        DB::table('admin')->where('username', self::TEST_USERNAME)->delete();
    }

    private function restoreSecretUnderTestQuietly(): void
    {
        // tearDown cleanup harus aman dipanggil sebelum setUp selesai
        // (snapshot belum ada) maupun berulang kali.
        if ($this->originalSecretValue === null && ! $this->originalSecretExisted) {
            return;
        }

        $this->restoreSecretUnderTest();
    }
}
