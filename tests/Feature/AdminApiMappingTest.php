<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ApiCancelController;
use App\Http\Controllers\Admin\ApiOrderController;
use App\Http\Controllers\Admin\ApiProfileController;
use App\Http\Controllers\Admin\ApiRefillController;
use App\Http\Controllers\Admin\ApiRefillStatusController;
use App\Http\Controllers\Admin\ApiServiceController;
use App\Http\Controllers\Admin\ApiStatusController;
use App\Models\Admin;
use App\Support\ProviderParam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji modul admin mapping API (7 modul: cancel/order/profile/refill/
 * refill-status/service/status) dengan memanggil controller langsung.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test membuat baris disposable yang
 * menunjuk ke baris `api` NYATA yang bebas di ketujuh tabel mapping
 * (read-only, tidak diubah), memakai admin disposable `zz_admin_map`,
 * end_point berawalan https://zz-map.example.test, dan selalu
 * membersihkan semua baris test + admin di tearDown.
 */
class AdminApiMappingTest extends TestCase
{
    private const ADMIN_USERNAME = 'zz_admin_map';

    private const SECRET_PROVIDER_PREFIX = 'ZZ Map Secret Provider';

    private Admin $admin;

    /** @var array<string, array<int, int>> id baris disposable PER TABEL (id antar-tabel bisa sama!) */
    private array $createdIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin API mapping tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Map Test',
            'level' => 'owner',
        ]);

        $this->admin = Admin::query()
            ->where('username', self::ADMIN_USERNAME)
            ->firstOrFail();

        $this->actingAs($this->admin, 'admin');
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

    public function test_api_cancel_index_create_update_destroy(): void
    {
        $this->runMappingLifecycle([
            'controller' => ApiCancelController::class,
            'component' => 'admin/api-cancel',
            'table' => 'api_cancel',
            'api_type' => 'cancel',
            'fields' => ['cancel_id_key' => 'zz_cancel'],
        ]);
    }

    public function test_api_order_index_create_update_destroy(): void
    {
        $this->runMappingLifecycle([
            'controller' => ApiOrderController::class,
            'component' => 'admin/api-order',
            'table' => 'api_order',
            'api_type' => 'order',
            'fields' => ['order_id_key' => 'zz_order'],
        ]);
    }

    public function test_api_profile_index_create_update_destroy(): void
    {
        $this->runMappingLifecycle([
            'controller' => ApiProfileController::class,
            'component' => 'admin/api-profile',
            'table' => 'api_profile',
            'api_type' => 'profile',
            'fields' => ['balance_key' => 'zz_balance'],
        ]);
    }

    public function test_api_refill_index_create_update_destroy(): void
    {
        $this->runMappingLifecycle([
            'controller' => ApiRefillController::class,
            'component' => 'admin/api-refill',
            'table' => 'api_refill',
            'api_type' => 'refill',
            'fields' => ['refill_id_key' => 'zz_refill'],
        ]);
    }

    public function test_api_refill_status_index_create_update_destroy(): void
    {
        $this->runMappingLifecycle([
            'controller' => ApiRefillStatusController::class,
            'component' => 'admin/api-refill-status',
            'table' => 'api_refill_status',
            'api_type' => 'status_refill',
            'fields' => ['refill_id_key' => 'zz_refill_status'],
        ]);
    }

    public function test_api_service_index_create_update_destroy(): void
    {
        $this->runMappingLifecycle([
            'controller' => ApiServiceController::class,
            'component' => 'admin/api-service',
            'table' => 'api_service',
            'api_type' => 'service',
            'fields' => [
                'data_service_key' => 'zz_data',
                'service_id_key' => 'zz_sid',
                'category_key' => 'zz_cat',
                'service_name_key' => 'zz_sname',
                'service_type_key' => 'zz_stype',
                'description_key' => 'zz_desc',
                'min_key' => 'zz_min',
                'max_key' => 'zz_max',
                'price_key' => 'zz_price',
                'refill_key' => 'zz_refillkey',
                'cancel_key' => 'zz_cancelkey',
            ],
        ]);
    }

    public function test_api_status_index_create_update_destroy(): void
    {
        $this->runMappingLifecycle([
            'controller' => ApiStatusController::class,
            'component' => 'admin/api-status',
            'table' => 'api_status',
            'api_type' => 'status',
            'fields' => [
                'status_key' => 'zz_status',
                'start_count_key' => 'zz_start',
                'remains_key' => 'zz_remains',
            ],
        ]);
    }

    public function test_api_mapping_edit_masks_provider_secrets_and_update_preserves_markers(): void
    {
        $controller = app(ApiProfileController::class);
        $mask = '••••••••';

        $makeProvider = function (): array {
            $id = (int) DB::table('api')->insertGetId([
                'name' => self::SECRET_PROVIDER_PREFIX.' '.Str::random(8),
                'api_id' => 'zz-map-api-id-'.Str::random(8),
                'api_key' => 'zz-map-api-key-'.Str::random(12),
                'secret_key' => 'zz-map-secret-key-'.Str::random(12),
                'currency' => 'idr',
                'kurs' => 0,
                'profit_type' => 'biasa',
                'profit' => 0,
                'is_auto_update' => 0,
                'is_manual' => 0,
                'status' => 0,
            ]);
            $row = DB::table('api')->where('id', $id)->first();

            return [
                'id' => $id,
                'api_id' => (string) $row->api_id,
                'api_key' => (string) $row->api_key,
                'secret_key' => (string) $row->secret_key,
            ];
        };

        $provider = $makeProvider();
        $secondProvider = $makeProvider();

        try {
            $storePayload = [
                'api_id' => $provider['id'],
                'end_point' => 'https://zz-map.example.test/profile-secret',
                'method' => 'POST',
                'success_response' => '{"balance":1}',
                'balance_key' => 'balance',
                'params' => [
                    ['param_key' => 'key', 'param_value' => $provider['api_key'], 'param_type' => 'custom'],
                    ['param_key' => 'token', 'param_value' => $provider['secret_key'], 'param_type' => 'custom'],
                    ['param_key' => 'plain', 'param_value' => 'zz_map_val', 'param_type' => 'custom'],
                ],
            ];
            $controller->store($this->makeRequest('POST', '/admin/api-profile', $storePayload));

            $row = DB::table('api_profile')->where('api_id', $provider['id'])->first();
            $this->assertNotNull($row, 'store() must create a api_profile row.');

            $stored = DB::table('api_request_param')
                ->where('api_id', $provider['id'])
                ->where('api_type', 'profile')
                ->get();

            $this->assertSame(
                ProviderParam::markerFor('api_key'),
                (string) $stored->firstWhere('param_key', 'key')?->param_value,
                'Custom param equal to provider api_key must be stored as a marker.'
            );
            $this->assertSame(
                ProviderParam::markerFor('secret_key'),
                (string) $stored->firstWhere('param_key', 'token')?->param_value,
                'Custom param equal to provider secret_key must be stored as a marker.'
            );
            $this->assertSame('zz_map_val', (string) $stored->firstWhere('param_key', 'plain')?->param_value);

            $storedValues = (string) $stored->pluck('param_value')->implode("\n");
            $this->assertFalse(str_contains($storedValues, $provider['api_key']), 'DB must not store raw api_key.');
            $this->assertFalse(str_contains($storedValues, $provider['secret_key']), 'DB must not store raw secret_key.');
            $this->assertFalse(str_contains($storedValues, $mask), 'DB must not store literal mask.');

            // Edit: param yang marker/secret provider dikirim sebagai mask,
            // dan serialized props/query tidak memuat secret asli.
            $editRequest = $this->makeRequest('GET', '/admin/api-profile/'.$row->id.'/edit');
            $editPayload = $this->inertiaPayload($controller->edit((int) $row->id), $editRequest);
            $serializedProps = (string) json_encode($editPayload['props'] ?? []);

            $this->assertFalse(str_contains($serializedProps, $provider['api_key']), 'Edit props must not contain raw api_key.');
            $this->assertFalse(str_contains($serializedProps, $provider['secret_key']), 'Edit props must not contain raw secret_key.');
            $this->assertFalse(str_contains($serializedProps, $provider['api_id']), 'Edit props must not contain raw provider api_id.');

            $editParams = [];
            foreach ((array) ($editPayload['props']['params'] ?? []) as $param) {
                $param = (array) $param;
                $editParams[(string) ($param['param_key'] ?? '')] = $param;
            }
            $this->assertSame($mask, (string) ($editParams['key']['param_value'] ?? ''));
            $this->assertSame($mask, (string) ($editParams['token']['param_value'] ?? ''));
            $this->assertSame('zz_map_val', (string) ($editParams['plain']['param_value'] ?? ''));
            $this->assertSame('custom', (string) ($editParams['key']['param_type'] ?? ''));

            // Update dengan field masked: nilai marker/secret lama dipertahankan
            // (bukan menimpa dengan mask), nilai secret baru dinormalisasi.
            $updatePayload = [
                'api_id' => $provider['id'],
                'end_point' => 'https://zz-map.example.test/profile-secret-updated',
                'method' => 'POST',
                'success_response' => '{"balance":2}',
                'balance_key' => 'balance',
                'params' => [
                    ['param_key' => 'key', 'param_value' => $mask, 'param_type' => 'custom'],
                    ['param_key' => 'token', 'param_value' => $mask, 'param_type' => 'custom'],
                    ['param_key' => 'plain', 'param_value' => 'zz_map_val2', 'param_type' => 'custom'],
                    ['param_key' => 'newsec', 'param_value' => $provider['secret_key'], 'param_type' => 'custom'],
                    ['param_key' => 'newapiid', 'param_value' => $provider['api_id'], 'param_type' => 'custom'],
                ],
            ];
            $controller->update($this->makeRequest('PUT', '/admin/api-profile/'.$row->id, $updatePayload), (int) $row->id);

            $updated = DB::table('api_request_param')
                ->where('api_id', $provider['id'])
                ->where('api_type', 'profile')
                ->get();
            $updatedValues = (string) $updated->pluck('param_value')->implode("\n");

            $this->assertSame(ProviderParam::markerFor('api_key'), (string) $updated->firstWhere('param_key', 'key')?->param_value);
            $this->assertSame(ProviderParam::markerFor('secret_key'), (string) $updated->firstWhere('param_key', 'token')?->param_value);
            $this->assertSame('zz_map_val2', (string) $updated->firstWhere('param_key', 'plain')?->param_value);
            $this->assertSame(ProviderParam::markerFor('secret_key'), (string) $updated->firstWhere('param_key', 'newsec')?->param_value);
            $this->assertSame(ProviderParam::markerFor('api_id'), (string) $updated->firstWhere('param_key', 'newapiid')?->param_value);
            $this->assertFalse(str_contains($updatedValues, $mask), 'Update must never store the literal mask.');
            $this->assertFalse(str_contains($updatedValues, $provider['api_key']), 'Update must not store raw api_key.');
            $this->assertFalse(str_contains($updatedValues, $provider['secret_key']), 'Update must not store raw secret_key.');
            $this->assertFalse(str_contains($updatedValues, $provider['api_id']), 'Update must not store raw provider api_id.');

            // Ganti api_id ke provider lain: marker tetap marker dan normalisasi
            // mengikuti secret provider baru.
            $switchPayload = $updatePayload;
            $switchPayload['api_id'] = $secondProvider['id'];
            $switchPayload['params'] = [
                ['param_key' => 'key', 'param_value' => $mask, 'param_type' => 'custom'],
                ['param_key' => 'token', 'param_value' => $secondProvider['secret_key'], 'param_type' => 'custom'],
            ];
            $controller->update($this->makeRequest('PUT', '/admin/api-profile/'.$row->id, $switchPayload), (int) $row->id);

            $switched = DB::table('api_request_param')
                ->where('api_id', $secondProvider['id'])
                ->where('api_type', 'profile')
                ->get();
            $storedKey = (string) $switched->firstWhere('param_key', 'key')?->param_value;
            $this->assertSame(ProviderParam::markerFor('api_key'), $storedKey);
            $this->assertSame(
                $secondProvider['api_key'],
                ProviderParam::resolveValue($secondProvider['id'], $storedKey),
                'Marker must resolve to the new provider api_key after api_id switch.'
            );
            $this->assertSame(
                ProviderParam::markerFor('secret_key'),
                (string) $switched->firstWhere('param_key', 'token')?->param_value
            );
            $this->assertSame(
                0,
                (int) DB::table('api_request_param')->where('api_id', $provider['id'])->where('api_type', 'profile')->count(),
                'Old provider params must be removed after switch.'
            );
        } finally {
            foreach ([$provider['id'], $secondProvider['id']] as $disposableProviderId) {
                DB::table('api_profile')->where('api_id', $disposableProviderId)->delete();
                DB::table('api_request_param')->where('api_id', $disposableProviderId)->delete();
                DB::table('api')->where('id', $disposableProviderId)->delete();
            }
        }
    }

    public function test_api_mapping_rejects_raw_provider_markers_from_input(): void
    {
        $controller = app(ApiProfileController::class);
        $marker = ProviderParam::markerFor('secret_key');

        $providerId = (int) DB::table('api')->insertGetId([
            'name' => self::SECRET_PROVIDER_PREFIX.' Marker Input '.Str::random(8),
            'api_id' => 'zz-marker-api-id-'.Str::random(8),
            'api_key' => 'zz-marker-api-key-'.Str::random(12),
            'secret_key' => 'zz-marker-secret-key-'.Str::random(12),
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_auto_update' => 0,
            'is_manual' => 0,
            'status' => 0,
        ]);

        $basePayload = fn (string $key, string $value, string $type): array => [
            'api_id' => $providerId,
            'end_point' => 'https://zz-map.example.test/profile-marker',
            'method' => 'POST',
            'success_response' => '{"balance":1}',
            'balance_key' => 'balance',
            'params' => [
                ['param_key' => $key, 'param_value' => $value, 'param_type' => $type],
            ],
        ];

        try {
            // Store dengan marker literal ditolak untuk custom maupun table_column.
            foreach (['custom', 'table_column'] as $type) {
                $rejected = false;
                try {
                    $controller->store($this->makeRequest(
                        'POST',
                        '/admin/api-profile',
                        $basePayload('zz_marker_'.$type, $marker, $type)
                    ));
                } catch (ValidationException $exception) {
                    $rejected = true;
                    $this->assertArrayHasKey('params', $exception->errors());
                }

                $this->assertTrue($rejected, "Raw marker input ({$type}) must be rejected on store.");
                $this->assertSame(
                    0,
                    (int) DB::table('api_profile')->where('api_id', $providerId)->count(),
                    'Rejected store must not create a mapping row.'
                );
                $this->assertSame(
                    0,
                    (int) DB::table('api_request_param')->where('api_id', $providerId)->count(),
                    'Rejected store must not write request params.'
                );
            }

            // Siapkan mapping valid sebagai baseline update.
            $controller->store($this->makeRequest(
                'POST',
                '/admin/api-profile',
                $basePayload('zz_marker_safe', 'zz_safe_value', 'custom')
            ));

            $row = DB::table('api_profile')->where('api_id', $providerId)->first();
            $this->assertNotNull($row, 'Valid store must create api_profile row.');

            $updatePayload = $basePayload('zz_marker_safe', $marker, 'custom');
            $updatePayload['end_point'] = 'https://zz-map.example.test/profile-marker-updated';

            // Update dengan marker literal ditolak untuk custom maupun table_column,
            // dan param lama tidak berubah.
            foreach (['custom', 'table_column'] as $type) {
                $payload = $updatePayload;
                $payload['params'] = [
                    ['param_key' => 'zz_marker_safe', 'param_value' => $marker, 'param_type' => $type],
                ];

                $rejected = false;
                try {
                    $controller->update(
                        $this->makeRequest('PUT', '/admin/api-profile/'.$row->id, $payload),
                        (int) $row->id
                    );
                } catch (ValidationException $exception) {
                    $rejected = true;
                    $this->assertArrayHasKey('params', $exception->errors());
                }

                $this->assertTrue($rejected, "Raw marker input ({$type}) must be rejected on update.");

                $params = DB::table('api_request_param')
                    ->where('api_id', $providerId)
                    ->where('api_type', 'profile')
                    ->get();
                $this->assertCount(1, $params, 'Rejected update must not add/remove params.');
                $this->assertSame('zz_marker_safe', (string) $params->first()->param_key);
                $this->assertSame('zz_safe_value', (string) $params->first()->param_value);
                $this->assertSame(
                    'https://zz-map.example.test/profile-marker',
                    (string) DB::table('api_profile')->where('id', $row->id)->value('end_point'),
                    'Rejected update must not change the mapping row.'
                );
            }
        } finally {
            DB::table('api_profile')->where('api_id', $providerId)->delete();
            DB::table('api_request_param')->where('api_id', $providerId)->delete();
            DB::table('api')->where('id', $providerId)->delete();
        }
    }

    /**
     * @param  array{controller: class-string, component: string, table: string, api_type: string, fields: array<string, string>}  $config
     */
    private function runMappingLifecycle(array $config): void
    {
        $controller = app($config['controller']);
        $table = $config['table'];
        $apiId = $this->freeApiId($table);
        $slug = Str::slug($table);

        // Index: komponen Inertia benar.
        $indexRequest = $this->makeRequest('GET', '/admin/'.$slug.'/index');
        $index = $controller->index($indexRequest);
        $this->assertInstanceOf(InertiaResponse::class, $index);
        $indexPayload = $this->inertiaPayload($index, $indexRequest);
        $this->assertSame($config['component'].'/Index', $indexPayload['component'] ?? null);

        // Create: form hanya memuat opsi provider id+name (tanpa kredensial).
        $createRequest = $this->makeRequest('GET', '/admin/'.$slug.'/create');
        $createPayload = $this->inertiaPayload($controller->create(), $createRequest);
        $this->assertSame($config['component'].'/Create', $createPayload['component'] ?? null);
        $apis = $createPayload['props']['apis'] ?? null;
        $this->assertIsArray($apis);
        $this->assertNotEmpty($apis, 'Create props must list real api providers.');
        foreach ($apis as $api) {
            $this->assertSame(['id', 'name'], array_keys($api), 'Provider options must expose only id+name (never secrets).');
        }
        $this->assertContains($apiId, array_column($apis, 'id'));

        // Store: baris disposable + satu parameter request.
        $storePayload = [
            'api_id' => $apiId,
            'end_point' => 'https://zz-map.example.test/'.$slug,
            'method' => 'GET',
            'success_response' => '{"result":true}',
            'params' => [
                ['param_key' => 'zz_map_key', 'param_value' => 'zz_map_val', 'param_type' => 'custom'],
            ],
        ] + $config['fields'];

        $controller->store($this->makeRequest('POST', '/admin/'.$slug, $storePayload));

        $row = DB::table($table)->where('api_id', $apiId)->first();
        $this->assertNotNull($row, "store() must create a {$table} row.");
        $this->assertSame('https://zz-map.example.test/'.$slug, $row->end_point);
        $this->createdIds[$table][] = (int) $row->id;
        foreach ($config['fields'] as $field => $value) {
            $this->assertSame($value, $row->{$field}, "store() must persist {$field}.");
        }
        $this->assertTrue(
            DB::table('api_request_param')
                ->where('api_id', $apiId)
                ->where('api_type', $config['api_type'])
                ->where('param_key', 'zz_map_key')
                ->where('param_value', 'zz_map_val')
                ->exists(),
            'store() must write the request param.'
        );

        // Duplikat api_id untuk modul yang sama ditolak (semantik CI).
        try {
            $controller->store($this->makeRequest('POST', '/admin/'.$slug, $storePayload));
            $this->fail('Duplicate api_id store must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // Index (search by api_id): baris disposable terlihat.
        $searchRequest = $this->makeRequest('GET', '/admin/'.$slug.'/index', ['search' => (string) $apiId]);
        $searchPayload = $this->inertiaPayload($controller->index($searchRequest), $searchRequest);
        $rowIds = array_column($searchPayload['props']['items']['data'] ?? [], 'id');
        $this->assertContains((int) $row->id, array_map('intval', $rowIds), 'Index search must find the disposable row.');

        // Edit: komponen benar, item + params termuat.
        $editRequest = $this->makeRequest('GET', '/admin/'.$slug.'/'.(int) $row->id.'/edit');
        $editPayload = $this->inertiaPayload($controller->edit((int) $row->id), $editRequest);
        $this->assertSame($config['component'].'/Edit', $editPayload['component'] ?? null);
        $this->assertSame((int) $row->id, (int) ($editPayload['props']['item']['id'] ?? 0));
        $this->assertNotEmpty($editPayload['props']['params'] ?? null, 'Edit props must carry existing params.');

        // Update: endpoint & semua *_key berubah, params terganti.
        $updatePayload = $storePayload;
        $updatePayload['end_point'] = 'https://zz-map.example.test/'.$slug.'-updated';
        $updatePayload['method'] = 'POST';
        $updatePayload['params'] = [
            ['param_key' => 'zz_map_key', 'param_value' => 'zz_map_val2', 'param_type' => 'table_column'],
        ];
        foreach (array_keys($config['fields']) as $field) {
            $updatePayload[$field] = $config['fields'][$field].'_updated';
        }

        $controller->update($this->makeRequest('PUT', '/admin/'.$slug.'/'.(int) $row->id, $updatePayload), (int) $row->id);

        $updated = DB::table($table)->where('id', $row->id)->first();
        $this->assertNotNull($updated, 'update() must keep the row.');
        $this->assertSame('https://zz-map.example.test/'.$slug.'-updated', $updated->end_point);
        $this->assertSame('POST', $updated->method);
        foreach ($config['fields'] as $field => $value) {
            $this->assertSame($value.'_updated', $updated->{$field}, "update() must persist {$field}.");
        }
        $this->assertTrue(
            DB::table('api_request_param')
                ->where('api_id', $apiId)
                ->where('api_type', $config['api_type'])
                ->where('param_value', 'zz_map_val2')
                ->exists(),
            'update() must replace request params.'
        );
        $this->assertFalse(
            DB::table('api_request_param')
                ->where('api_id', $apiId)
                ->where('api_type', $config['api_type'])
                ->where('param_value', 'zz_map_val')
                ->exists(),
            'Old param value must be gone after update.'
        );

        // Destroy: baris + parameternya hilang.
        $controller->destroy($this->makeRequest('DELETE', '/admin/'.$slug.'/'.(int) $row->id), (int) $row->id);

        $this->assertFalse(DB::table($table)->where('id', $row->id)->exists(), 'destroy() must delete the row.');
        $this->assertFalse(
            DB::table('api_request_param')
                ->where('api_id', $apiId)
                ->where('api_type', $config['api_type'])
                ->where('param_key', 'zz_map_key')
                ->exists(),
            'destroy() must delete request params.'
        );
    }

    /**
     * api.id nyata (read-only) yang belum punya baris di tabel mapping ini.
     * Urutan preferensi: bebas di SEMUA tabel bila ada, selain itu bebas
     * hanya di tabel yang sedang diuji.
     */
    private function freeApiId(string $table): int
    {
        $tables = ['api_cancel', 'api_order', 'api_profile', 'api_refill', 'api_refill_status', 'api_service', 'api_status'];

        $query = DB::table('api');
        foreach ($tables as $t) {
            $query->whereNotExists(fn ($q) => $q->from($t)->whereColumn($t.'.api_id', 'api.id'));
        }
        $allFree = $query->first();

        // Fallback generik: bebas di tabel target.
        if ($allFree === null) {
            $candidate = DB::table('api')
                ->whereNotExists(fn ($q) => $q->from($table)->whereColumn($table.'.api_id', 'api.id'))
                ->value('id');
            $this->assertNotNull($candidate, 'fp_test_dev must have a real api row free for '.$table.'.');
            return (int) $candidate;
        }

        // Pastikan juga bebas di tabel target (allFree sudah menjamin, double-check murah).
        $this->assertFalse(DB::table($table)->where('api_id', (int) $allFree->id)->exists());

        return (int) $allFree->id;
    }

    private function makeRequest(string $method, string $uri, array $parameters = []): Request
    {
        return Request::create($uri, $method, $parameters, server: ['HTTP_X_INERTIA' => 'true']);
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
        $tables = ['api_cancel', 'api_order', 'api_profile', 'api_refill', 'api_refill_status', 'api_service', 'api_status'];
        $apiTypes = ['cancel', 'order', 'profile', 'refill', 'status_refill', 'service', 'status'];

        DB::table('api_request_param')
            ->where('param_key', 'like', 'zz_map%')
            ->whereIn('api_type', $apiTypes)
            ->delete();

        foreach ($tables as $table) {
            if (DB::getSchemaBuilder()->hasColumn($table, 'end_point')) {
                DB::table($table)->where('end_point', 'like', 'https://zz-map.example.test/%')->delete();
            }
        }

        foreach ($this->createdIds as $table => $ids) {
            if ($ids !== []) {
                DB::table($table)->whereIn('id', $ids)->delete();
            }
        }

        // Provider disposable untuk uji masking secret mapping.
        $secretProviderIds = DB::table('api')
            ->where('name', 'like', self::SECRET_PROVIDER_PREFIX.'%')
            ->pluck('id')
            ->all();
        foreach ($secretProviderIds as $secretProviderId) {
            foreach ($tables as $table) {
                DB::table($table)->where('api_id', $secretProviderId)->delete();
            }
            DB::table('api_request_param')->where('api_id', $secretProviderId)->delete();
        }
        DB::table('api')->where('name', 'like', self::SECRET_PROVIDER_PREFIX.'%')->delete();

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
