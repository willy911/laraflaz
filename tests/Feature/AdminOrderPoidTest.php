<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\OrderController;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji POID (api_order_id) admin order pada index & show. WAJIB
 * DB_DATABASE=fp_test_dev — test hanya membaca baris order_list yang ada,
 * membuat admin disposable `zz_order_poid_admin`, dan selalu membersihkannya
 * di tearDown, termasuk saat test gagal.
 */
class AdminOrderPoidTest extends TestCase
{
    private const ADMIN_USERNAME = 'zz_order_poid_admin';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin order POID tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestAdmin();
        $this->makeTestAdmin();

        $admin = Admin::query()->where('username', self::ADMIN_USERNAME)->first();
        $this->assertNotNull($admin, 'Disposable admin must exist.');
        $this->actingAs($admin, 'admin');
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestAdmin();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_index_exposes_api_order_id_without_sensitive_fields(): void
    {
        $order = $this->findOrderWithPoid();
        if ($order === null) {
            $this->markTestSkipped('No order_list row with non-empty api_order_id and non-bot_fake_order target found in fp_test_dev.');
        }

        $request = Request::create('/admin/order', 'GET', ['search' => (string) $order->id], server: [
            'HTTP_X_INERTIA' => 'true',
        ]);

        $inertia = app(OrderController::class)->index($request);
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('admin/orders/Index', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $orders = $props['orders'] ?? null;
        $this->assertIsArray($orders);
        $rows = $orders['data'] ?? [];
        $this->assertIsArray($rows);

        $row = null;
        foreach ($rows as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === (int) $order->id) {
                $row = $candidate;
                break;
            }
        }

        $this->assertNotNull($row, 'Order row must be present in index props.');
        $this->assertArrayHasKey('api_order_id', $row);
        $this->assertSame((string) $order->api_order_id, $row['api_order_id']);

        foreach ([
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
        ] as $sensitive) {
            $this->assertArrayNotHasKey($sensitive, $row, "Index order prop must not expose {$sensitive}.");
        }
    }

    public function test_show_includes_api_order_id_in_json_and_inertia(): void
    {
        $order = $this->findOrderWithPoid();
        if ($order === null) {
            $this->markTestSkipped('No order_list row with non-empty api_order_id and non-bot_fake_order target found in fp_test_dev.');
        }

        $controller = app(OrderController::class);

        $jsonRequest = Request::create("/admin/order/{$order->id}", 'GET', server: [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $json = $controller->show($jsonRequest, $order->id);
        $this->assertInstanceOf(JsonResponse::class, $json);
        $jsonData = $json->getData(true);
        $this->assertArrayHasKey('api_order_id', $jsonData['order'] ?? []);
        $this->assertSame((string) $order->api_order_id, $jsonData['order']['api_order_id']);
        $this->assertArrayHasKey('api_log_order', $jsonData['order']);

        $inertiaRequest = Request::create("/admin/order/{$order->id}", 'GET', server: [
            'HTTP_X_INERTIA' => 'true',
        ]);
        $inertia = $controller->show($inertiaRequest, $order->id);
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($inertiaRequest)->getData(true);
        $this->assertSame('admin/orders/Show', $payload['component'] ?? null);
        $this->assertArrayHasKey('api_order_id', $payload['props']['order'] ?? []);
        $this->assertSame((string) $order->api_order_id, $payload['props']['order']['api_order_id']);
    }

    private function findOrderWithPoid(): ?object
    {
        $candidates = DB::table('order_list')
            ->whereNotNull('api_order_id')
            ->where('api_order_id', '!=', '')
            ->whereNotNull('target')
            ->where('target', '!=', '')
            ->where('target', '!=', 'bot_fake_order')
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'target', 'api_order_id', 'api_log_order']);

        foreach ($candidates as $candidate) {
            $poid = trim((string) $candidate->api_order_id);
            if ($poid !== '' && $poid !== '-') {
                return $candidate;
            }
        }

        return null;
    }

    private function makeTestAdmin(): void
    {
        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Order POID Test Admin',
            'level' => 'admin',
        ]);
    }

    private function cleanupTestAdmin(): void
    {
        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
