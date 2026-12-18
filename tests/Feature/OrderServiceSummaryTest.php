<?php

namespace Tests\Feature;

use App\Http\Controllers\User\OrderController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji field aditif ringkasan layanan pada OrderController@create:
 * `stats` (7 key int) dan `avg_quantity` (int) dari service_stats_cache,
 * sekaligus memastikan field lama tetap ada.
 *
 * WAJIB DB_DATABASE=fp_test_dev pada proses — test SKIP bila bukan, dan
 * mengassert DATABASE() terpilih fp_test_dev.
 *
 * Test hanya MEMBACA: create() hanya membaca daftar service aktif dan join
 * cache statistik. Tidak ada penulisan data apa pun.
 */
class OrderServiceSummaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Order service summary tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_service_stats_and_avg_quantity_match_cache(): void
    {
        $row = DB::table('service as s')
            ->join('service_stats_cache as c', 'c.service_id', '=', 's.id')
            ->where('s.status', 1)
            ->where('c.total_orders', '>', 0)
            ->orderBy('s.id')
            ->first([
                's.id',
                'c.total_orders',
                'c.success_count',
                'c.error_count',
                'c.recent_success_json',
            ]);

        if ($row === null) {
            $this->markTestSkipped('fp_test_dev has no active service with stats cache total_orders > 0.');
        }

        $serviceId = (int) $row->id;

        $props = $this->createProps(withAuth: true);
        $this->assertNotEmpty($props['services'] ?? null);

        $service = null;
        foreach ($props['services'] as $item) {
            if ((int) ($item['id'] ?? 0) === $serviceId) {
                $service = $item;
                break;
            }
        }

        $this->assertNotNull($service, "Service {$serviceId} must exist in active services payload.");

        $this->assertArrayHasKey('stats', $service);
        $stats = $service['stats'];
        $this->assertIsArray($stats);

        $expectedKeys = [
            'total_orders',
            'pending',
            'in_progress',
            'processing',
            'success',
            'partial',
            'error',
        ];
        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $stats, "stats must have key {$key}.");
            $this->assertIsInt($stats[$key], "stats.{$key} must be int.");
        }
        $this->assertCount(7, $stats);

        $this->assertSame((int) $row->total_orders, $stats['total_orders']);
        $this->assertSame((int) $row->success_count, $stats['success']);
        $this->assertSame((int) $row->error_count, $stats['error']);

        $this->assertArrayHasKey('avg_quantity', $service);
        $this->assertIsInt($service['avg_quantity']);
        $this->assertGreaterThanOrEqual(0, $service['avg_quantity']);

        $expectedAvg = $this->expectedAverageQuantity($row->recent_success_json);
        $this->assertSame($expectedAvg, $service['avg_quantity']);
    }

    public function test_all_services_have_summary_fields_and_legacy_fields(): void
    {
        $props = $this->createProps(withAuth: true);
        $this->assertNotEmpty($props['services'] ?? null);

        foreach ($props['services'] as $service) {
            $this->assertArrayHasKey('stats', $service);
            $this->assertIsArray($service['stats']);
            foreach (['total_orders', 'pending', 'in_progress', 'processing', 'success', 'partial', 'error'] as $key) {
                $this->assertArrayHasKey($key, $service['stats']);
                $this->assertIsInt($service['stats'][$key]);
            }

            $this->assertArrayHasKey('avg_quantity', $service);
            $this->assertIsInt($service['avg_quantity']);
            $this->assertGreaterThanOrEqual(0, $service['avg_quantity']);

            foreach (['average_time', 'description', 'is_refill', 'is_cancel'] as $legacyKey) {
                $this->assertArrayHasKey($legacyKey, $service, "Legacy field {$legacyKey} must remain.");
            }
        }
    }

    public function test_recent_success_matches_cache(): void
    {
        $rows = DB::table('service as s')
            ->join('service_stats_cache as c', 'c.service_id', '=', 's.id')
            ->where('s.status', 1)
            ->whereNotNull('c.recent_success_json')
            ->where('c.recent_success_json', '!=', '')
            ->orderBy('s.id')
            ->get(['s.id', 'c.recent_success_json']);

        $selected = null;

        foreach ($rows as $candidate) {
            $decoded = json_decode((string) $candidate->recent_success_json, true);

            if (! is_array($decoded)) {
                continue;
            }

            $valid = [];
            foreach (array_slice($decoded, 0, 3) as $item) {
                if (is_array($item) && ! empty($item['created_at']) && ! empty($item['updated_at'])) {
                    $valid[] = $item;
                }
            }

            if ($valid !== []) {
                $selected = ['id' => (int) $candidate->id, 'rows' => $valid];
                break;
            }
        }

        if ($selected === null) {
            $this->markTestSkipped('fp_test_dev has no active service with valid recent_success_json.');
        }

        $serviceId = $selected['id'];
        $sourceRows = $selected['rows'];
        $agoBefore = array_map(fn (array $item): string => $this->expectedTimeAgo((string) $item['updated_at']), $sourceRows);

        $props = $this->createProps(withAuth: true);
        $this->assertNotEmpty($props['services'] ?? null);

        $service = null;
        foreach ($props['services'] as $item) {
            if ((int) ($item['id'] ?? 0) === $serviceId) {
                $service = $item;
                break;
            }
        }

        $this->assertNotNull($service, "Service {$serviceId} must exist in active services payload.");
        $this->assertArrayHasKey('recent_success', $service);
        $this->assertIsArray($service['recent_success']);
        $this->assertSame(array_values($service['recent_success']), $service['recent_success']);
        $this->assertLessThanOrEqual(3, count($service['recent_success']));
        $this->assertCount(count($sourceRows), $service['recent_success']);

        foreach ($service['recent_success'] as $item) {
            $this->assertIsArray($item);
            $this->assertArrayHasKey('quantity', $item);
            $this->assertIsInt($item['quantity']);
            $this->assertArrayHasKey('duration_seconds', $item);
            $this->assertTrue($item['duration_seconds'] === null || is_int($item['duration_seconds']));
            $this->assertArrayHasKey('ago', $item);
            $this->assertIsString($item['ago']);
            $this->assertTrue(
                $item['ago'] === 'baru saja' || preg_match('/ yang lalu$/', $item['ago']) === 1,
                "Unexpected ago format: {$item['ago']}",
            );
        }

        $firstSource = $sourceRows[0];
        $first = $service['recent_success'][0];

        $this->assertSame((int) $firstSource['quantity'], $first['quantity']);

        $expectedDuration = max(0, strtotime((string) $firstSource['updated_at']) - strtotime((string) $firstSource['created_at']));
        $this->assertSame($expectedDuration, $first['duration_seconds']);

        $agoAfter = $this->expectedTimeAgo((string) $firstSource['updated_at']);
        $this->assertContains($first['ago'], [$agoBefore[0], $agoAfter]);
    }

    /**
     * Replikasi logika timeAgo server: unit pertama non-zero, tanpa akhiran "s".
     */
    private function expectedTimeAgo(string $datetime): string
    {
        try {
            $ago = new \DateTimeImmutable($datetime);
        } catch (\Throwable) {
            return 'baru saja';
        }

        $diff = (new \DateTimeImmutable())->diff($ago);
        $weeks = intdiv($diff->d, 7);
        $days = $diff->d - ($weeks * 7);

        $units = [
            'tahun' => $diff->y,
            'bulan' => $diff->m,
            'minggu' => $weeks,
            'hari' => $days,
            'jam' => $diff->h,
            'menit' => $diff->i,
            'detik' => $diff->s,
        ];

        foreach ($units as $label => $value) {
            if ($value > 0) {
                return "{$value} {$label} yang lalu";
            }
        }

        return 'baru saja';
    }

    /**
     * Rata-rata quantity recent_success_json dengan floor, toleran invalid.
     */
    private function expectedAverageQuantity(mixed $json): int
    {
        if (! is_string($json) || trim($json) === '') {
            return 0;
        }

        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return 0;
        }

        $quantities = [];
        foreach ($decoded as $item) {
            if (! is_array($item) || ! array_key_exists('quantity', $item) || ! is_numeric($item['quantity'])) {
                continue;
            }
            $quantity = (float) $item['quantity'];
            if ($quantity > 0) {
                $quantities[] = $quantity;
            }
        }

        if ($quantities === []) {
            return 0;
        }

        return (int) floor(array_sum($quantities) / count($quantities));
    }

    /**
     * Panggil OrderController@create langsung dan ambil props Inertia.
     *
     * @return array<string, mixed>
     */
    private function createProps(bool $withAuth): array
    {
        $user = null;

        if ($withAuth) {
            $user = User::query()->orderBy('id')->first();

            if ($user === null) {
                $this->markTestSkipped('Order service summary tests need at least one existing user.');
            }

            $this->actingAs($user, 'web');
        }

        $request = Request::create('/order', 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn (): ?User => $user);

        $inertia = app(OrderController::class)->create($request);
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('user/order/single', $payload['component'] ?? null);

        return $payload['props'] ?? [];
    }
}
