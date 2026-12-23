<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\LogBalanceUsage;
use App\Models\OrderList;
use App\Models\User;
use App\Services\Order\OrderRefundService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji S13: refund hanya lewat aksi admin eksplisit dan teraudit.
 *
 *  - updateStatus ke Error/Partial ditolak (status & saldo tidak berubah),
 *  - POST /admin/order/{id}/refund hanya untuk order sumber Error/Partial
 *    dan is_refund=0; Pending/Success/Canceled/Completed ditolak,
 *  - refund mengkredit saldo sekali, mengunci is_refund=1, mencatat ID
 *    admin di log 'refund order',
 *  - refund kedua ditolak tanpa kredit ganda,
 *  - non-owner ditolak,
 *  - Partial wajib remains valid dan dihitung proporsional,
 *  - service tetap menolak status non-Error/Partial dan menjaga deskripsi
 *    legacy saat dipanggil cron (adminId null).
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua fixture memakai prefix disposable
 * "zz_admin_refund_" dan dibersihkan di setUp/tearDown, termasuk saat gagal.
 */
class AdminOrderRefundTest extends TestCase
{
    private const PREFIX = 'zz_admin_refund_';

    private const OWNER_ERROR = 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.';

    private const OWNER_USERNAME = 'zz_admin_refund_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_admin_refund_plain';

    private Admin $owner;

    private Admin $plainAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin order refund tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->owner = $this->makeAdmin(self::OWNER_USERNAME, 'owner', 'OwnerPass123');
        $this->plainAdmin = $this->makeAdmin(self::PLAIN_ADMIN_USERNAME, 'admin', 'AdminPass123');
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

    public function test_update_status_rejects_error_and_partial_without_side_effects(): void
    {
        $user = $this->makeUser();
        $order = $this->makeOrder($user, ['status' => 'Pending']);

        $this->actingAs($this->owner, 'admin');

        foreach (['Error', 'Partial'] as $status) {
            $response = $this->post('/admin/order/'.$order->id.'/status', ['status' => $status]);

            $response->assertRedirect();
            $response->assertSessionHas(
                'responseError',
                'Status Error/Partial hanya dapat diubah melalui aksi Refund eksplisit.'
            );

            $order->refresh();
            $this->assertSame('Pending', $order->status);
            $this->assertSame(0, (int) $order->is_refund);
            $this->assertSame(0.0, (float) $order->total_refund);
            $this->assertSame(1000.0, (float) $user->fresh()->balance);
            $this->assertSame(
                0,
                LogBalanceUsage::query()->where('user_id', $user->id)->count(),
                'Tidak boleh ada log saldo saat updateStatus ditolak.'
            );
        }

        // Status lain tetap dapat diubah seperti sebelumnya.
        $response = $this->post('/admin/order/'.$order->id.'/status', ['status' => 'Processing']);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess', 'Data #'.$order->id.' berhasil diubah.');
        $this->assertSame('Processing', $order->fresh()->status);
    }

    public function test_owner_refund_credits_balance_once_with_admin_audit_log(): void
    {
        $user = $this->makeUser();
        $order = $this->makeOrder($user, [
            'status' => 'Error',
            'quantity' => 100,
            'price' => 5000,
            'profit' => 500,
        ]);

        $this->actingAs($this->owner, 'admin');

        $this->getJson('/admin/order/'.$order->id)
            ->assertOk()
            ->assertJsonPath('order.can_refund', true);

        $response = $this->post('/admin/order/'.$order->id.'/refund', ['status' => 'Error']);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess', 'Refund order #'.$order->id.' berhasil diproses.');

        $order->refresh();
        $this->assertSame('Error', $order->status);
        $this->assertSame(1, (int) $order->is_refund);
        $this->assertSame(0.0, (float) $order->price);
        $this->assertSame(0.0, (float) $order->profit);
        $this->assertSame(5000.0, (float) $order->total_refund);

        $user->refresh();
        $this->assertSame(6000.0, (float) $user->balance);

        $logs = LogBalanceUsage::query()
            ->where('user_id', $user->id)
            ->where('category', 'refund order')
            ->get();

        $this->assertCount(1, $logs);
        $this->assertSame('plus', $logs->first()->type);
        $this->assertSame(5000.0, (float) $logs->first()->amount);
        $this->assertSame(1000.0, (float) $logs->first()->beginning_balance);
        $this->assertSame(6000.0, (float) $logs->first()->last_balance);
        $this->assertSame(
            'Pengembalian dana pesanan #'.$order->id.' (refund manual admin #'.$this->owner->id.').',
            $logs->first()->description
        );

        $this->getJson('/admin/order/'.$order->id)
            ->assertOk()
            ->assertJsonPath('order.can_refund', false);

        // Refund kedua: ditolak, tanpa kredit/log ganda.
        $second = $this->post('/admin/order/'.$order->id.'/refund', ['status' => 'Error']);

        $second->assertRedirect();
        $second->assertSessionHas('responseError', 'Pesanan sudah direfund.');

        $this->assertSame(6000.0, (float) $user->fresh()->balance);
        $this->assertSame(5000.0, (float) $order->fresh()->total_refund);
        $this->assertSame(
            1,
            LogBalanceUsage::query()
                ->where('user_id', $user->id)
                ->where('category', 'refund order')
                ->count()
        );
    }

