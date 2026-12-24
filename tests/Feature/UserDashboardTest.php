<?php

namespace Tests\Feature;

use App\Http\Controllers\User\DashboardController;
use App\Models\User;
use App\Support\UsernameMask;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji DashboardController@index pengguna langsung (route /dashboard
 * diwiring mandor). WAJIB DB_DATABASE=fp_test_dev pada proses — test
 * SKIP bila bukan, dan mengassert DATABASE() terpilih fp_test_dev.
 *
 * Data disposable: user `zz_dash_test` (saldo 123456) dengan 2 order
 * (10000 + 2500) dan 3 deposit (Success 50000, Success 25000, Pending
 * 999999 yang tidak boleh ikut widgetDeposit). Semua baris disposable
 * dibersihkan di setUp/tearDown (order, deposit, lalu user).
 */
class UserDashboardTest extends TestCase
{
    private const TEST_USERNAME = 'zz_dash_test';

    private const TEST_BALANCE = 123456.0;

    private const ORDER_TOTAL = 12500.0;

    private const DEPOSIT_SUCCESS_TOTAL = 75000.0;

    private ?User $testUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('User dashboard tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestData();
        $this->makeTestData();
    }

    protected function tearDown(): void
    {
        try {
            if (env('DB_DATABASE') === 'fp_test_dev') {
                $this->cleanupTestData();
            }
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            $this->testUser = null;
            parent::tearDown();
        }
    }

    public function test_profile_and_widgets_match_disposable_user_data(): void
    {
        $props = $this->dashboardProps();

        $this->assertNotNull($this->testUser);
        $this->assertSame($this->testUser->username, $props['profile']['username'] ?? null);
        $this->assertEqualsWithDelta(self::TEST_BALANCE, (float) ($props['profile']['balance'] ?? -1), 0.0001);
        $this->assertSame(
            (float) DB::table('user')->where('id', $this->testUser->id)->value('balance'),
            (float) $props['profile']['balance']
        );

        // (a) widgetOrder persis SUM(price)/COUNT(id) order milik user test.
        $expectedOrder = DB::table('order_list')
            ->where('user_id', $this->testUser->id)
            ->selectRaw('COALESCE(SUM(price), 0) AS rupiah, COUNT(id) AS total')
            ->first();
        $this->assertEqualsWithDelta((float) $expectedOrder->rupiah, (float) $props['widgetOrder']['rupiah'], 0.0001);
        $this->assertSame((int) $expectedOrder->total, (int) $props['widgetOrder']['total']);
        $this->assertEqualsWithDelta(self::ORDER_TOTAL, (float) $props['widgetOrder']['rupiah'], 0.0001);
        $this->assertSame(2, (int) $props['widgetOrder']['total']);

        // (b) widgetDeposit hanya deposit Success milik user test.
        $expectedDeposit = DB::table('deposit')
            ->where('user_id', $this->testUser->id)
            ->where('status', 'Success')
            ->selectRaw('COALESCE(SUM(amount), 0) AS rupiah, COUNT(id) AS total')
            ->first();
        $this->assertEqualsWithDelta((float) $expectedDeposit->rupiah, (float) $props['widgetDeposit']['rupiah'], 0.0001);
        $this->assertSame((int) $expectedDeposit->total, (int) $props['widgetDeposit']['total']);
        $this->assertEqualsWithDelta(self::DEPOSIT_SUCCESS_TOTAL, (float) $props['widgetDeposit']['rupiah'], 0.0001);
        $this->assertSame(2, (int) $props['widgetDeposit']['total']);
    }

