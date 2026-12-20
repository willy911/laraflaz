<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\ServiceCategoryController;
use App\Http\Controllers\Admin\ServiceController;
use App\Http\Controllers\Admin\UserController;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji modul admin pengguna/layanan (batch 7) dengan memanggil controller
 * langsung. WAJIB DB_DATABASE=fp_test_dev — test membuat data disposable
 * berawalan "zz_batch7" (admin `zz_admin_batch7`, user, layanan, kategori)
 * dan selalu membersihkannya di tearDown, termasuk saat test gagal.
 */
class AdminUsersServicesTest extends TestCase
{
    private const ADMIN_USERNAME = 'zz_admin_batch7';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin users/services tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Batch7 Test',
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

    public function test_user_toggle_status_verif_and_generate_api_key_change_db_without_exposing_secrets(): void
    {
        $oldApiKey = Str::random(32);
        $userId = DB::table('user')->insertGetId([
            'username' => 'zz_batch7usr',
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Batch7 User',
            'email' => 'zz_batch7@example.test',
            'balance' => 1000,
            'level' => 'Member',
            'status' => 1,
            'is_verif' => 0,
            'api_key' => $oldApiKey,
            'pin' => 123456,
            'verification_key' => 'zz-batch7-verification-secret',
            'log_token' => 'zz-batch7-log-token',
            'token' => 'zz-batch7-token',
            'whitelist_ip' => '',
            'whatsapp_number' => '081234567890',
            'is_read_popup' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sensitiveKeys = ['password', 'pin', 'api_key', 'verification_key', 'log_token', 'token', 'remember_token'];

        // Index: props tidak boleh memuat kolom sensitif; queries tersedia.
        $indexRequest = $this->makeRequest('GET', '/admin/user', ['search' => 'zz_batch7usr']);
        $index = app(UserController::class)->index($indexRequest);
        $this->assertInstanceOf(InertiaResponse::class, $index);
        $indexProps = $this->inertiaProps($index, $indexRequest);

        $this->assertArrayHasKey('queries', $indexProps, 'Index users must send queries counts.');
        $this->assertIsArray($indexProps['queries']);
        $this->assertGreaterThanOrEqual(1, (int) ($indexProps['queries']['total'] ?? 0));

        $row = $indexProps['users']['data'][0] ?? null;
        $this->assertIsArray($row, 'Disposable user must appear in index.');
        foreach ($sensitiveKeys as $key) {
            $this->assertArrayNotHasKey($key, $row, "Index user prop must not expose {$key}.");
        }

        // Show: props tidak boleh memuat kolom sensitif maupun nilai secret-nya.
        $showRequest = $this->makeRequest('GET', "/admin/user/{$userId}");
        $show = app(UserController::class)->show($userId);
        $showProps = $this->inertiaProps($show, $showRequest);
        $shownUser = $showProps['user'] ?? null;
        $this->assertIsArray($shownUser);

        foreach ($sensitiveKeys as $key) {
            $this->assertArrayNotHasKey($key, $shownUser, "Show user prop must not expose {$key}.");
        }

        $encodedShow = json_encode($showProps, JSON_UNESCAPED_SLASHES) ?: '';
        $this->assertStringNotContainsString($oldApiKey, $encodedShow, 'Show props must not contain api_key value.');
        $this->assertStringNotContainsString('zz-batch7-verification-secret', $encodedShow, 'Show props must not contain verification_key value.');

        // toggleStatus mengubah DB.
        app(UserController::class)->toggleStatus($this->makeRequest('POST', "/admin/user/{$userId}/status"), $userId);
        $this->assertSame(0, (int) DB::table('user')->where('id', $userId)->value('status'));

        // toggleVerif mengubah DB.
        app(UserController::class)->toggleVerif($this->makeRequest('POST', "/admin/user/{$userId}/verif"), $userId);
        $this->assertSame(1, (int) DB::table('user')->where('id', $userId)->value('is_verif'));

        // generateApiKey mengubah DB dan tidak menampilkan key baru di mana pun.
        $generateResponse = app(UserController::class)->generateApiKey($this->makeRequest('POST', "/admin/user/{$userId}/generate-api-key"), $userId);
        $newApiKey = (string) DB::table('user')->where('id', $userId)->value('api_key');

        $this->assertNotSame($oldApiKey, $newApiKey, 'generateApiKey must rotate api_key.');
        $this->assertSame(32, strlen($newApiKey), 'Generated api_key must be 32 chars.');
        $this->assertStringNotContainsString($newApiKey, (string) $generateResponse->getContent(), 'Generated api_key must not appear in response body.');

        if (method_exists($generateResponse, 'getSession') && $generateResponse->getSession() !== null) {
            $flash = (string) $generateResponse->getSession()->get('responseSuccess', '');
            $this->assertStringNotContainsString($newApiKey, $flash, 'Generated api_key must not appear in flash.');
        }
    }

    public function test_user_update_password_clears_legacy_tokens_and_password_reset_rows(): void
    {
        $userId = DB::table('user')->insertGetId([
            'username' => 'zz_batch7pwd',
            'password' => Hash::make('OldAdminPass123'),
            'full_name' => 'ZZ Batch7 Password User',
            'email' => 'zz_batch7pwd@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'is_verif' => 0,
            'api_key' => Str::random(32),
            'pin' => 0,
            'verification_key' => Str::random(32),
            'log_token' => 'zz-batch7-log-token',
            'token' => 'zz-batch7-token',
            'whitelist_ip' => '',
            'whatsapp_number' => '081234567891',
            'is_read_popup' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => 'zz_batch7pwd@example.test',
            'token' => Hash::make('zz-batch7-reset-token'),
            'created_at' => now(),
        ]);

        $basePayload = [
            'username' => 'zz_batch7pwd',
            'email' => 'zz_batch7pwd@example.test',
            'full_name' => 'ZZ Batch7 Password User',
            'balance' => 0,
            'level' => 'Member',
            'whatsapp_number' => '081234567891',
            'pin' => 0,
            'status' => 1,
            'is_verif' => 0,
        ];

        $controller = app(UserController::class);

        // Update tanpa password: token/reset row tidak disentuh.
        $controller->update($this->makeRequest('PUT', "/admin/user/{$userId}", $basePayload), $userId);

        $unchanged = DB::table('user')->where('id', $userId)->first();
        $this->assertSame('zz-batch7-token', (string) $unchanged->token);
        $this->assertSame('zz-batch7-log-token', (string) $unchanged->log_token);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'zz_batch7pwd@example.test')->count());

        // Update dengan password baru: token/log_token dikosongkan + reset row dihapus.
        $controller->update($this->makeRequest('PUT', "/admin/user/{$userId}", array_merge($basePayload, [
            'password' => 'NewAdminPass123',
        ])), $userId);

        $updated = DB::table('user')->where('id', $userId)->first();
        $this->assertTrue(Hash::check('NewAdminPass123', (string) $updated->password));
        $this->assertSame('', (string) $updated->token);
        $this->assertSame('', (string) $updated->log_token);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'zz_batch7pwd@example.test')->count());
    }

    public function test_service_create_toggle_status_and_destroy(): void
    {
        $apiId = DB::table('api')->value('id');
        $categoryId = DB::table('service_category')->value('id');
        $this->assertNotNull($apiId, 'fp_test_dev must have an api row.');
        $this->assertNotNull($categoryId, 'fp_test_dev must have a service_category row.');

        $serviceName = 'ZZ Batch7 Service '.Str::random(6);
        $apiServiceId = random_int(900_000_000, 999_999_999);

        $storeRequest = $this->makeRequest('POST', '/admin/service', [
            'service_category_id' => (int) $categoryId,
            'api_id' => (int) $apiId,
            'api_service_id' => $apiServiceId,
            'name' => $serviceName,
            'description' => 'ZZ Batch7 disposable service.',
            'price' => 1000,
            'profit' => 100,
            'custom_profit' => 0,
            'min' => 10,
            'max' => 1000,
            'type' => 'Default',
            'time' => 'New Service',
            'status' => 1,
        ]);

        app(ServiceController::class)->store($storeRequest);

        $service = DB::table('service')->where('name', $serviceName)->first();
        $this->assertNotNull($service, 'Service must be created via store().');
        $this->assertSame(1100.0, (float) $service->price, 'Stored price = form price + profit (CI semantics).');
        $this->assertSame(1, (int) $service->status);

        // toggleStatus: status berubah, is_auto_update ikut, service_log tertulis.
        app(ServiceController::class)->toggleStatus($this->makeRequest('POST', "/admin/service/{$service->id}/status"), (int) $service->id);

        $toggled = DB::table('service')->where('id', $service->id)->first();
        $this->assertSame(0, (int) $toggled->status, 'toggleStatus must deactivate the service.');
        $this->assertSame(0, (int) $toggled->is_auto_update, 'is_auto_update must follow status.');
        $this->assertTrue(
            DB::table('service_log')->where('service_id', (string) $service->id)->where('update_type', 'DISABLED')->exists(),
            'toggleStatus must write a DISABLED service_log.'
        );

        // destroy: layanan hilang, log DIHAPUS tertulis.
        app(ServiceController::class)->destroy($this->makeRequest('DELETE', "/admin/service/{$service->id}"), (int) $service->id);

        $this->assertFalse(DB::table('service')->where('id', $service->id)->exists(), 'destroy must delete the service.');
        $this->assertTrue(
            DB::table('service_log')->where('service_id', (string) $service->id)->where('type', 'DIHAPUS')->exists(),
            'destroy must write a DIHAPUS service_log.'
        );
    }

    public function test_service_show_json_returns_service_and_order_stats(): void
    {
        $service = $this->existingServiceRow();

        $response = $this->getJson("/admin/service/{$service->id}");

        $response->assertOk();
        $response->assertJsonStructure([
            'service' => ['id', 'name'],
            'orderStats' => ['total', 'revenue'],
        ]);
        $this->assertSame((int) $service->id, (int) $response->json('service.id'));
    }

    public function test_service_show_browser_redirects_to_index_detail_modal(): void
    {
        $service = $this->existingServiceRow();

        $this->get("/admin/service/{$service->id}")
            ->assertRedirect("/admin/service?detail={$service->id}");
    }

    public function test_service_edit_json_returns_service_with_base_price_categories_providers(): void
    {
        $service = $this->existingServiceRow();

        $response = $this->getJson("/admin/service/{$service->id}/edit");

        $response->assertOk();
        $response->assertJsonStructure([
            'service' => ['id', 'base_price'],
            'categories',
            'providers',
        ]);

        $payload = $response->json();
        $this->assertIsArray($payload['categories'] ?? null);
        $this->assertIsArray($payload['providers'] ?? null);

        $expectedBasePrice = round((float) $service->price - (float) $service->profit, 2);
        $this->assertEqualsWithDelta(
            $expectedBasePrice,
            (float) ($payload['service']['base_price'] ?? 0),
            0.001,
            'base_price must equal price - profit (CI semantics).'
        );
    }

    public function test_service_edit_browser_redirects_to_index_edit_modal(): void
    {
        $service = $this->existingServiceRow();

        $this->get("/admin/service/{$service->id}/edit")
            ->assertRedirect("/admin/service?edit={$service->id}");
    }

    public function test_service_category_create_update_and_destroy(): void
    {
        $initialName = 'ZZ Batch7 Category '.Str::random(6);

        app(ServiceCategoryController::class)->store($this->makeRequest('POST', '/admin/service-category', [
            'name' => $initialName,
        ]));

        $category = DB::table('service_category')->where('name', $initialName)->first();
        $this->assertNotNull($category, 'Category must be created via store().');
        $this->assertSame(Str::slug($initialName), $category->slug);

        $updatedName = 'ZZ Batch7 Category Renamed '.Str::random(6);
        app(ServiceCategoryController::class)->update($this->makeRequest('PUT', "/admin/service-category/{$category->id}", [
            'name' => $updatedName,
        ]), (int) $category->id);

        $renamed = DB::table('service_category')->where('id', $category->id)->first();
        $this->assertNotNull($renamed);
        $this->assertSame($updatedName, $renamed->name, 'update() must rename the category.');
        $this->assertSame(Str::slug($updatedName), $renamed->slug);

        app(ServiceCategoryController::class)->destroy($this->makeRequest('DELETE', "/admin/service-category/{$category->id}"), (int) $category->id);

        $this->assertFalse(DB::table('service_category')->where('id', $category->id)->exists(), 'destroy must delete the category.');
    }

    public function test_admin_user_cannot_destroy_themselves(): void
    {
        $request = $this->makeRequest('DELETE', "/admin/admin/{$this->admin->id}");
        $request->setUserResolver(fn (): Admin => $this->admin);

        $response = app(AdminUserController::class)->destroy($request, (int) $this->admin->id);

        $this->assertTrue(
            DB::table('admin')->where('id', $this->admin->id)->exists(),
            'Destroying own admin account must be rejected (row still exists).'
        );

        if (method_exists($response, 'getSession') && $response->getSession() !== null) {
            $this->assertSame(
                'Anda tidak dapat menghapus akun admin yang sedang login.',
                (string) $response->getSession()->get('responseError', '')
            );
        }
    }

    /**
     * Ambil satu baris layanan yang sudah ada di fp_test_dev (read-only).
     */
    private function existingServiceRow(): object
    {
        $service = DB::table('service')->select(['id', 'price', 'profit'])->orderBy('id')->first();
        $this->assertNotNull($service, 'fp_test_dev must have a service row.');

        return $service;
    }

    private function makeRequest(string $method, string $uri, array $parameters = []): Request
    {
        return Request::create($uri, $method, $parameters, server: ['HTTP_X_INERTIA' => 'true']);
    }

    /**
     * @return array<string, mixed>
     */
    private function inertiaProps(InertiaResponse $inertia, Request $request): array
    {
        $payload = $inertia->toResponse($request)->getData(true);

        return is_array($payload['props'] ?? null) ? $payload['props'] : [];
    }

    private function cleanupDisposableData(): void
    {
        // Layanan disposable (+ log-nya yang berasosiasi nama ZZ Batch7).
        $serviceIds = DB::table('service')->where('name', 'like', 'ZZ Batch7%')->pluck('id');
        if ($serviceIds->isNotEmpty()) {
            DB::table('service_log')->whereIn('service_id', $serviceIds->map(fn ($id): string => (string) $id)->all())->delete();
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }
        DB::table('service_log')->where('name', 'like', 'ZZ Batch7%')->delete();

        // Kategori disposable beserta layanan di dalamnya (semantik destroy CI).
        $categoryIds = DB::table('service_category')->where('name', 'like', 'ZZ Batch7%')->pluck('id');
        if ($categoryIds->isNotEmpty()) {
            DB::table('service')->whereIn('service_category_id', $categoryIds)->delete();
            DB::table('service_category')->whereIn('id', $categoryIds)->delete();
        }

        // User disposable beserta relasi cascade-nya (semantik destroy CI).
        $userRows = DB::table('user')->where('username', 'like', 'zz_batch7%')->get(['id', 'email']);
        $userIds = $userRows->pluck('id');
        if ($userIds->isNotEmpty()) {
            foreach (['log_login_user', 'log_register_user', 'deposit', 'order_list', 'cookie', 'log_balance_usage', 'ticket'] as $table) {
                if (DB::getSchemaBuilder()->hasTable($table) && DB::getSchemaBuilder()->hasColumn($table, 'user_id')) {
                    DB::table($table)->whereIn('user_id', $userIds)->delete();
                }
            }
            if (DB::getSchemaBuilder()->hasTable('password_reset_tokens')) {
                DB::table('password_reset_tokens')->whereIn('email', $userRows->pluck('email')->filter()->all())->delete();
            }
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
