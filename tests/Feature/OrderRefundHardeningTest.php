<?php

namespace Tests\Feature;

use App\Console\Commands\Cron\CronSyncOrderStatusCommand;
use App\Models\LogBalanceUsage;
use App\Models\OrderList;
use App\Models\User;
use App\Services\Order\OrderRefundService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji hardening T11:
 *  - refund Partial tidak boleh negatif / melebihi quantity,
 *  - total_refund terisi sesuai nominal refund,
 *  - nullableInt menolak nilai negatif dari provider.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev. Seluruh fixture dan efek
 * samping dibungkus transaksi DB lalu di-ROLLBACK sehingga tidak ada data
 * yang menetap.
 */
class OrderRefundHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Order refund hardening tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_partial_negative_remains_refunds_zero(): void
    {
        $this->runInTransaction(function (): void {
            [$user, $order] = $this->makeRefundFixture([
                'status' => 'Partial',
                'quantity' => 100,
                'price' => 5000,
                'profit' => 500,
                'remains' => -10,
                'total_refund' => 0,
            ]);

            $result = $this->refundService()->refundOrder($order);

            $this->assertTrue($result);

            $order->refresh();
            $this->assertSame(1, (int) $order->is_refund);
            $this->assertSame(0.0, (float) $order->total_refund);
            $this->assertSame(5000.0, (float) $order->price, 'Refund negatif tidak boleh menambah price.');
            $this->assertSame(500.0, (float) $order->profit, 'Refund negatif tidak boleh menambah profit.');

            $user->refresh();
            $this->assertSame(1000.0, (float) $user->balance, 'Saldo tidak boleh berkurang.');
        });
    }

    public function test_partial_remains_above_quantity_is_clamped_to_quantity(): void
    {
        $this->runInTransaction(function (): void {
            [$user, $order] = $this->makeRefundFixture([
                'status' => 'Partial',
                'quantity' => 100,
                'price' => 5000,
                'profit' => 500,
                'remains' => 250,
                'total_refund' => 0,
            ]);

            $result = $this->refundService()->refundOrder($order);

            $this->assertTrue($result);

            $order->refresh();
            $this->assertSame(1, (int) $order->is_refund);
            // remains di-clamp ke quantity (100) => refund penuh proporsional.
            $this->assertSame(5000.0, (float) $order->total_refund);
            $this->assertSame(0.0, (float) $order->price);
            $this->assertSame(0.0, (float) $order->profit);

            $user->refresh();
            $this->assertSame(6000.0, (float) $user->balance);
        });
    }

    public function test_partial_normal_sets_total_refund_and_is_idempotent(): void
    {
        $this->runInTransaction(function (): void {
            [$user, $order] = $this->makeRefundFixture([
                'status' => 'Partial',
                'quantity' => 100,
                'price' => 5000,
                'profit' => 500,
                'remains' => 40,
                'total_refund' => 0,
            ]);

            $service = $this->refundService();

            $this->assertTrue($service->refundOrder($order));

            $order->refresh();
            // Refund price = 40/100 * 5000 = 2000; profit = 40/100 * 500 = 200.
            $this->assertSame(2000.0, (float) $order->total_refund);
            $this->assertSame(3000.0, (float) $order->price);
            $this->assertSame(300.0, (float) $order->profit);

            $user->refresh();
            $this->assertSame(3000.0, (float) $user->balance);

            // Panggilan kedua harus no-op (idempoten).
            $this->assertFalse($service->refundOrder($order));

            $order->refresh();
            $user->refresh();
            $this->assertSame(2000.0, (float) $order->total_refund);
            $this->assertSame(3000.0, (float) $order->price);
            $this->assertSame(3000.0, (float) $user->balance);

            $logs = LogBalanceUsage::query()
                ->where('user_id', $user->id)
                ->where('category', 'refund order')
                ->get();

            $this->assertCount(1, $logs);
            $this->assertSame(2000.0, (float) $logs->first()->amount);
        });
    }

    public function test_total_refund_accumulates_previous_positive_value(): void
    {
        $this->runInTransaction(function (): void {
            [, $order] = $this->makeRefundFixture([
                'status' => 'Partial',
                'quantity' => 100,
                'price' => 5000,
                'profit' => 500,
                'remains' => 40,
                'total_refund' => 250,
            ]);

            $this->assertTrue($this->refundService()->refundOrder($order));

            $order->refresh();
            $this->assertSame(2250.0, (float) $order->total_refund);
        });
    }

    public function test_nullable_int_rejects_negative_provider_values(): void
    {
        $command = $this->app->make(CronSyncOrderStatusCommand::class);
        $method = new \ReflectionMethod(CronSyncOrderStatusCommand::class, 'nullableInt');
        $method->setAccessible(true);

        $cases = [
            'negative string' => ['-5', null],
            'negative integer' => [-7, null],
            'negative float' => [-1.5, null],
            'negative thousands' => ['-12,345.67', null],
            'positive string' => ['150', 150],
            'zero integer' => [0, 0],
        ];

        foreach ($cases as $label => [$input, $expected]) {
            $this->assertSame(
                $expected,
                $method->invoke($command, $input),
                'Kasus '.$label.' tidak sesuai.'
            );
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function runInTransaction(callable $callback): void
    {
        DB::beginTransaction();

        try {
            $callback();
        } finally {
            DB::rollBack();
        }
    }

    private function refundService(): OrderRefundService
    {
        return $this->app->make(OrderRefundService::class);
    }

    /**
     * Membuat user + order disposable di dalam transaksi aktif.
     *
     * @param  array<string, mixed>  $orderOverrides
     * @return array{0: User, 1: OrderList}
     */
    private function makeRefundFixture(array $orderOverrides = []): array
    {
        $now = now()->toDateTimeString();
        $suffix = Str::random(8);

        $user = new User;
        $user->forceFill([
            'username' => 'zz_refund_hardening_'.$suffix,
            'password' => Hash::make('refund-test-password'),
            'full_name' => 'Refund Hardening Test',
            'email' => 'zz_refund_hardening_'.$suffix.'@example.test',
            'balance' => 1000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000002',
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

        $order = new OrderList;
        $order->forceFill(array_merge([
            'user_id' => $user->id,
            'service_id' => null,
            'service' => 'zz refund hardening disposable',
            'target' => 'zz_refund_target',
            'quantity' => 100,
            'price' => 0,
            'profit' => 0,
            'status' => 'Partial',
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'total_refund' => 0,
            'api_id' => 0,
            'api_order_id' => 'zz-refund-'.$suffix,
            'ip_address' => '127.0.0.1',
            'created_at' => $now,
            'updated_at' => $now,
        ], $orderOverrides));
        $order->save();

        return [$user, $order];
    }
}
