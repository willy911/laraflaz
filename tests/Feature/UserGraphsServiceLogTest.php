<?php

namespace Tests\Feature;

use App\Http\Controllers\Guest\ServiceLogController;
use App\Http\Controllers\User\GraphController;
use App\Http\Controllers\User\RefillHistoryController;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji porting grafik order/deposit + riwayat refill + log layanan
 * (CI `Order::graph`, `Deposit::graph`, `Order::refill_history`,
 * `Page::service_log`) lewat controller langsung (route diwiring mandor).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — test membuat dua user
 * disposable (`zz_ugsl_test_a`/`zz_ugsl_test_b`) beserta order, deposit,
 * refill, dan satu baris service_log, lalu membersihkan semuanya di
 * tearDown termasuk bila test gagal.
 */
class UserGraphsServiceLogTest extends TestCase
{
    private const USERNAME_A = 'zz_ugsl_test_a';

    private const USERNAME_B = 'zz_ugsl_test_b';

    private const LOG_NAME = 'ZZ UGSL Log Service';

    /** Kunci baris service_log yang boleh sampai ke props publik. */
    private const SERVICE_LOG_KEYS = [
        'id',
        'service_id',
        'name',
        'type',
        'update_type',
        'note',
        'updated_at',
        'service_available',
    ];

    private ?User $userA = null;

    private ?User $userB = null;

    /** @var array<string, int> */
    private array $ids = [];

    private string $day1 = '';

    private string $day2 = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('User graphs/service log tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableRows();

        $this->day1 = now()->subDays(2)->toDateString();
        $this->day2 = now()->subDay()->toDateString();

        $this->userA = $this->makeTestUser(self::USERNAME_A, 'UGSL Test A');
        $this->userB = $this->makeTestUser(self::USERNAME_B, 'UGSL Test B');

        $now1 = $this->day1.' 10:15:00';
        $now2 = $this->day2.' 11:15:00';

        // Order milik A: 2 pada hari-2 (Success + Pending), 1 pada hari-1.
        $this->ids['order_a1'] = $this->insertOrder($this->userA->id, 'Success', 1000.0, $now1);
        $this->ids['order_a2'] = $this->insertOrder($this->userA->id, 'Pending', 2000.0, $now1);
        $this->ids['order_a3'] = $this->insertOrder($this->userA->id, 'Success', 3000.0, $now2);
        // Order milik B pada hari yang sama (tidak boleh ikut terhitung).
        $this->ids['order_b1'] = $this->insertOrder($this->userB->id, 'Success', 999999.0, $now1);

        // Deposit milik A dan B.
        $methodId = (int) (DB::table('deposit_method')->value('id') ?? 0);
        $this->insertDeposit($this->userA->id, $methodId, 'Success', 5000.0, $now1, 'ZZUGSL-A-SUCCESS');
        $this->insertDeposit($this->userA->id, $methodId, 'Canceled', 7000.0, $now2, 'ZZUGSL-A-CANCELED');
        $this->insertDeposit($this->userB->id, $methodId, 'Success', 888888.0, $now1, 'ZZUGSL-B-SUCCESS');

        // Refill milik A (ke order A) dan milik B (ke order B).
        $this->ids['refill_a'] = $this->insertRefill(
            $this->userA->id,
            $this->ids['order_a1'],
            'https://example.test/zz-ugsl-target-a',
            $now1
        );
        $this->insertRefill(
            $this->userB->id,
            $this->ids['order_b1'],
            'https://example.test/zz-ugsl-target-b',
            $now1
        );
    }

    protected function tearDown(): void
    {
        try {
            Auth::logout();
        } catch (\Throwable) {
            // Best-effort: jangan tutupi hasil test bila sesi bermasalah.
        }

        try {
            $this->cleanupDisposableRows();
        } catch (\Throwable) {
            // Cleanup best-effort di tearDown; kegagalan dibuktikan test lain.
        } finally {
            $this->userA = null;
            $this->userB = null;
            $this->ids = [];
            parent::tearDown();
        }
    }