    public function test_recommended_are_active_and_sorted_and_top_structure(): void
    {
        $props = $this->dashboardProps();

        // (c) recomended: semua service aktif dan terurut nama ASC (limit 50).
        $this->assertArrayHasKey('recomended', $props);
        $this->assertLessThanOrEqual(50, count($props['recomended']));
        foreach ($props['recomended'] as $item) {
            $this->assertArrayHasKey('service_id', $item);
            $this->assertArrayHasKey('name', $item);
            $this->assertSame($item['service_id'], $item['id'] ?? null);
            $this->assertArrayHasKey('price', $item);
            $this->assertArrayHasKey('type', $item);
            $this->assertArrayHasKey('is_refill', $item);
            $this->assertArrayHasKey('is_cancel', $item);
            $this->assertIsNumeric($item['price']);
            $this->assertIsString($item['type']);
            $this->assertArrayHasKey('average_time', $item);
            $this->assertIsString($item['average_time']);
            $this->assertIsBool($item['is_refill']);
            $this->assertIsBool($item['is_cancel']);
            $this->assertSame(
                1,
                (int) DB::table('service')->where('id', $item['service_id'])->value('status'),
                'Recomended service must be active (status=1).'
            );
        }

        $expectedNames = DB::table('service_recommended')
            ->join('service', 'service.id', '=', 'service_recommended.service_id')
            ->where('service.status', 1)
            ->orderBy('service.name')
            ->limit(50)
            ->pluck('service.name')
            ->all();
        $this->assertSame(
            $expectedNames,
            array_map(static fn (array $item): string => (string) $item['name'], $props['recomended'])
        );

        // top: struktur id/name/total/rupiah dan batas 10.
        $this->assertArrayHasKey('top', $props);
        $this->assertLessThanOrEqual(10, count($props['top']));
        foreach ($props['top'] as $item) {
            $this->assertArrayHasKey('id', $item);
            $this->assertArrayHasKey('name', $item);
            $this->assertArrayHasKey('total', $item);
            $this->assertArrayHasKey('rupiah', $item);
            $this->assertArrayHasKey('price', $item);
            $this->assertArrayHasKey('type', $item);
            $this->assertArrayHasKey('is_refill', $item);
            $this->assertArrayHasKey('is_cancel', $item);
            $this->assertIsNumeric($item['total']);
            $this->assertIsNumeric($item['rupiah']);
            $this->assertIsNumeric($item['price']);
            $this->assertIsString($item['type']);
            $this->assertArrayHasKey('average_time', $item);
            $this->assertIsString($item['average_time']);
            $this->assertIsBool($item['is_refill']);
            $this->assertIsBool($item['is_cancel']);
        }
    }

    public function test_recomended_and_top_average_time_prefer_stats_cache(): void
    {
        $props = $this->dashboardProps();

        $this->assertArrayHasKey('recomended', $props);
        foreach ($props['recomended'] as $item) {
            $this->assertArrayHasKey('average_time', $item);
            $this->assertIsString($item['average_time']);

            $serviceId = (int) $item['service_id'];
            $serviceTime = DB::table('service')->where('id', $serviceId)->value('time');
            $cachedAverage = DB::table('service_stats_cache')
                ->where('service_id', $serviceId)
                ->value('average_time_text');

            $this->assertSame(
                $this->expectedAverageTime($cachedAverage, $serviceTime),
                $item['average_time'],
                "Recomended service {$serviceId} average_time mismatch."
            );
        }

        $this->assertArrayHasKey('top', $props);
        if ($props['top'] === []) {
            $this->markTestSkipped('fp_test_dev has no top services this month.');
        }

        $cachedCount = 0;
        foreach ($props['top'] as $item) {
            $this->assertArrayHasKey('average_time', $item);
            $this->assertIsString($item['average_time']);

            $serviceId = (int) $item['id'];
            $serviceTime = DB::table('service')->where('id', $serviceId)->value('time');
            $cachedAverage = DB::table('service_stats_cache')
                ->where('service_id', $serviceId)
                ->value('average_time_text');

            $this->assertSame(
                $this->expectedAverageTime($cachedAverage, $serviceTime),
                $item['average_time'],
                "Top service {$serviceId} average_time mismatch."
            );

            if (is_scalar($cachedAverage) && trim((string) $cachedAverage) !== '') {
                $cachedCount++;
                $this->assertSame(trim((string) $cachedAverage), $item['average_time']);
                $this->assertNotSame('New Service', $item['average_time']);
            }
        }

        $this->assertGreaterThan(
            0,
            $cachedCount,
            'Expected at least one top service with a non-empty average_time_text cache.'
        );
    }

