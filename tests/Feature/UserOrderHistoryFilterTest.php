<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use Throwable;

/**
 * Uji filter inline + live search di halaman riwayat order user
 * (/order/history): query `search` (ID order, target, atau nama layanan)
 * dan `status` dari user login, plus props `filters.search` ke React.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — tidak pernah menulis
 * ke database lain. Data disposable berprefix `zz_ohfilter_test` (user dan
 * order_list) dibuat di setUp dan dibersihkan total di tearDown
 * (terverifikasi 0 sisa).
 */
class UserOrderHistoryFilterTest extends TestCase
{
    private const PREFIX = 'zz_ohfilter_test';

    private ?User $testUser = null;

    private ?User $otherUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Order history filter tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'order_list'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Order history filter tests require the fp_test_dev '.$table.' table.');
            }
        }

        $this->cleanupTestData();
        $this->testUser = $this->makeTestUser('main');
        $this->otherUser = $this->makeTestUser('other');
    }

    protected function tearDown(): void
    {
        $remainingUsers = null;
        $remainingOrders = null;

        try {
            $this->cleanupTestData();

            if (env('DB_DATABASE') === 'fp_test_dev') {
                try {
                    $remainingUsers = DB::table('user')
                        ->where('username', 'like', self::PREFIX.'%')
                        ->count();
                    $remainingOrders = DB::table('order_list')
                        ->where('service', 'like', self::PREFIX.'%')
                        ->count();
                } catch (Throwable) {
                    $remainingUsers = null;
                    $remainingOrders = null;
                }
            }
        } finally {
            $this->testUser = null;
            $this->otherUser = null;

            if ($remainingUsers !== null) {
                $this->assertSame(0, $remainingUsers, 'Cleanup must leave zero zz_ohfilter_test users.');
            }

            if ($remainingOrders !== null) {
                $this->assertSame(0, $remainingOrders, 'Cleanup must leave zero zz_ohfilter_test orders.');
            }

            parent::tearDown();
        }
    }

    public function test_search_by_order_id_returns_own_order_and_not_other_users_order(): void
    {
        $token = Str::lower(Str::random(10));
        $ownOrderId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_target_'.$token,
            'service' => self::PREFIX.' service '.$token,
        ]);
        $otherOrderId = $this->createOrderRow($this->otherUser, [
            'target' => self::PREFIX.'_other_target_'.$token,
            'service' => self::PREFIX.' other service '.$token,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->get('/order/history?search='.urlencode((string) $ownOrderId))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('user/order/history')
                ->where('filters.status', '')
                ->where('filters.search', (string) $ownOrderId)
                ->where('orders.data', function ($data) use ($ownOrderId, $otherOrderId): bool {
                    $ids = collect($data)->pluck('id')->map(fn ($id): int => (int) $id)->all();

                    $this->assertContains($ownOrderId, $ids);
                    $this->assertNotContains($otherOrderId, $ids);
                    $this->assertSame([$ownOrderId], array_values(array_unique($ids)));

                    return true;
                }));

        // Mencari ID order milik user lain tidak boleh membocorkan order itu.
        $this->actingAs($this->testUser, 'web')
            ->get('/order/history?search='.urlencode((string) $otherOrderId))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('user/order/history')
                ->where('filters.search', (string) $otherOrderId)
                ->where('orders.data', function ($data) use ($ownOrderId, $otherOrderId): bool {
                    $ids = collect($data)->pluck('id')->map(fn ($id): int => (int) $id)->all();

                    $this->assertNotContains($otherOrderId, $ids);
                    $this->assertSame([], array_values(array_diff($ids, [$ownOrderId])));

                    return true;
                }));
    }

    public function test_search_matches_target_and_service_name(): void
    {
        $token = Str::lower(Str::random(10));
        $targetOrderId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_target_'.$token,
            'service' => self::PREFIX.' plain service alpha',
        ]);
        $serviceOrderId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_plain_target_beta',
            'service' => self::PREFIX.' service '.$token.' premium',
        ]);
        $unrelatedOrderId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_unrelated_gamma',
            'service' => self::PREFIX.' unrelated service delta',
        ]);

        $this->actingAs($this->testUser, 'web')
            ->get('/order/history?search='.urlencode($token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('user/order/history')
                ->where('filters.search', $token)
                ->where('filters.status', '')
                ->where('orders.data', function ($data) use ($targetOrderId, $serviceOrderId, $unrelatedOrderId): bool {
                    $ids = collect($data)->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
                    $expected = [$targetOrderId, $serviceOrderId];
                    sort($expected);

                    $this->assertSame($expected, $ids);
                    $this->assertNotContains($unrelatedOrderId, $ids);

                    return true;
                }));
    }

    public function test_search_and_status_combined_filter_and_filters_payload(): void
    {
        $token = Str::lower(Str::random(10));
        $pendingId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_target_'.$token,
            'service' => self::PREFIX.' pending service '.$token,
            'status' => 'Pending',
        ]);
        $successId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_target_other_'.$token,
            'service' => self::PREFIX.' success service '.$token,
            'status' => 'Success',
        ]);
        $otherPendingId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_unrelated_target',
            'service' => self::PREFIX.' unrelated service',
            'status' => 'Pending',
        ]);

        $this->actingAs($this->testUser, 'web')
            ->get('/order/history?search='.urlencode($token).'&status='.urlencode('Pending'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('user/order/history')
                ->where('filters.search', $token)
                ->where('filters.status', 'Pending')
                ->where('orders.data', function ($data) use ($pendingId, $successId, $otherPendingId): bool {
                    $ids = collect($data)->pluck('id')->map(fn ($id): int => (int) $id)->all();

                    $this->assertSame([$pendingId], $ids);
                    $this->assertNotContains($successId, $ids);
                    $this->assertNotContains($otherPendingId, $ids);

                    return true;
                }));
    }

    public function test_percent_search_is_escaped_and_does_not_match_all_orders(): void
    {
        $token = Str::lower(Str::random(10));
        $firstId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_target_'.$token,
            'service' => self::PREFIX.' service '.$token,
        ]);
        $secondId = $this->createOrderRow($this->testUser, [
            'target' => self::PREFIX.'_target_second_'.$token,
            'service' => self::PREFIX.' service second '.$token,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->get('/order/history?search='.urlencode('%'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('user/order/history')
                ->where('filters.search', '%')
                ->where('filters.status', '')
                ->where('orders.data', function ($data) use ($firstId, $secondId): bool {
                    $ids = collect($data)->pluck('id')->map(fn ($id): int => (int) $id)->all();

                    $this->assertSame([], $ids);
                    $this->assertNotContains($firstId, $ids);
                    $this->assertNotContains($secondId, $ids);

                    return true;
                }));
    }

    private function createOrderRow(User $user, array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $user->id,
            'service_id' => 0,
            'service' => self::PREFIX.' service',
            'target' => self::PREFIX.'_target_'.Str::lower(Str::random(8)),
            'quantity' => 1,
            'price' => 0,
            'profit' => 0,
            'status' => 'Pending',
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'total_refund' => 0,
            'api_id' => 0,
            'api_order_id' => self::PREFIX.'-'.Str::lower(Str::random(8)),
            'ip_address' => '127.0.0.1',
            'next_refill' => null,
            'next_cancel' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function makeTestUser(string $suffix): User
    {
        $now = now()->toDateTimeString();
        $username = self::PREFIX.'_'.$suffix.'_'.Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('user-order-history-filter-test-password'),
            'full_name' => 'User Order History Filter Test',
            'email' => $username.'@example.test',
            'balance' => 1000000000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'whatsapp_number' => '081200000004',
            'pin' => 0,
            'is_verif' => 0,
            'is_read_popup' => 0,
            'whitelist_ip' => '',
            'mode' => 'false',
            'layout' => 'preset-10',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $user->save();

        return $user;
    }

    private function cleanupTestData(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::PREFIX.'%')
            ->pluck('id');

        if ($userIds->isNotEmpty()) {
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        DB::table('order_list')
            ->where('service', 'like', self::PREFIX.'%')
            ->delete();
    }
}
