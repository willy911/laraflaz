<?php

namespace Tests\Feature;

use App\Http\Controllers\User\OrderController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji preselect layanan OrderController@create lewat query ?id={serviceId}.
 *
 * WAJIB DB_DATABASE=fp_test_dev pada proses — test SKIP bila bukan, dan
 * mengassert DATABASE() terpilih fp_test_dev.
 *
 * Test hanya MEMBACA: memanggil create() langsung dengan Request query id,
 * actingAs user nyata read-only pertama bila tersedia. Tidak ada penulisan
 * data apa pun (create() hanya membaca daftar service aktif).
 *
 * Mekanisme: controller meneruskan prop `initialServiceId` (int|null) hanya
 * bila id numerik dan ada di daftar service aktif; selain itu null.
 */
class OrderPreselectTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Order preselect tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_valid_active_id_is_passed_as_initial_service_id(): void
    {
        $active = DB::table('service')->where('status', 1)->orderBy('id')->first(['id']);
        $this->assertNotNull($active, 'fp_test_dev must have at least one active service.');
        $activeId = (int) $active->id;

        $props = $this->createProps((string) $activeId, withAuth: true);

        // (a) id valid -> props memuat initialServiceId == id tersebut.
        $this->assertArrayHasKey('initialServiceId', $props);
        $this->assertSame($activeId, $props['initialServiceId']);

        // services tetap terisi dan memuat layanan tsb.
        $this->assertNotEmpty($props['services'] ?? null);
        $this->assertContains(
            $activeId,
            array_map(static fn (array $service): int => (int) $service['id'], $props['services'])
        );
    }

    public function test_invalid_ids_fall_back_to_null_and_services_stay_filled(): void
    {
        $maxId = (int) DB::table('service')->max('id');
        $nonexistentId = (string) ($maxId + 1000000);

        // Sub-kasus tidak aktif hanya bila memang ada service non-aktif di DB.
        $inactive = DB::table('service')->where('status', '!=', 1)->orderBy('id')->first(['id']);

        $cases = [
            'nonexistent' => $nonexistentId,
            'non-numeric' => 'abc',
            'empty-ish' => '',
        ];

        if ($inactive !== null) {
            $cases['inactive'] = (string) (int) $inactive->id;
        }

        foreach ($cases as $label => $rawId) {
            $props = $this->createProps($rawId, withAuth: true);

            // (b) id tidak ada/non-numerik/tidak aktif -> null, tanpa error.
            $this->assertArrayHasKey('initialServiceId', $props, "Case {$label} must expose initialServiceId.");
            $this->assertNull($props['initialServiceId'], "Case {$label} must preselect nothing.");

            // services tetap terisi seperti tanpa preselect.
            $this->assertNotEmpty($props['services'] ?? null, "Case {$label} must still list services.");
            foreach ($props['services'] as $service) {
                $this->assertArrayHasKey('id', $service);
            }
        }

        // Tanpa query id sama sekali juga null.
        $props = $this->createProps(null, withAuth: true);
        $this->assertNull($props['initialServiceId'] ?? null);
        $this->assertNotEmpty($props['services'] ?? null);
    }

    public function test_without_acting_as_create_still_returns_props(): void
    {
        // (c) create() tidak memeriksa auth sendiri (auth ditegakkan
        // middleware route) — pola existing OrderController. Jadi tanpa
        // actingAs, panggilan langsung tetap mengembalikan props yang sama
        // dan tidak menulis apa pun. Bukan test tulis/route.
        $activeId = (int) DB::table('service')->where('status', 1)->orderBy('id')->value('id');
        $this->assertNotNull($activeId);

        $props = $this->createProps((string) $activeId, withAuth: false);

        $this->assertSame($activeId, $props['initialServiceId'] ?? null);
        $this->assertNotEmpty($props['services'] ?? null);
    }

    /**
     * Panggil OrderController@create langsung dengan query id dan kembalikan
     * props Inertia milik controller (services + initialServiceId).
     *
     * @return array<string, mixed>
     */
    private function createProps(?string $rawId, bool $withAuth): array
    {
        $user = null;

        if ($withAuth) {
            // User nyata read-only pertama — hanya untuk actingAs, tidak diubah.
            $user = User::query()->orderBy('id')->first();

            if ($user === null) {
                $this->markTestSkipped('Order preselect tests need at least one existing user.');
            }

            $this->actingAs($user, 'web');
        }

        $query = $rawId !== null ? ['id' => $rawId] : [];
        $request = Request::create('/order', 'GET', $query, [], [], ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn (): ?User => $user);

        $inertia = app(OrderController::class)->create($request);
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('user/order/single', $payload['component'] ?? null);

        $allProps = $payload['props'] ?? [];
        $props = [];
        foreach (['services', 'initialServiceId'] as $key) {
            if (array_key_exists($key, $allProps)) {
                $props[$key] = $allProps[$key];
            }
        }

        return $props;
    }
}
