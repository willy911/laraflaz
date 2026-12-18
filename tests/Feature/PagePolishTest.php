<?php

namespace Tests\Feature;

use App\Http\Controllers\Guest\PageController;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji polish data backend halaman guest (`/price-list`, `/info`, `/monitoring`).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — test memakai user
 * disposable `zz_page_polish_test`, baris favorit, dan satu baris info
 * disposable; semuanya selalu dibersihkan di setUp/tearDown termasuk bila
 * test gagal.
 */
class PagePolishTest extends TestCase
{
    private const TEST_USERNAME = 'zz_page_polish_test';

    private const INFO_MARKER = 'zz_page_polish_test_info';

    private ?User $testUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Page polish tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestData();
    }

    protected function tearDown(): void
    {
        try {
            if (env('DB_DATABASE') === 'fp_test_dev') {
                $this->cleanupTestData();
            }
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
        } finally {
            $this->testUser = null;
            parent::tearDown();
        }
    }

    public function test_price_list_marks_favorite_service_for_logged_in_user(): void
    {
        $services = Service::query()
            ->where('status', 1)
            ->orderBy('id')
            ->limit(2)
            ->get();

        if ($services->isEmpty()) {
            $this->markTestSkipped('fp_test_dev requires at least one active service.');
        }

        $favoriteService = $services->first();
        $otherService = $services->get(1);

        $this->testUser = $this->makeTestUser();

        DB::table('service_favorit')->insert([
            'category_id' => $favoriteService->service_category_id,
            'service_id' => $favoriteService->id,
            'user_id' => $this->testUser->id,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);

        Auth::login($this->testUser);

        [, $props] = $this->inertia('priceList', [
            'search' => (string) $favoriteService->id,
            'rows' => '100',
        ]);

        $items = $props['services']['data'] ?? [];
        $this->assertNotEmpty($items);

        $matched = null;
        foreach ($items as $item) {
            $this->assertArrayHasKey('is_favorite', $item);
            $this->assertIsBool($item['is_favorite']);

            if ((int) $item['id'] === (int) $favoriteService->id) {
                $matched = $item;
            } elseif ($item['is_favorite']) {
                $this->fail('Hanya layanan favorit user yang boleh bertanda is_favorite=true.');
            }
        }

        $this->assertNotNull($matched, 'Layanan favorit harus muncul pada hasil pencarian ID.');
        $this->assertTrue($matched['is_favorite']);

        if ($otherService) {
            [, $otherProps] = $this->inertia('priceList', [
                'search' => (string) $otherService->id,
                'rows' => '100',
            ]);

            $otherMatched = null;
            foreach ($otherProps['services']['data'] ?? [] as $item) {
                $this->assertArrayHasKey('is_favorite', $item);
                if ((int) $item['id'] === (int) $otherService->id) {
                    $otherMatched = $item;
                }
            }

            $this->assertNotNull($otherMatched, 'Layanan non-favorit harus muncul pada hasil pencarian ID.');
            $this->assertFalse($otherMatched['is_favorite']);
        }

        // Tamu: semua item harus false.
        Auth::logout();
        [, $guestProps] = $this->inertia('priceList', [
            'search' => (string) $favoriteService->id,
            'rows' => '100',
        ]);

        foreach ($guestProps['services']['data'] ?? [] as $item) {
            $this->assertFalse($item['is_favorite'] ?? null);
        }

        // Field/filter existing tetap ada.
        $this->assertArrayHasKey('categories', $guestProps);
        $this->assertArrayHasKey('filters', $guestProps);
        $this->assertArrayHasKey('rowsOptions', $guestProps);
    }

    public function test_info_returns_created_at_string_from_database(): void
    {
        $expectedCreatedAt = '2026-12-01 08:09:10';

        DB::table('info')->insert([
            'category' => 'info',
            'content' => self::INFO_MARKER,
            'created_at' => $expectedCreatedAt,
            'updated_at' => $expectedCreatedAt,
            'is_popup' => 0,
        ]);

        $latest = DB::table('info')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($latest);
        $this->assertSame(self::INFO_MARKER, $latest->content);

        [, $props] = $this->inertia('info');

        $infos = $props['infos']['data'] ?? [];
        $this->assertNotEmpty($infos);

        $first = $infos[0];
        $this->assertSame((int) $latest->id, (int) $first['id']);
        $this->assertNotNull($first['created_at'], 'created_at tidak boleh null untuk baris ber-tanggal.');
        $this->assertSame((string) $latest->created_at, $first['created_at']);
        $this->assertSame($expectedCreatedAt, $first['created_at']);
    }

    public function test_monitoring_numeric_search_filters_by_service_id(): void
    {
        $candidates = DB::table('order_list')
            ->where('status', 'Success')
            ->whereNotNull('service_id')
            ->distinct()
            ->pluck('service_id');

        if ($candidates->isEmpty()) {
            $this->markTestSkipped('fp_test_dev has no Success order rows.');
        }

        // Pilih service_id yang tidak muncul sebagai substring nama layanan
        // lain yang punya order Success, agar hasil murni dari filter ID.
        $targetId = null;
        $nameConflictPossible = false;

        foreach ($candidates as $candidate) {
            $candidate = (int) $candidate;

            $hasConflict = DB::table('order_list')
                ->join('service', 'service.id', '=', 'order_list.service_id')
                ->where('order_list.status', 'Success')
                ->where('service.id', '!=', $candidate)
                ->where('service.name', 'like', '%'.$candidate.'%')
                ->exists();

            if (! $hasConflict) {
                $targetId = $candidate;
                break;
            }
        }

        if ($targetId === null) {
            $targetId = (int) $candidates->first();
            $nameConflictPossible = true;
        }

        [, $props] = $this->inertia('monitoring', [
            'search' => (string) $targetId,
            'rows' => '100',
        ]);

        $rows = $props['rows'] ?? [];
        $this->assertNotEmpty($rows, 'Pencarian ID layanan harus mengembalikan baris monitoring.');
        $this->assertSame((string) $targetId, $props['filters']['search'] ?? null);

        foreach ($rows as $row) {
            $this->assertIsInt($row['service_id']);

            if ($nameConflictPossible) {
                $isNameMatch = str_contains((string) $row['service_name'], (string) $targetId);
                $this->assertTrue(
                    $row['service_id'] === $targetId || $isNameMatch,
                    'Baris hanya boleh cocok lewat service_id atau nama layanan.'
                );
            } else {
                $this->assertSame(
                    $targetId,
                    $row['service_id'],
                    'Pencarian numerik harus memfilter baris dengan service_id tersebut.'
                );
            }
        }
    }

    /**
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    private function inertia(string $method, array $query = [], array $parameters = []): array
    {
        $request = Request::create('/guest-pages-test', 'GET', $query, [], [], ['HTTP_X_INERTIA' => 'true']);
        $this->app->instance('request', $request);

        $result = app(PageController::class)->{$method}(...$parameters);

        $this->assertInstanceOf(InertiaResponse::class, $result);

        $payload = $result->toResponse($request)->getData(true);

        return [$payload['component'] ?? null, $payload['props'] ?? []];
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();

        $user = new User;
        $user->forceFill([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make('page-polish-test-password'),
            'full_name' => 'Page Polish Test',
            'email' => self::TEST_USERNAME.'@example.test',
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

    private function cleanupTestData(): void
    {
        $userIds = DB::table('user')
            ->where('username', self::TEST_USERNAME)
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('service_favorit')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        DB::table('info')->where('content', self::INFO_MARKER)->delete();
    }
}