    public function test_last_orders_only_expose_user_and_service_strings(): void
    {
        // Tambah 6 order disposable (total 8 > batas 5) agar pemotongan dan
        // urutan terbaru (id DESC) dapat diverifikasi secara deterministik.
        $this->assertNotNull($this->testUser);
        $latestServices = [];
        foreach (range(1, 6) as $i) {
            $service = 'ZZ Dash Latest '.$i;
            $this->insertDisposableOrder($this->testUser->id, $service, 1000.0);
            $latestServices[] = $service;
        }

        $props = $this->dashboardProps();

        $this->assertArrayHasKey('lastOrders', $props);
        $this->assertIsArray($props['lastOrders']);
        $this->assertLessThanOrEqual(5, count($props['lastOrders']));
        $this->assertCount(5, $props['lastOrders']);

        $sensitive = ['password', 'pin', 'api_key', 'token', 'remember_token', 'log_token', 'verification_key'];

        foreach ($props['lastOrders'] as $item) {
            $this->assertIsArray($item);
            $this->assertEqualsCanonicalizing(['user', 'service'], array_keys($item));
            $this->assertIsString($item['user']);
            $this->assertIsString($item['service']);
            $this->assertNotSame('', $item['user']);
            $this->assertSame([], array_values(array_intersect($sensitive, array_keys($item))));

            // Username mentah tidak boleh dikirim; nilai non-fallback harus ter-mask.
            $this->assertNotSame(self::TEST_USERNAME, $item['user']);
            if ($item['user'] !== 'User') {
                $this->assertStringContainsString('***', $item['user']);
            }
        }

        // Order disposable adalah yang terbaru, jadi masked username user test
        // harus muncul di feed.
        $maskedUsername = UsernameMask::mask(self::TEST_USERNAME);
        $this->assertSame('zz_***st', $maskedUsername);
        $users = array_column($props['lastOrders'], 'user');
        $this->assertSame(array_fill(0, 5, $maskedUsername), $users);
        $this->assertNotContains(self::TEST_USERNAME, $users);

        // Urutan id DESC: 5 order terbaru (Latest 6..2), Latest 1 dan 2 order
        // fixture awal tidak ikut terpotong ke feed.
        $expectedServices = array_reverse(array_slice($latestServices, -5));
        $this->assertSame($expectedServices, array_column($props['lastOrders'], 'service'));
    }

    public function test_infos_are_latest_five(): void
    {
        $props = $this->dashboardProps();

        // (d) infos maks 5 dan terbaru dulu (id DESC).
        $this->assertArrayHasKey('infos', $props);
        $this->assertLessThanOrEqual(5, count($props['infos']));

        $expected = DB::table('info')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['category', 'content', 'created_at'])
            ->all();

