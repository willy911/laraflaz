<?php

namespace Tests\Feature;

use App\Http\Controllers\Guest\LandingController;
use App\Support\LegacyText;
use App\Support\ServiceAverage;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji LandingController (guest/Landing) — prop `topServices` untuk section
 * "Daftar Layanan Terbaik": 9 layanan terlaris bulan berjalan (order_list
 * bulan ini) dengan field publik aman.
 *
 * WAJIB DB_DATABASE=fp_test_dev — SKIP bila bukan, dan mengassert
 * DATABASE() terpilih fp_test_dev. Test ini READ-ONLY: tidak menulis atau
 * mengubah data DB sama sekali.
 */
class LandingPageTest extends TestCase
{
    private const CONTRACT_KEYS = [
        'id',
        'name',
        'total',
        'rupiah',
        'price',
        'type',
        'average_time',
        'min',
        'max',
    ];

    private const SENSITIVE_KEYS = [
        'profit',
        'custom_profit',
        'target',
        'user_id',
        'api_id',
        'api_service_id',
        'password',
        'pin',
        'api_key',
        'token',
        'remember_token',
        'log_token',
        'verification_key',
        'time',
        'is_refill',
        'is_cancel',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Landing page tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_landing_returns_stats_and_top_services_array(): void
    {
        [$component, $props] = $this->landing();

        $this->assertSame('guest/Landing', $component);
        $this->assertArrayHasKey('stats', $props);
        $this->assertIsArray($props['stats']);
        foreach (['totalUser', 'totalOrder', 'totalService'] as $key) {
            $this->assertArrayHasKey($key, $props['stats']);
            $this->assertIsInt($props['stats'][$key]);
        }

        $this->assertArrayHasKey('topServices', $props);
        $this->assertIsArray($props['topServices']);
        $this->assertLessThanOrEqual(9, count($props['topServices']));
    }

    public function test_top_services_match_contract_sorted_and_match_expected_query(): void
    {
        $props = $this->landingProps();
        $topServices = $props['topServices'] ?? null;
        $this->assertIsArray($topServices);

        $expected = $this->expectedTopServices()->all();
        $expectedIds = array_map(static fn ($row): int => (int) $row->id, $expected);

        if ($expectedIds === []) {
            $this->assertSame([], $topServices, 'topServices harus kosong bila tidak ada order bulan berjalan pada layanan aktif.');

            return;
        }

        $this->assertNotEmpty($topServices, 'Top layanan harus berisi baris.');
        $this->assertLessThanOrEqual(9, count($topServices));
        $this->assertCount(count($expectedIds), $topServices, 'Jumlah topServices harus sama dengan query expected.');

        $actualIds = [];
        foreach ($topServices as $item) {
            $this->assertIsArray($item);
            $actualItemKeys = array_keys($item);
            $expectedItemKeys = self::CONTRACT_KEYS;
            sort($actualItemKeys);
            sort($expectedItemKeys);
            $this->assertSame(
                $expectedItemKeys,
                $actualItemKeys,
                'Item topServices harus memiliki key persis kontrak.'
            );

            $this->assertIsInt($item['id']);
            $this->assertIsString($item['name']);
            $this->assertIsInt($item['total']);
            $this->assertTrue(is_int($item['rupiah']) || is_float($item['rupiah']), 'rupiah harus numerik (float).');
            $this->assertTrue(is_int($item['price']) || is_float($item['price']), 'price harus numerik (float).');
            $this->assertIsString($item['type']);
            $this->assertIsString($item['average_time']);
            $this->assertIsInt($item['min']);
            $this->assertIsInt($item['max']);
            $this->assertNotSame('', $item['type'], 'type tidak boleh string kosong (fallback Default).');

            $actualIds[] = $item['id'];

            // Tidak boleh ada key sensitif/internal di item.
            $this->assertSame([], array_values(array_intersect(self::SENSITIVE_KEYS, array_keys($item))));

            // Layanan harus aktif (status = 1).
            $service = DB::table('service')
                ->where('id', $item['id'])
                ->first(['id', 'name', 'price', 'type', 'time', 'status', 'min', 'max']);
            $this->assertNotNull($service, "Service {$item['id']} harus ada.");
            $this->assertSame(1, (int) $service->status, "Service {$item['id']} harus aktif (status=1).");

            // Field turunan service mengikuti kontrak.
            $this->assertSame(
                (string) LegacyText::repairName((string) $service->name),
                $item['name'],
                "Nama service {$item['id']} harus hasil LegacyText::repairName."
            );
            $this->assertEqualsWithDelta((float) ($service->price ?? 0), (float) $item['price'], 0.0001);
            $this->assertSame(
                $service->type !== null ? (string) $service->type : 'Default',
                $item['type']
            );
            $this->assertSame((int) ($service->min ?? 0), $item['min']);
            $this->assertSame((int) ($service->max ?? 0), $item['max']);

            $cachedAverage = DB::table('service_stats_cache')
                ->where('service_id', $service->id)
                ->value('average_time_text');
            $this->assertSame(
                ServiceAverage::resolve($cachedAverage, $service->time),
                $item['average_time'],
                "average_time service {$item['id']} harus ikut ServiceAverage::resolve."
            );

            // Bandingkan total & rupiah dengan query expected per id.
            $expectedRow = collect($expected)->firstWhere('id', $item['id']);
            $this->assertNotNull($expectedRow, "Service {$item['id']} harus ada di top expected.");
            $this->assertSame((int) $expectedRow->total, $item['total']);
            $this->assertEqualsWithDelta((float) $expectedRow->rupiah, (float) $item['rupiah'], 0.0001);
        }

        // ID set (tanpa duplikat) sama persis dengan query expected.
        $this->assertCount(count($actualIds), array_unique($actualIds), 'ID topServices tidak boleh duplikat.');
        $this->assertEqualsCanonicalizing($expectedIds, $actualIds, 'ID set topServices harus sama dengan query expected.');

        // Urutan non-increasing: total menurun, lalu rupiah menurun saat total sama.
        for ($i = 1, $count = count($topServices); $i < $count; $i++) {
            $prev = $topServices[$i - 1];
            $curr = $topServices[$i];

            $this->assertGreaterThanOrEqual(
                $curr['total'],
                $prev['total'],
                'topServices harus urut total menurun.'
            );

            if ($prev['total'] === $curr['total']) {
                $this->assertGreaterThanOrEqual(
                    (float) $curr['rupiah'],
                    (float) $prev['rupiah'],
                    'topServices harus urut rupiah menurun saat total sama.'
                );
            }
        }

        // Tidak ada key/nilai sensitif yang bocor di seluruh props.
        $keys = $this->collectKeys($props);
        foreach (['profit', 'custom_profit', 'target', 'user_id', 'api_id', 'api_service_id', 'password', 'pin', 'api_key', 'token'] as $sensitive) {
            $this->assertNotContains($sensitive, $keys, "Props must not expose {$sensitive}.");
        }
        $encoded = json_encode($props);
        $this->assertStringNotContainsString('"profit"', $encoded);
        $this->assertStringNotContainsString('"custom_profit"', $encoded);
    }

    /**
     * Query expected top layanan bulan berjalan — pola sama dengan
     * DashboardController prop `top`, limit 9, read-only.
     *
     * @return Collection<int, object>
     */
    private function expectedTopServices()
    {
        $now = now();

        return DB::table('service')
            ->rightJoin('order_list', 'order_list.service_id', '=', 'service.id')
            ->leftJoin('service_stats_cache', 'service_stats_cache.service_id', '=', 'service.id')
            ->where('service.status', 1)
            ->whereMonth('order_list.created_at', $now->month)
            ->whereYear('order_list.created_at', $now->year)
            ->groupBy(
                'service.id',
                'service.name',
                'service.price',
                'service.type',
                'service.time',
                'service_stats_cache.average_time_text',
                'service.min',
                'service.max',
            )
            ->orderByDesc('total')
            ->orderByDesc('rupiah')
            ->limit(9)
            ->selectRaw('service.id AS id, service.name AS name, COUNT(order_list.price) AS total, COALESCE(SUM(order_list.price), 0) AS rupiah')
            ->get();
    }

    /**
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    private function landing(): array
    {
        $request = Request::create('/guest-landing-test', 'GET', server: ['HTTP_X_INERTIA' => 'true']);

        $result = app(LandingController::class)();

        $this->assertInstanceOf(InertiaResponse::class, $result);

        $payload = $result->toResponse($request)->getData(true);

        return [$payload['component'] ?? null, $payload['props'] ?? []];
    }

    /**
     * @return array<string, mixed>
     */
    private function landingProps(): array
    {
        [, $props] = $this->landing();

        return $props;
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
}
