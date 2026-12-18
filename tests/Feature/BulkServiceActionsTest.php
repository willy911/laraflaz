<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ServiceController;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Uji aksi massal layanan (ServiceController::bulkAction) langsung ke
 * controller (routing diwiring mandor). WAJIB DB_DATABASE=fp_test_dev.
 *
 * Semua data yang disentuh disposable: layanan berprefix
 * 'zz-bulk-service-' / 'zz-bulk-emoji-', log layanan dengan service_id
 * layanan uji, dan admin zz_bulk_service_admin; semuanya dibersihkan di tearDown.
 */
class BulkServiceActionsTest extends TestCase
{
    private const TEST_USERNAME = 'zz_bulk_service_admin';

    private const SERVICE_PREFIX = 'zz-bulk-service-';

    private const EMOJI_SERVICE_PREFIX = 'zz-bulk-emoji-';

    /** @var list<int> */
    private array $createdServiceIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Bulk service action tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupAll();
        $this->makeTestAdmin();

        $admin = Admin::query()->where('username', self::TEST_USERNAME)->first();
        $this->assertNotNull($admin);
        $this->actingAs($admin, 'admin');
        $this->assertTrue(auth('admin')->check());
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

    public function test_bulk_disable_sets_status_zero_and_logs_for_selected_services_only(): void
    {
        $controller = app(ServiceController::class);

        $firstId = $this->makeService();
        $secondId = $this->makeService();
        $untouchedId = $this->makeService();

        $response = $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
            'action' => 'disable',
            'ids' => [$firstId, $secondId],
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            '2 layanan berhasil dinonaktifkan.',
            $response->getSession()->get('responseSuccess')
        );

        foreach ([$firstId, $secondId] as $id) {
            $row = DB::table('service')->where('id', $id)->first();
            $this->assertNotNull($row);
            $this->assertSame(0, (int) $row->status);
            $this->assertSame(0, (int) $row->is_auto_update);
        }

        $untouched = DB::table('service')->where('id', $untouchedId)->first();
        $this->assertNotNull($untouched);
        $this->assertSame(1, (int) $untouched->status);
        $this->assertSame(1, (int) $untouched->is_auto_update);

        $loggedIds = DB::table('service_log')
            ->whereIn('service_id', [(string) $firstId, (string) $secondId])
            ->where('type', 'MAINTENANCE')
            ->where('update_type', 'DISABLED')
            ->pluck('service_id')
            ->all();
        $this->assertEqualsCanonicalizing([(string) $firstId, (string) $secondId], $loggedIds);

        // Jalur JSON memakai bentuk {status, message} tanpa redirect.
        $jsonResponse = $controller->bulkAction(Request::create(
            '/admin/service/bulk',
            'POST',
            ['action' => 'disable', 'ids' => [$untouchedId]],
            server: ['HTTP_ACCEPT' => 'application/json'],
        ));

