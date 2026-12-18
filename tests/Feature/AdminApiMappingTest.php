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

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