    public function test_order_graph_returns_only_own_daily_series_and_widget(): void
    {
        $this->actingAs($this->userA);

        $response = app(GraphController::class)->orderGraph(
            $this->userRequest('/order/graph', [
                'start_date' => $this->day1,
                'end_date' => $this->day2,
            ])
        );

        $this->assertSame(200, $response->getStatusCode());

        $data = $response->getData(true);

        $this->assertSame($this->day1, $data['start_date']);
        $this->assertSame($this->day2, $data['end_date']);

        // Seri per hari: 2 pesanan milik A di hari-2, 1 di hari-1.
        // Pesanan B (999999) pada hari yang sama tidak boleh terhitung.
        $this->assertSame(
            [
                ['date' => $this->day1, 'count' => 2],
                ['date' => $this->day2, 'count' => 1],
            ],
            array_map(
                fn (array $point): array => ['date' => $point['date'], 'count' => $point['count']],
                $data['chart']
            )
        );
        $this->assertSame(3, array_sum(array_column($data['chart'], 'count')));
        $this->assertMatchesRegularExpression('/^\d{2} [A-Za-z]+$/', $data['chart'][0]['label']);

        // Widget CI: Success 1000+3000, Pending 2000, lain nol.
        $this->assertSame(4000.0, (float) $data['widget']['success']['rupiah']);
        $this->assertSame(2, $data['widget']['success']['total']);
        $this->assertSame(2000.0, (float) $data['widget']['pending']['rupiah']);
        $this->assertSame(1, $data['widget']['pending']['total']);
        $this->assertSame(0, $data['widget']['processing']['total']);
        $this->assertSame(0, $data['widget']['error']['total']);
        $this->assertSame(0, $data['widget']['partial']['total']);

        $this->assertSame('Jumlah Pesanan', $data['series']['name']);
        $this->assertSame([2, 1], $data['series']['data']);
        $this->assertSame(array_column($data['chart'], 'label'), $data['series']['categories']);

        // Tanpa param: rentang default CI = awal bulan berjalan s.d. hari ini.
        $default = app(GraphController::class)->orderGraph(
            $this->userRequest('/order/graph')
        )->getData(true);

        $this->assertSame(now()->startOfMonth()->toDateString(), $default['start_date']);
        $this->assertSame(now()->toDateString(), $default['end_date']);
        $this->assertCount((int) now()->day, $default['chart']);

        $expectedDefaultTotal = DB::table('order_list')
            ->where('user_id', $this->userA->id)
            ->where('created_at', '>=', now()->startOfMonth()->toDateString().' 00:00:00')
            ->where('created_at', '<', now()->addDay()->toDateString().' 00:00:00')
            ->count();
        $this->assertSame(
            $expectedDefaultTotal,
            array_sum(array_column($default['chart'], 'count'))
        );
    }

    public function test_deposit_graph_returns_only_own_daily_series_and_widget(): void
    {
        $this->actingAs($this->userA);

        $response = app(GraphController::class)->depositGraph(
            $this->userRequest('/deposit/graph', [
                'start_date' => $this->day1,
                'end_date' => $this->day2,
            ])
        );

        $this->assertSame(200, $response->getStatusCode());

        $data = $response->getData(true);

        $this->assertSame($this->day1, $data['start_date']);
        $this->assertSame($this->day2, $data['end_date']);

        // 1 deposit milik A per hari; deposit B 888888 tidak boleh ikut.
        $this->assertSame(
            [
                ['date' => $this->day1, 'count' => 1],
                ['date' => $this->day2, 'count' => 1],
            ],
            array_map(
                fn (array $point): array => ['date' => $point['date'], 'count' => $point['count']],
                $data['chart']
            )
        );
        $this->assertSame(2, array_sum(array_column($data['chart'], 'count')));

        // Widget CI memakai SUM(amount).
        $this->assertSame(5000.0, (float) $data['widget']['success']['rupiah']);
        $this->assertSame(1, $data['widget']['success']['total']);
        $this->assertSame(7000.0, (float) $data['widget']['canceled']['rupiah']);
        $this->assertSame(1, $data['widget']['canceled']['total']);

        $this->assertSame('Jumlah Deposit', $data['series']['name']);
        $this->assertSame([1, 1], $data['series']['data']);
    }

