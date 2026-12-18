<?php

namespace Tests\Feature;

use App\Http\Controllers\Guest\PageController;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Uji halaman publik turunan CI `Page.php` lewat controller langsung
 * (route masih diwiring unit lain).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — test membuat user
 * disposable `zz_guest_pages_test` dan selalu membersihkan baris favorit
 * serta user-nya di tearDown, termasuk bila test gagal.
 */
class GuestPagesTest extends TestCase
{
    private const TEST_USERNAME = 'zz_guest_pages_test';

    private ?User $testUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Guest pages tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestUser();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestUser();
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
        } finally {
            $this->testUser = null;
            parent::tearDown();
        }
    }

    public function test_service_description_returns_public_fields_without_profit(): void
    {
        $service = Service::query()
            ->where('status', 1)
            ->orderBy('id')
            ->first();

        if (! $service) {
            $this->markTestSkipped('fp_test_dev requires at least one active service.');
        }

        [$component, $props] = $this->inertia('serviceDescription', [$service->id]);

        $this->assertSame('guest/ServiceDescription', $component);

        $data = $props['service'] ?? [];
        $this->assertSame($service->name, $data['name'] ?? null);
        $this->assertArrayHasKey('price', $data);
        $this->assertIsNumeric($data['price']);
        $this->assertArrayHasKey('min', $data);
        $this->assertArrayHasKey('max', $data);
        $this->assertArrayHasKey('description', $data);
        $this->assertArrayHasKey('category', $data);
        $this->assertIsArray($data['stats'] ?? null);
        $this->assertIsArray($data['recent_success'] ?? null);

        // Field internal (profit/modal) tidak boleh ikut ke props publik.
        $this->assertArrayNotHasKey('profit', $data);
        $this->assertArrayNotHasKey('custom_profit', $data);
        $this->assertStringNotContainsString('"profit"', json_encode($props));
    }

    public function test_service_description_unknown_id_is_not_found(): void
    {
        $this->expectException(NotFoundHttpException::class);

        app(PageController::class)->serviceDescription(PHP_INT_MAX);
    }

    public function test_hall_of_fame_returns_numeric_leaderboards_for_current_and_previous_period(): void
    {
        $this->withWebsiteConfig(['hall_of_fame_show' => 'on'], function (): void {
            $hasCurrentMonthOrders = DB::table('order_list')
                ->where('status', 'Success')
                ->whereRaw('MONTH(created_at) = ?', [(int) now()->month])
                ->whereRaw('YEAR(created_at) = ?', [(int) now()->year])
                ->exists();

            [$component, $props] = $this->inertia('hallOfFame');

            $this->assertSame('guest/HallOfFame', $component);
            $this->assertSame('current', $props['period'] ?? null);
            $this->assertTrue($props['enabled'] ?? null);

            foreach (['order', 'deposit', 'service', 'high'] as $board) {
                $this->assertArrayHasKey($board, $props);
                $this->assertIsArray($props[$board]);
            }

            if ($hasCurrentMonthOrders) {
                $this->assertNotEmpty($props['order'], 'Top pemesanan harus berisi baris.');
                $this->assertNotEmpty($props['service'], 'Top layanan harus berisi baris.');
            }

            foreach ($props['order'] as $row) {
                $this->assertArrayHasKey('name', $row);
                $this->assertIsNumeric($row['rupiah']);
                $this->assertIsInt($row['total']);
            }

            foreach ($props['service'] as $row) {
                $this->assertArrayHasKey('name', $row);
                $this->assertIsNumeric($row['rupiah']);
                $this->assertIsInt($row['total']);
            }

            [, $previousProps] = $this->inertia('hallOfFame', ['previous']);
            $this->assertSame('previous', $previousProps['period'] ?? null);

            foreach (['order', 'deposit', 'service', 'high'] as $board) {
                $this->assertIsArray($previousProps[$board]);
                foreach ($previousProps[$board] as $row) {
                    $this->assertIsNumeric($row['rupiah']);
                    $this->assertIsInt($row['total']);
                }
            }
        });
    }

    public function test_hall_of_fame_is_not_found_when_feature_is_off(): void
    {
        $this->withWebsiteConfig(['hall_of_fame_show' => 'off'], function (): void {
            $this->expectException(NotFoundHttpException::class);

            app(PageController::class)->hallOfFame();
        });
    }

    public function test_monitoring_returns_rows_array(): void
    {
        $this->withWebsiteConfig(['monitoring_show' => 'on'], function (): void {
            [$component, $props] = $this->inertia('monitoring');

            $this->assertSame('guest/Monitoring', $component);
            $this->assertArrayHasKey('rows', $props);
            $this->assertIsArray($props['rows']);
            $this->assertTrue($props['enabled'] ?? null);

            if (DB::table('order_list')->where('status', 'Success')->exists()) {
                $this->assertNotEmpty($props['rows'], 'Monitoring harus memuat pesanan sukses.');
            }

            foreach ($props['rows'] as $row) {
                $this->assertIsInt($row['service_id']);
                $this->assertIsInt($row['quantity']);
                $this->assertArrayHasKey('service_name', $row);
                $this->assertArrayHasKey('created_at', $row);
                $this->assertArrayHasKey('updated_at', $row);
                $this->assertTrue(
                    $row['duration_seconds'] === null || is_int($row['duration_seconds']),
                    'duration_seconds harus int atau null.'
                );
            }
        });
    }

    public function test_monitoring_is_not_found_when_feature_is_off(): void
    {
        $this->withWebsiteConfig(['monitoring_show' => 'off'], function (): void {
            $this->expectException(NotFoundHttpException::class);

            app(PageController::class)->monitoring();
        });
    }

    public function test_favorite_and_unfavorite_round_trip_with_cleanup(): void
    {
        $service = Service::query()->where('status', 1)->orderBy('id')->first();

        if (! $service) {
            $this->markTestSkipped('fp_test_dev requires at least one active service.');
        }

        $this->testUser = $this->makeTestUser();

        // Guest tidak boleh menambah favorit (CI membalas JSON false).
        $guestResponse = app(PageController::class)->favorite(
            Request::create('/services/'.$service->id.'/favorite', 'POST'),
            $service->id
        );
        $this->assertSame(200, $guestResponse->getStatusCode());
        $this->assertFalse($guestResponse->getData(true)['result']);

        $this->actingAs($this->testUser);

        $favorite = app(PageController::class)->favorite(
            Request::create('/services/'.$service->id.'/favorite', 'POST'),
            $service->id
        );

        $this->assertSame(200, $favorite->getStatusCode());
        $this->assertTrue($favorite->getData(true)['result']);

        $this->assertDatabaseHas('service_favorit', [
            'user_id' => $this->testUser->id,
            'service_id' => $service->id,
            'category_id' => $service->service_category_id,
        ]);

        // Menambah dua kali harus ditolak seperti CI.
        $duplicate = app(PageController::class)->favorite(
            Request::create('/services/'.$service->id.'/favorite', 'POST'),
            $service->id
        );
        $this->assertFalse($duplicate->getData(true)['result']);

        $unfavorite = app(PageController::class)->unfavorite(
            Request::create('/services/'.$service->id.'/favorite', 'DELETE'),
            $service->id
        );

        $this->assertTrue($unfavorite->getData(true)['result']);
        $this->assertDatabaseMissing('service_favorit', [
            'user_id' => $this->testUser->id,
            'service_id' => $service->id,
        ]);

        // Menghapus lagi harus gagal dengan pesan CI yang benar.
        $again = app(PageController::class)->unfavorite(
            Request::create('/services/'.$service->id.'/favorite', 'DELETE'),
            $service->id
        );
        $this->assertFalse($again->getData(true)['result']);
    }

    public function test_static_page_props_and_unknown_slug(): void
    {
        $page = DB::table('page')->orderBy('id')->first();

        if ($page) {
            [$component, $props] = $this->inertia('site', [$page->slug]);
            $this->assertSame('guest/Page', $component);
            $this->assertSame($page->title, $props['page']['title'] ?? null);
            $this->assertSame($page->content, $props['page']['content'] ?? null);
        }

        $this->expectException(NotFoundHttpException::class);
        app(PageController::class)->site('zz-slug-tidak-ada');
    }

    /**
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    private function inertia(string $method, array $parameters = []): array
    {
        $request = Request::create('/guest-pages-test', 'GET', server: ['HTTP_X_INERTIA' => 'true']);

        $result = app(PageController::class)->{$method}(...$parameters);

        $this->assertInstanceOf(InertiaResponse::class, $result);

        $payload = $result->toResponse($request)->getData(true);

        return [$payload['component'] ?? null, $payload['props'] ?? []];
    }

    /**
     * Set website_config sementara lalu restore nilai lama di finally.
     *
     * @param array<string, string> $values
     */
    private function withWebsiteConfig(array $values, callable $callback): mixed
    {
        $original = [];

        foreach (array_keys($values) as $name) {
            $row = DB::table('website_config')
                ->where('name', $name)
                ->orderBy('id')
                ->first(['id', 'value']);

            $original[$name] = $row === null
                ? null
                : [
                    'id' => (int) $row->id,
                    'value' => $row->value === null ? null : (string) $row->value,
                ];
        }

        try {
            foreach ($values as $name => $value) {
                $existing = DB::table('website_config')
                    ->where('name', $name)
                    ->orderBy('id')
                    ->first(['id']);

                if ($existing !== null) {
                    DB::table('website_config')->where('id', $existing->id)->update(['value' => $value]);
                } else {
                    DB::table('website_config')->insert(['name' => $name, 'value' => $value]);
                }
            }

            return $callback();
        } finally {
            foreach ($original as $name => $snapshot) {
                if ($snapshot === null) {
                    DB::table('website_config')->where('name', $name)->delete();

                    continue;
                }

                DB::table('website_config')->where('name', $name)->update(['value' => $snapshot['value']]);

                if (! DB::table('website_config')->where('name', $name)->exists()) {
                    DB::table('website_config')->insert([
                        'id' => $snapshot['id'],
                        'name' => $name,
                        'value' => $snapshot['value'],
                    ]);
                }
            }
        }
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();

        $user = new User;
        $user->forceFill([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make('guest-pages-test-password'),
            'full_name' => 'Guest Pages Test',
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

    private function cleanupTestUser(): void
    {
        $userIds = DB::table('user')
            ->where('username', self::TEST_USERNAME)
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('service_favorit')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }
    }
}