        $this->assertSame(200, $jsonResponse->getStatusCode());
        $payload = $jsonResponse->getData(true);
        $this->assertSame('success', $payload['status'] ?? null);
        $this->assertSame('1 layanan berhasil dinonaktifkan.', $payload['message'] ?? null);
        $this->assertSame(0, (int) DB::table('service')->where('id', $untouchedId)->value('status'));
    }

    public function test_bulk_activate_sets_status_one_and_logs_for_selected_services_only(): void
    {
        $controller = app(ServiceController::class);

        $firstId = $this->makeService(status: 0);
        $secondId = $this->makeService(status: 0);
        $untouchedId = $this->makeService(status: 0);

        $response = $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
            'action' => 'activate',
            'ids' => [$firstId, $secondId],
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            '2 layanan berhasil diaktifkan.',
            $response->getSession()->get('responseSuccess')
        );

        foreach ([$firstId, $secondId] as $id) {
            $row = DB::table('service')->where('id', $id)->first();
            $this->assertNotNull($row);
            $this->assertSame(1, (int) $row->status);
            $this->assertSame(1, (int) $row->is_auto_update);
        }

        $untouched = DB::table('service')->where('id', $untouchedId)->first();
        $this->assertNotNull($untouched);
        $this->assertSame(0, (int) $untouched->status);
        $this->assertSame(0, (int) $untouched->is_auto_update);

        $logs = DB::table('service_log')
            ->whereIn('service_id', [(string) $firstId, (string) $secondId])
            ->where('type', 'LAYANAN AKTIF')
            ->where('note', 'Layanan bisa digunakan kembali')
            ->where('update_type', 'ACTIVATED')
            ->pluck('service_id')
            ->all();
        $this->assertEqualsCanonicalizing([(string) $firstId, (string) $secondId], $logs);

        // Jalur JSON memakai bentuk {status, message} tanpa redirect.
        $jsonResponse = $controller->bulkAction(Request::create(
            '/admin/service/bulk',
            'POST',
            ['action' => 'activate', 'ids' => [$untouchedId]],
            server: ['HTTP_ACCEPT' => 'application/json'],
        ));

        $this->assertSame(200, $jsonResponse->getStatusCode());
        $payload = $jsonResponse->getData(true);
        $this->assertSame('success', $payload['status'] ?? null);
        $this->assertSame('1 layanan berhasil diaktifkan.', $payload['message'] ?? null);
        $row = DB::table('service')->where('id', $untouchedId)->first();
        $this->assertSame(1, (int) $row->status);
        $this->assertSame(1, (int) $row->is_auto_update);
    }

    public function test_bulk_actions_handle_emoji_service_names_without_sql_error(): void
    {
        $controller = app(ServiceController::class);

        $suffix = Str::lower(Str::random(6));
        $emojiName = self::EMOJI_SERVICE_PREFIX.'🚀-'.$suffix;
        $serviceId = $this->makeService(name: $emojiName);

        // Nonaktifkan layanan beremoji: mutator ServiceLog harus membuang
        // karakter di luar Latin-1 agar insert ke service_log.name tidak error.
        $disableResponse = $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
            'action' => 'disable',
            'ids' => [$serviceId],
        ]));

        $this->assertSame(302, $disableResponse->getStatusCode());
        $this->assertSame('1 layanan berhasil dinonaktifkan.', $disableResponse->getSession()->get('responseSuccess'));

        $disableLog = DB::table('service_log')
            ->where('service_id', (string) $serviceId)
            ->where('update_type', 'DISABLED')
            ->first();
        $this->assertNotNull($disableLog);
        $this->assertSame(self::EMOJI_SERVICE_PREFIX.'-'.$suffix, $disableLog->name);
        $this->assertDoesNotMatchRegularExpression('/[^\x{0000}-\x{00FF}]/u', $disableLog->name);

        // Aktifkan kembali layanan beremoji: tetap aman dan log ACTIVATED tersimpan.
        $activateResponse = $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
            'action' => 'activate',
            'ids' => [$serviceId],
        ]));

        $this->assertSame(302, $activateResponse->getStatusCode());
        $this->assertSame('1 layanan berhasil diaktifkan.', $activateResponse->getSession()->get('responseSuccess'));

        $activateLog = DB::table('service_log')
            ->where('service_id', (string) $serviceId)
            ->where('update_type', 'ACTIVATED')
            ->first();
        $this->assertNotNull($activateLog);
        $this->assertSame(self::EMOJI_SERVICE_PREFIX.'-'.$suffix, $activateLog->name);
        $this->assertSame('LAYANAN AKTIF', $activateLog->type);
        $this->assertSame('Layanan bisa digunakan kembali', $activateLog->note);
        $this->assertSame(1, (int) DB::table('service')->where('id', $serviceId)->value('status'));
        $this->assertSame(1, (int) DB::table('service')->where('id', $serviceId)->value('is_auto_update'));
    }

    public function test_bulk_delete_removes_selected_services_and_writes_delete_logs(): void
    {
        $controller = app(ServiceController::class);

        $firstId = $this->makeService();
        $secondId = $this->makeService();
        $untouchedId = $this->makeService();

        $response = $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
            'action' => 'delete',
            'ids' => [$firstId, $secondId],
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            '2 layanan berhasil dihapus.',
            $response->getSession()->get('responseSuccess')
        );

        $this->assertSame(0, DB::table('service')->whereIn('id', [$firstId, $secondId])->count());
        $this->assertSame(1, DB::table('service')->where('id', $untouchedId)->count());

        $loggedIds = DB::table('service_log')
            ->whereIn('service_id', [(string) $firstId, (string) $secondId])
            ->where('type', 'DIHAPUS')
            ->where('update_type', 'DELETED')
            ->pluck('service_id')
            ->all();
        $this->assertEqualsCanonicalizing([(string) $firstId, (string) $secondId], $loggedIds);
    }

    public function test_bulk_action_rejects_invalid_action_and_invalid_ids_without_side_effects(): void
    {
        $controller = app(ServiceController::class);
        $serviceId = $this->makeService();

        // Action di luar disable/activate/delete ditolak dan data tidak berubah.
        try {
            $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
                'action' => 'invalid-action',
                'ids' => [$serviceId],
            ]));
            $this->fail('Invalid bulk action must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('action', $exception->errors());
        }

        $row = DB::table('service')->where('id', $serviceId)->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->status);

        // ids kosong ditolak.
        try {
            $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
                'action' => 'disable',
                'ids' => [],
            ]));
            $this->fail('Empty ids must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ids', $exception->errors());
        }

        // ids non-integer ditolak.
        try {
            $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
                'action' => 'delete',
                'ids' => ['abc'],
            ]));
            $this->fail('Non-integer ids must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ids.0', $exception->errors());
        }

        // Batas wajar: lebih dari 500 id ditolak.
        try {
            $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
                'action' => 'delete',
                'ids' => range(1, 501),
            ]));
            $this->fail('Too many ids must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ids', $exception->errors());
        }

        $this->assertSame(1, DB::table('service')->where('id', $serviceId)->count());
    }

    public function test_bulk_action_with_unknown_ids_returns_error_flash_and_json(): void
    {
        $controller = app(ServiceController::class);
        $unknownId = 2147483000;

        $response = $controller->bulkAction(Request::create('/admin/service/bulk', 'POST', [
            'action' => 'delete',
            'ids' => [$unknownId],
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            'Layanan terpilih tidak ditemukan.',
            $response->getSession()->get('responseError')
        );

        $jsonResponse = $controller->bulkAction(Request::create(
            '/admin/service/bulk',
            'POST',
            ['action' => 'delete', 'ids' => [$unknownId]],
            server: ['HTTP_ACCEPT' => 'application/json'],
        ));

        $this->assertSame(404, $jsonResponse->getStatusCode());
        $payload = $jsonResponse->getData(true);
        $this->assertSame('error', $payload['status'] ?? null);
        $this->assertSame('Layanan terpilih tidak ditemukan.', $payload['message'] ?? null);
    }

    private function makeService(int $status = 1, ?string $name = null): int
    {
        $categoryId = (int) DB::table('service_category')->orderBy('id')->value('id');
        $apiId = (int) DB::table('api')->orderBy('id')->value('id');
        $this->assertGreaterThan(0, $categoryId, 'A service_category row must exist in fp_test_dev.');
        $this->assertGreaterThan(0, $apiId, 'An api row must exist in fp_test_dev.');

        $id = DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => $apiId,
            'api_service_id' => random_int(800000000, 899999999),
            'name' => $name ?? self::SERVICE_PREFIX.Str::random(8),
            'description' => 'Disposable service for bulk action test',
            'price' => 1000,
            'profit' => 100,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 100,
            'status' => $status,
            'api' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => $status,
            'type' => 'Default',
            'time' => 'New Service',
            'updated_at' => now()->toDateTimeString(),
        ]);

        $this->createdServiceIds[] = (int) $id;

        return (int) $id;
    }

    private function makeTestAdmin(): void
    {
        DB::table('admin')->insert([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Bulk Service Test',
            'level' => 'owner',
        ]);
    }

    private function cleanupAll(): void
    {
        if ($this->createdServiceIds !== []) {
            DB::table('service_log')
                ->whereIn('service_id', array_map('strval', $this->createdServiceIds))
                ->delete();
            DB::table('service')->whereIn('id', $this->createdServiceIds)->delete();
            $this->createdServiceIds = [];
        }

        $orphanServiceIds = DB::table('service')
            ->where(function ($query): void {
                $query->where('name', 'like', self::SERVICE_PREFIX.'%')
                    ->orWhere('name', 'like', self::EMOJI_SERVICE_PREFIX.'%');
            })
            ->pluck('id')
            ->all();

        if ($orphanServiceIds !== []) {
            DB::table('service_log')
                ->whereIn('service_id', array_map('strval', $orphanServiceIds))
                ->delete();
            DB::table('service')->whereIn('id', $orphanServiceIds)->delete();
        }

        DB::table('admin')->where('username', self::TEST_USERNAME)->delete();
    }
}
