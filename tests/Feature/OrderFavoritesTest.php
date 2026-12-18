<?php

namespace Tests\Feature;

use App\Http\Controllers\User\OrderController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji penanda favorit per-user (`is_favorite`) pada payload layanan
 * OrderController@create (paritas legacy CI Order::single yang membaca
 * `service_favorit`).
 *
 * WAJIB DB_DATABASE=fp_test_dev pada proses — test SKIP bila bukan, dan
 * mengassert DATABASE() terpilih fp_test_dev. Test hanya menulis baris
 * `service_favorit` miliknya sendiri lalu membersihkannya kembali.
 */
class OrderFavoritesTest extends TestCase
{
    /** @var array<int, int> */
    private array $insertedFavoriteIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Order favorites tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    protected function tearDown(): void
    {
        $this->cleanupInsertedFavorites();

        parent::tearDown();
    }

    public function test_favorite_service_is_marked_true_and_other_active_service_is_false(): void
    {
        $activeServices = DB::table('service')
            ->where('status', 1)
            ->orderBy('id')
            ->get(['id', 'service_category_id']);

        if ($activeServices->count() < 2) {
            $this->markTestSkipped('fp_test_dev requires at least two active services.');
        }

        $user = User::query()->orderBy('id')->first();

        if ($user === null) {
            $this->markTestSkipped('Order favorites tests need at least one existing user.');
        }

        $existingFavoriteIds = DB::table('service_favorit')
            ->where('user_id', $user->id)
            ->pluck('service_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $favoriteService = null;
        $otherService = null;

        foreach ($activeServices as $service) {
            $serviceId = (int) $service->id;

            if (in_array($serviceId, $existingFavoriteIds, true)) {
                continue;
            }

            if ($favoriteService === null) {
                $favoriteService = $service;
                continue;
            }

            $otherService = $service;
            break;
        }

        if ($favoriteService === null || $otherService === null) {
            $this->markTestSkipped('fp_test_dev needs a user without favorites on at least two active services.');
        }

        $favoriteId = (int) $favoriteService->id;
        $otherId = (int) $otherService->id;

        $rowId = DB::table('service_favorit')->insertGetId([
            'category_id' => $favoriteService->service_category_id,
            'service_id' => $favoriteId,
            'user_id' => $user->id,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);
        $this->insertedFavoriteIds[] = (int) $rowId;

        try {
            $props = $this->createProps($user);
            $services = $props['services'] ?? [];
            $this->assertNotEmpty($services);

            $byId = [];
            foreach ($services as $item) {
                $this->assertArrayHasKey('is_favorite', $item);
                $this->assertIsBool($item['is_favorite']);
                $byId[(int) $item['id']] = $item;
            }

            $this->assertArrayHasKey($favoriteId, $byId, "Favorited service {$favoriteId} must exist in payload.");
            $this->assertTrue($byId[$favoriteId]['is_favorite']);

            $this->assertArrayHasKey($otherId, $byId, "Other active service {$otherId} must exist in payload.");
            $this->assertFalse($byId[$otherId]['is_favorite']);
        } finally {
            $this->cleanupInsertedFavorites();
        }

        $this->assertDatabaseMissing('service_favorit', ['id' => (int) $rowId]);
    }

    public function test_guest_gets_all_services_as_not_favorite(): void
    {
        $props = $this->createProps(null);
        $services = $props['services'] ?? [];
        $this->assertNotEmpty($services);

        foreach ($services as $item) {
            $this->assertArrayHasKey('is_favorite', $item);
            $this->assertIsBool($item['is_favorite']);
            $this->assertFalse($item['is_favorite']);
        }
    }

    private function cleanupInsertedFavorites(): void
    {
        if ($this->insertedFavoriteIds === []) {
            return;
        }

        DB::table('service_favorit')
            ->whereIn('id', $this->insertedFavoriteIds)
            ->delete();

        $this->insertedFavoriteIds = [];
    }

    /**
     * Panggil OrderController@create langsung dan kembalikan props Inertia.
     *
     * @return array<string, mixed>
     */
    private function createProps(?User $user): array
    {
        if ($user !== null) {
            $this->actingAs($user, 'web');
        }

        $request = Request::create('/order', 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(static fn (): ?User => $user);

        $inertia = app(OrderController::class)->create($request);
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('user/order/single', $payload['component'] ?? null);

        return $payload['props'] ?? [];
    }
}