        $this->assertCount(count($expected), $props['infos']);
        foreach ($expected as $index => $row) {
            $this->assertArrayHasKey('category', $props['infos'][$index]);
            $this->assertArrayHasKey('content', $props['infos'][$index]);
            $this->assertArrayHasKey('created_at', $props['infos'][$index]);
            $this->assertSame((string) $row->category, (string) $props['infos'][$index]['category']);
            $this->assertSame(
                $row->created_at !== null ? (string) $row->created_at : null,
                $props['infos'][$index]['created_at'] !== null ? (string) $props['infos'][$index]['created_at'] : null
            );
        }
    }

    public function test_props_contain_no_sensitive_keys_recursively(): void
    {
        $props = $this->dashboardProps();

        foreach (['profile', 'widgetOrder', 'widgetDeposit', 'recomended', 'top', 'lastOrders', 'banners', 'infos', 'logs'] as $key) {
            $this->assertArrayHasKey($key, $props, "Prop {$key} must exist.");
        }

        // (e) Tidak ada kunci password/pin/api_key (dan token sejenis)
        // di seluruh prop milik controller ini, inspeksi rekursif.
        $keys = $this->collectKeys($props);
        foreach (['password', 'pin', 'api_key', 'token', 'remember_token', 'log_token', 'verification_key'] as $sensitive) {
            $this->assertNotContains($sensitive, $keys, "Props must not expose {$sensitive}.");
        }
    }

    /**
     * Panggil controller langsung sebagai user disposable (actingAs web +
     * user resolver pada request) dan kembalikan props Inertia milik
     * controller (shared props middleware dikecualikan).
     *
     * @return array<string, mixed>
     */
    private function dashboardProps(): array
    {
        $this->assertNotNull($this->testUser);
        $this->actingAs($this->testUser, 'web');

        $request = Request::create('/dashboard', 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn (): ?User => $this->testUser);

        $inertia = app(DashboardController::class)->index($request);
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('user/dashboard', $payload['component'] ?? null);

        $allProps = $payload['props'] ?? [];
        $props = [];
        foreach (['profile', 'widgetOrder', 'widgetDeposit', 'recomended', 'top', 'lastOrders', 'banners', 'infos', 'logs'] as $key) {
            if (array_key_exists($key, $allProps)) {
                $props[$key] = $allProps[$key];
            }
        }

        return $props;
    }

    /**
     * Harapan average_time: cache stats non-empty (ter-trim) menang,
     * selain itu fallback ke service.time mentah.
     */
    private function expectedAverageTime(mixed $cachedAverage, mixed $serviceTime): string
    {
        if (is_scalar($cachedAverage)) {
            $trimmed = trim((string) $cachedAverage);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return is_scalar($serviceTime) ? (string) $serviceTime : '';
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $data
     * @return list<string>
     */
    private function collectKeys(array $data): array
    {
        $keys = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $keys[] = $key;
            }
            if (is_array($value)) {
                $keys = array_merge($keys, $this->collectKeys($value));
            }
        }

        return $keys;
    }

    private function makeTestData(): void
    {
        $now = now()->toDateTimeString();

        $methodId = DB::table('deposit_method')->value('id');
        $this->assertNotNull($methodId, 'fp_test_dev must have a deposit method for disposable deposits.');

        $userId = (int) DB::table('user')->insertGetId([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Dash Test',
            'email' => self::TEST_USERNAME.'@test.local',
            'balance' => self::TEST_BALANCE,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'pin' => '9876',
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->testUser = User::query()->findOrFail($userId);

        foreach ([10000.0, 2500.0] as $price) {
            $this->insertDisposableOrder($userId, 'ZZ Dash Service', $price);
        }

        foreach ([['Success', 50000.0], ['Success', 25000.0], ['Pending', 999999.0]] as [$status, $amount]) {
            DB::table('deposit')->insert([
                'user_id' => $userId,
                'deposit_method_id' => (int) $methodId,
                'amount' => $amount,
                'balance' => $amount,
                'status' => $status,
                'phone_number' => '080000000000',
                'reference' => 'ZZ-DASH-'.Str::upper(Str::random(20)),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function insertDisposableOrder(int $userId, string $service, float $price): void
    {
        $now = now()->toDateTimeString();

        DB::table('order_list')->insert([
            'user_id' => $userId,
            'service_id' => null,
            'service' => $service,
            'target' => 'https://example.test/zz_dash_test',
            'quantity' => 100,
            'price' => $price,
            'profit' => 0.0,
            'status' => 'Success',
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0.0,
            'api_id' => 0,
            'next_refill' => now()->addDays(30)->toDateTimeString(),
            'next_cancel' => now()->addDays(30)->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function cleanupTestData(): void
    {
        $userIds = DB::table('user')->where('username', self::TEST_USERNAME)->pluck('id')->all();

        if ($userIds !== []) {
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }
    }
}