    public function test_refill_history_lists_only_own_refills(): void
    {
        $this->actingAs($this->userA);

        [$component, $props] = $this->inertia(
            app(RefillHistoryController::class)->index($this->userRequest('/order/refill-history'))
        );

        $this->assertSame('user/order/refill-history', $component);

        $refills = $props['refills'] ?? [];
        $this->assertSame(1, $refills['total'] ?? null, 'Hanya refill milik A yang boleh tampil.');
        $this->assertCount(1, $refills['data']);

        $row = $refills['data'][0];
        $this->assertSame($this->ids['refill_a'], $row['refill_id']);
        $this->assertSame($this->ids['order_a1'], $row['order_id']);
        $this->assertSame('https://example.test/zz-ugsl-target-a', $row['target']);
        $this->assertSame('ZZ UGSL Service', $row['service']);
        $this->assertSame('Pending', $row['status']);

        // Tidak ada target B maupun field provider/internal di props.
        $encoded = json_encode($props);
        $this->assertStringNotContainsString('zz-ugsl-target-b', $encoded);
        $this->assertStringNotContainsString('"api_id"', $encoded);
        $this->assertStringNotContainsString('"api_log_refill"', $encoded);
        $this->assertStringNotContainsString('"api_refill_id"', $encoded);
        $this->assertStringNotContainsString('"user_id"', $encoded);

        // Status valid CI menyaring dengan benar.
        [, $pendingProps] = $this->inertia(
            app(RefillHistoryController::class)->index(
                $this->userRequest('/order/refill-history', ['status' => 'pending'])
            )
        );
        $this->assertSame(1, $pendingProps['refills']['total']);

        [, $successProps] = $this->inertia(
            app(RefillHistoryController::class)->index(
                $this->userRequest('/order/refill-history', ['status' => 'success'])
            )
        );
        $this->assertSame(0, $successProps['refills']['total']);
        $this->assertSame([], $successProps['refills']['data']);

        // Pencarian target sendiri ketemu; target B tidak.
        [, $hitProps] = $this->inertia(
            app(RefillHistoryController::class)->index(
                $this->userRequest('/order/refill-history', ['search' => 'zz-ugsl-target-a'])
            )
        );
        $this->assertSame(1, $hitProps['refills']['total']);

        [, $missProps] = $this->inertia(
            app(RefillHistoryController::class)->index(
                $this->userRequest('/order/refill-history', ['search' => 'zz-ugsl-target-b'])
            )
        );
        $this->assertSame(0, $missProps['refills']['total']);
    }