    public function test_owner_partial_refund_requires_valid_remains_and_is_proportional(): void
    {
        $user = $this->makeUser();
        $order = $this->makeOrder($user, [
            'status' => 'Error',
            'quantity' => 100,
            'price' => 5000,
            'profit' => 500,
            'remains' => 100,
        ]);

        $this->actingAs($this->owner, 'admin');

        foreach ([
            ['status' => 'Partial'],
            ['status' => 'Partial', 'remains' => 0],
            ['status' => 'Partial', 'remains' => 101],
        ] as $invalid) {
            $response = $this->post('/admin/order/'.$order->id.'/refund', $invalid);

            $response->assertSessionHasErrors('remains');

            $order->refresh();
            $this->assertSame('Error', $order->status);
            $this->assertSame(0, (int) $order->is_refund);
            $this->assertSame(1000.0, (float) $user->fresh()->balance);
            $this->assertSame(
                0,
                LogBalanceUsage::query()->where('user_id', $user->id)->count()
            );
        }

        $response = $this->post('/admin/order/'.$order->id.'/refund', [
            'status' => 'Partial',
            'remains' => 40,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess', 'Refund order #'.$order->id.' berhasil diproses.');

        $order->refresh();
        $this->assertSame('Partial', $order->status);
        $this->assertSame(40, (int) $order->remains);
        $this->assertSame(1, (int) $order->is_refund);
        // Refund price = 40/100 * 5000 = 2000; profit = 40/100 * 500 = 200.
        $this->assertSame(3000.0, (float) $order->price);
        $this->assertSame(300.0, (float) $order->profit);
        $this->assertSame(2000.0, (float) $order->total_refund);

        $user->refresh();
        $this->assertSame(3000.0, (float) $user->balance);

        $log = LogBalanceUsage::query()
            ->where('user_id', $user->id)
            ->where('category', 'refund order')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame(2000.0, (float) $log->amount);
        $this->assertStringContainsString('refund manual admin #'.$this->owner->id, (string) $log->description);
    }

    public function test_non_owner_cannot_trigger_refund(): void
    {
        $user = $this->makeUser();
        $order = $this->makeOrder($user, ['status' => 'Error']);

        $this->actingAs($this->plainAdmin, 'admin');

        $response = $this->post('/admin/order/'.$order->id.'/refund', ['status' => 'Error']);

        $response->assertRedirect('/admin');
        $response->assertSessionHas('responseError', self::OWNER_ERROR);

        $order->refresh();
        $this->assertSame('Error', $order->status);
        $this->assertSame(0, (int) $order->is_refund);
        $this->assertSame(5000.0, (float) $order->price);
        $this->assertSame(1000.0, (float) $user->fresh()->balance);
        $this->assertSame(0, LogBalanceUsage::query()->where('user_id', $user->id)->count());
    }

    public function test_service_rejects_non_refundable_status_and_keeps_legacy_description_without_admin(): void
    {
        $user = $this->makeUser();
        $service = app(OrderRefundService::class);

        $successOrder = $this->makeOrder($user, [
            'status' => 'Success',
            'quantity' => 100,
            'price' => 5000,
            'profit' => 500,
        ]);

        $this->assertFalse($service->refundOrder($successOrder));

        $successOrder->refresh();
        $this->assertSame(0, (int) $successOrder->is_refund);
        $this->assertSame(5000.0, (float) $successOrder->price);
        $this->assertSame(500.0, (float) $successOrder->profit);
        $this->assertSame(1000.0, (float) $user->fresh()->balance);
        $this->assertSame(0, LogBalanceUsage::query()->where('user_id', $user->id)->count());

        $errorOrder = $this->makeOrder($user, [
            'status' => 'Error',
            'quantity' => 100,
            'price' => 2000,
            'profit' => 200,
        ]);

        // Dipanggil tanpa adminId (jalur cron): deskripsi legacy dipertahankan.
        $this->assertTrue($service->refundOrder($errorOrder));

        $errorOrder->refresh();
        $this->assertSame(1, (int) $errorOrder->is_refund);
        $this->assertSame(0.0, (float) $errorOrder->price);
        $this->assertSame(0.0, (float) $errorOrder->profit);
        $this->assertSame(2000.0, (float) $errorOrder->total_refund);

        $user->refresh();
        $this->assertSame(3000.0, (float) $user->balance);

        $log = LogBalanceUsage::query()
            ->where('user_id', $user->id)
            ->where('category', 'refund order')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('Pengembalian dana pesanan #'.$errorOrder->id.'.', $log->description);
    }

    public function test_can_refund_true_only_for_error_and_partial_unrefunded(): void
    {
        $user = $this->makeUser();
        $this->actingAs($this->owner, 'admin');

        $statuses = [
            'Error' => true,
            'Partial' => true,
            'Pending' => false,
            'Success' => false,
            'Canceled' => false,
            'Completed' => false,
        ];

        foreach ($statuses as $status => $expected) {
            $order = $this->makeOrder($user, ['status' => $status]);

            $this->getJson('/admin/order/'.$order->id)
                ->assertOk()
                ->assertJsonPath('order.can_refund', $expected);
        }

        foreach (['Error', 'Partial', 'Pending'] as $status) {
            $order = $this->makeOrder($user, ['status' => $status, 'is_refund' => 1]);

            $this->getJson('/admin/order/'.$order->id)
                ->assertOk()
                ->assertJsonPath('order.can_refund', false);
        }
    }

    public function test_refund_endpoint_rejects_non_error_or_partial_source_without_credit(): void
    {
        $user = $this->makeUser();
        $this->actingAs($this->owner, 'admin');

        foreach (['Pending', 'Success', 'Canceled', 'Completed'] as $status) {
            $order = $this->makeOrder($user, [
                'status' => $status,
                'quantity' => 100,
                'price' => 5000,
                'profit' => 500,
                'total_refund' => 0,
            ]);

            $response = $this->post('/admin/order/'.$order->id.'/refund', ['status' => 'Error']);

            $response->assertRedirect();
            $response->assertSessionHas(
                'responseError',
                'Hanya pesanan berstatus Error atau Partial yang dapat direfund.'
            );

            $order->refresh();
            $this->assertSame($status, $order->status);
            $this->assertSame(0, (int) $order->is_refund);
            $this->assertSame(5000.0, (float) $order->price);
            $this->assertSame(500.0, (float) $order->profit);
            $this->assertSame(0.0, (float) $order->total_refund);
            $this->assertSame(1000.0, (float) $user->fresh()->balance);
            $this->assertSame(
                0,
                LogBalanceUsage::query()->where('user_id', $user->id)->count()
            );
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function makeAdmin(string $username, string $level, string $password): Admin
    {
        DB::table('admin')->insert([
            'username' => $username,
            'password' => Hash::make($password),
            'full_name' => 'ZZ Admin Refund '.ucfirst($level),
            'level' => $level,
        ]);

        return Admin::query()->where('username', $username)->firstOrFail();
    }

    private function makeUser(): User
    {
        $now = now()->toDateTimeString();
        $suffix = Str::random(8);

        $user = new User;
        $user->forceFill([
            'username' => self::PREFIX.'user_'.$suffix,
            'password' => Hash::make('refund-test-password'),
            'full_name' => 'Admin Refund Test',
            'email' => self::PREFIX.'user_'.$suffix.'@example.test',
            'balance' => 1000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000003',
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);
        $user->save();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(User $user, array $overrides = []): OrderList
    {
        $now = now()->toDateTimeString();
        $suffix = Str::random(8);

        $order = new OrderList;
        $order->forceFill(array_merge([
            'user_id' => $user->id,
            'service_id' => null,
            'service' => 'zz admin refund disposable',
            'target' => 'zz_admin_refund_target',
            'quantity' => 100,
            'price' => 5000,
            'profit' => 500,
            'status' => 'Pending',
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'total_refund' => 0,
            'remains' => 100,
            'api_id' => 0,
            'api_order_id' => self::PREFIX.'ord_'.$suffix,
            'ip_address' => '127.0.0.1',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
        $order->save();

        return $order;
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::PREFIX.'%')
            ->pluck('id');

        if ($userIds->isNotEmpty()) {
            $orderIds = DB::table('order_list')->whereIn('user_id', $userIds)->pluck('id');

            if ($orderIds->isNotEmpty()) {
                DB::table('refill_list')->whereIn('order_id', $orderIds)->delete();
            }

            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        DB::table('admin')
            ->whereIn('username', [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME])
            ->delete();
    }
}
