<?php

namespace Tests\Feature;

use App\Support\ServiceCategoryOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji command `service-category:auto-sort` yang mengurutkan seluruh kategori
 * layanan berdasarkan nama ASC (tiebreaker id ASC) lalu menyimpannya ke
 * `website_config` key `service_category_order`.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test SKIP bila bukan, dan MENGASSERT
 * database terpilih. Baris website_config key tersebut di-snapshot di
 * setUp, dihapus selama test, dan di-restore persis di tearDown. Data
 * disposable berawalan "ZZ Auto Sort" dibersihkan di setUp/tearDown.
 */
class ServiceCategoryAutoSortCommandTest extends TestCase
{
    private const DISPOSABLE_PREFIX = 'ZZ Auto Sort';

    /** @var array{id: int, value: ?string}|null */
    private ?array $orderConfigSnapshot = null;

    private bool $orderConfigSnapshotTaken = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ServiceCategoryAutoSortCommandTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();
        $this->snapshotOrderConfig();
        DB::table('website_config')
            ->where('name', ServiceCategoryOrder::CONFIG_KEY)
            ->delete();
        $this->cleanupDisposableData();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        }

        try {
            $this->restoreOrderConfig();
        } catch (\Throwable) {
            // Restore best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_auto_sort_command_orders_all_categories_by_name_asc(): void
    {
        $fixtures = $this->createDisposableFixtures();

        // Fixture sengaja diinsert C, A, B sehingga urutan id tidak sama
        // dengan urutan nama.
        $this->assertLessThan($fixtures['A']['id'], $fixtures['C']['id']);
        $this->assertLessThan($fixtures['B']['id'], $fixtures['A']['id']);

        $expectedIds = DB::table('service_category')
            ->orderBy('name', 'asc')
            ->orderBy('id', 'asc')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $this->artisan('service-category:auto-sort')
            ->expectsOutputToContain(sprintf(
                'Urutan %d kategori layanan disimpan berdasarkan nama ASC.',
                count($expectedIds)
            ))
            ->assertSuccessful();

        $this->assertNotEmpty($expectedIds);
        $this->assertSame($expectedIds, $this->decodePersistedOrder());

        $fixtureIds = [
            $fixtures['A']['id'],
            $fixtures['B']['id'],
            $fixtures['C']['id'],
        ];
        $fixtureIdsInOrder = array_values(array_filter(
            $expectedIds,
            static fn (int $id): bool => in_array($id, $fixtureIds, true)
        ));

        $this->assertSame($fixtureIds, $fixtureIdsInOrder);
    }

    public function test_new_category_after_auto_sort_is_appended_and_can_be_reordered_manually(): void
    {
        $this->createDisposableFixtures();

        $this->artisan('service-category:auto-sort')->assertSuccessful();

        $storedBefore = $this->decodePersistedOrder();

        $suffix = Str::lower(Str::random(6));
        $newId = (int) DB::table('service_category')->insertGetId([
            'slug' => 'zz-auto-sort-d-'.$suffix,
            'name' => self::DISPOSABLE_PREFIX.' D '.$suffix,
        ]);

        $this->assertNotContains($newId, $storedBefore);

        // Kategori baru (belum tercantum di order tersimpan) muncul di akhir.
        $custom = ServiceCategoryOrder::customOrder();
        $this->assertIsArray($custom);
        $this->assertSame(count($storedBefore) + 1, count($custom));
        $this->assertSame($newId, $custom[count($custom) - 1]);

        // Setelah auto-sort, reorder manual via subset merge tetap bekerja:
        // global [first, ..., new], submit [new, first] -> [new, ..., first].
        $firstId = $custom[0];
        $saved = ServiceCategoryOrder::saveOrder([$newId, $firstId]);

        $this->assertNotEmpty($saved);
        $this->assertSame($newId, $saved[0]);
        $this->assertSame($firstId, $saved[count($saved) - 1]);
        $this->assertSame($saved, $this->decodePersistedOrder());

        $reordered = ServiceCategoryOrder::customOrder();
        $this->assertIsArray($reordered);
        $this->assertSame($newId, $reordered[0]);
    }

    /**
     * @return array<string, array{id: int, name: string}>
     */
    private function createDisposableFixtures(): array
    {
        $suffix = Str::lower(Str::random(6));
        $fixtures = [];

        foreach (['C', 'A', 'B'] as $label) {
            $name = self::DISPOSABLE_PREFIX.' '.$label.' '.$suffix;

            $categoryId = (int) DB::table('service_category')->insertGetId([
                'slug' => 'zz-auto-sort-'.Str::lower($label).'-'.$suffix,
                'name' => $name,
            ]);

            $fixtures[$label] = [
                'id' => $categoryId,
                'name' => $name,
            ];
        }

        return $fixtures;
    }

    /**
     * @return array<int, int>
     */
    private function decodePersistedOrder(): array
    {
        $value = DB::table('website_config')
            ->where('name', ServiceCategoryOrder::CONFIG_KEY)
            ->orderBy('id')
            ->value('value');

        $this->assertIsString($value, 'service_category_order config value must be persisted.');
        $decoded = json_decode($value, true);
        $this->assertIsArray($decoded, 'service_category_order config value must be valid JSON array.');

        return array_map('intval', $decoded);
    }

    private function snapshotOrderConfig(): void
    {
        $row = DB::table('website_config')
            ->where('name', ServiceCategoryOrder::CONFIG_KEY)
            ->orderBy('id')
            ->first(['id', 'value']);

        $this->orderConfigSnapshot = $row === null
            ? null
            : [
                'id' => (int) $row->id,
                'value' => $row->value === null ? null : (string) $row->value,
            ];
        $this->orderConfigSnapshotTaken = true;
    }

    private function restoreOrderConfig(): void
    {
        if (! $this->orderConfigSnapshotTaken) {
            return;
        }

        DB::table('website_config')
            ->where('name', ServiceCategoryOrder::CONFIG_KEY)
            ->delete();

        if ($this->orderConfigSnapshot !== null) {
            DB::table('website_config')->insert([
                'id' => $this->orderConfigSnapshot['id'],
                'name' => ServiceCategoryOrder::CONFIG_KEY,
                'value' => $this->orderConfigSnapshot['value'],
            ]);
        }

        $this->orderConfigSnapshotTaken = false;
    }

    private function cleanupDisposableData(): void
    {
        $categoryIds = DB::table('service_category')
            ->where('name', 'like', self::DISPOSABLE_PREFIX.'%')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        DB::table('service')
            ->where('name', 'like', self::DISPOSABLE_PREFIX.'%')
            ->delete();

        if ($categoryIds !== []) {
            DB::table('service')->whereIn('service_category_id', $categoryIds)->delete();
            DB::table('service_category')->whereIn('id', $categoryIds)->delete();
        }
    }
}