    public function test_service_log_is_open_to_guests_and_only_safe_keys(): void
    {
        // Tanpa actingAs: guest harus bisa membuka (kontrak unit ini).
        $this->assertNull(Auth::user());

        $logId = (int) DB::table('service_log')->insertGetId([
            'service_id' => '999999',
            'name' => self::LOG_NAME,
            'type' => 'PRICE INCREASE',
            'note' => 'ZZ UGSL note',
            'update_type' => 'PRICE INCREASE',
            'updated_at' => now()->toDateTimeString(),
        ]);
        $this->ids['service_log'] = $logId;

        [$component, $props] = $this->inertia(
            app(ServiceLogController::class)->index(
                Request::create('/page/service-log', 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true'])
            )
        );

        $this->assertSame('guest/ServiceLog', $component);
        $this->assertArrayHasKey('logs', $props);
        $this->assertSame('20', $props['filters']['rows'] ?? null, 'Default baris CI service-log adalah 20.');

        $rows = $props['logs']['data'] ?? [];
        $this->assertIsArray($rows);
        $this->assertNotEmpty($rows);

        // Baris terbaru (id DESC) adalah baris disposable yang baru dibuat.
        $this->assertSame($logId, $rows[0]['id']);
        $this->assertSame(self::LOG_NAME, $rows[0]['name']);
        $this->assertSame('PRICE INCREASE', $rows[0]['update_type']);
        $this->assertTrue($rows[0]['service_available']);

        foreach ($rows as $row) {
            $extra = array_diff(array_keys($row), self::SERVICE_LOG_KEYS);
            $this->assertSame([], array_values($extra), 'Baris service-log memuat kunci di luar whitelist.');
        }

        $encoded = json_encode($rows);
        foreach (['"user_id"', '"target"', '"profit"', '"api_id"', '"username"', '"full_name"'] as $needle) {
            $this->assertStringNotContainsString($needle, $encoded);
        }

        // Filter tipe CI menyaring ke update_type yang diminta.
        [, $filtered] = $this->inertia(
            app(ServiceLogController::class)->index(
                Request::create(
                    '/page/service-log',
                    'GET',
                    ['type' => 'PRICE INCREASE'],
                    [],
                    [],
                    ['HTTP_X_INERTIA' => 'true']
                )
            )
        );

        $this->assertSame('PRICE INCREASE', $filtered['filters']['type']);
        $this->assertNotEmpty($filtered['logs']['data']);
        foreach ($filtered['logs']['data'] as $row) {
            $this->assertSame('PRICE INCREASE', $row['update_type']);
        }
    }

    public function test_service_log_accepts_refill_enabled_filter(): void
    {
        $logId = (int) DB::table('service_log')->insertGetId([
            'service_id' => '999999',
            'name' => self::LOG_NAME,
            'type' => 'REFILL AKTIF',
            'note' => 'Dari 0 menjadi 1',
            'update_type' => 'REFILL ENABLED',
            'updated_at' => now()->toDateTimeString(),
        ]);
        $this->ids['service_log'] = $logId;

        [$component, $props] = $this->inertia(
            app(ServiceLogController::class)->index(
                Request::create(
                    '/page/service-log',
                    'GET',
                    ['type' => 'REFILL ENABLED'],
                    [],
                    [],
                    ['HTTP_X_INERTIA' => 'true']
                )
            )
        );

        $this->assertSame('guest/ServiceLog', $component);
        $this->assertSame('REFILL ENABLED', $props['filters']['type']);

        $options = collect($props['typeOptions'] ?? [])->pluck('label', 'value');
        $this->assertSame('Refill Diaktifkan', $options['REFILL ENABLED'] ?? null);
        foreach (['REFILL ENABLED', 'REFILL DISABLED', 'CANCEL ENABLED', 'CANCEL DISABLED'] as $value) {
            $this->assertTrue($options->has($value), 'Opsi filter '.$value.' harus tersedia.');
        }

        $rows = $props['logs']['data'] ?? [];
        $this->assertNotEmpty($rows);
        $this->assertContains($logId, array_column($rows, 'id'));
        foreach ($rows as $row) {
            $this->assertSame('REFILL ENABLED', $row['update_type']);
        }
    }

    /**
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    private function inertia(InertiaResponse $result): array
    {
        $request = Request::create('/user-graphs-service-log-test', 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true']);

        $payload = $result->toResponse($request)->getData(true);

        return [$payload['component'] ?? null, $payload['props'] ?? []];
    }

    /**
     * Request dengan user test ter-resolve eksplisit (deterministik,
     * sejalan dengan actingAs di test).
     *
     * @param  array<string, mixed>  $query
     */
    private function userRequest(string $uri, array $query = []): Request
    {
        $user = $this->userA;

        $request = Request::create($uri, 'GET', $query, [], [], ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function insertOrder(int $userId, string $status, float $price, string $createdAt): int
    {
        return (int) DB::table('order_list')->insertGetId([
            'user_id' => $userId,
            'service_id' => null,
            'service' => 'ZZ UGSL Service',
            'target' => 'https://example.test/zz-ugsl-target',
            'quantity' => 100,
            'price' => $price,
            'profit' => 0.0,
            'status' => $status,
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0.0,
            'api_id' => 0,
            'next_refill' => Carbon::parse($createdAt)->addDays(30)->toDateTimeString(),
            'next_cancel' => Carbon::parse($createdAt)->addDays(30)->toDateTimeString(),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function insertDeposit(
        int $userId,
        int $methodId,
        string $status,
        float $amount,
        string $createdAt,
        string $reference
    ): int {
        return (int) DB::table('deposit')->insertGetId([
            'user_id' => $userId,
            'deposit_method_id' => $methodId,
            'amount' => $amount,
            'balance' => $amount,
            'status' => $status,
            'reference' => $reference,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function insertRefill(int $userId, int $orderId, string $target, string $createdAt): int
    {
        return (int) DB::table('refill_list')->insertGetId([
            'api_id' => 0,
            'user_id' => $userId,
            'order_id' => $orderId,
            'service' => 'ZZ UGSL Service',
            'target' => $target,
            'status' => 'Pending',
            'api_refill_id' => '0',
            'api_log_refill' => '0',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function makeTestUser(string $username, string $fullName): User
    {
        $now = now()->toDateTimeString();

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('ugsl-test-password'),
            'full_name' => $fullName,
            'email' => $username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000000',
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

    private function cleanupDisposableRows(): void
    {
        $userIds = DB::table('user')
            ->whereIn('username', [self::USERNAME_A, self::USERNAME_B])
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        DB::table('service_log')->where('name', self::LOG_NAME)->delete();

        if (! empty($this->ids['service_log'])) {
            DB::table('service_log')->where('id', $this->ids['service_log'])->delete();
        }
    }
}
