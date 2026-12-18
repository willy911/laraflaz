<?php

namespace Tests\Feature;

use App\Http\Controllers\Ajax\LegacyDepositMethodAjaxController;
use App\Http\Controllers\Ajax\LegacyServiceAjaxController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji porting AJAX baca CI request/Category::list, request/Service::*
 * dan request/Methode_deposit::* dengan memanggil controller langsung.
 *
 * WAJIB DB_DATABASE=fp_test_dev (guard proses + assert DATABASE()).
 * Test hanya membaca data nyata (service/deposit_method aktif) dan membuat
 * user+custom_price disposable berawalan "zz_ajaxlegacy" yang selalu
 * dibersihkan di tearDown/tearDown cleanup di setUp.
 *
 * Auth mengikuti CI: Category/Service publik (diuji sebagai guest),
 * Methode_deposit wajib login (diuji dengan actingAs user disposable,
 * dan juga diuji guest ditolak).
 */
class AjaxLegacyReadTest extends TestCase
{
    private const USERNAME = 'zz_ajaxlegacy_user';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('AjaxLegacy tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['service', 'service_category', 'deposit_method', 'deposit_methode_param', 'user', 'custom_price', 'service_favorit', 'service_stats_cache'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped("AjaxLegacy tests require the fp_test_dev {$table} table.");
            }
        }

        $this->cleanupDisposableData();
        $this->user = $this->makeUser();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_service_search_detail_price_and_description_as_guest_contain_ci_fields_without_sensitive_data(): void
    {
        $service = $this->activeServiceWithDescription();
        $this->assertNotNull($service, 'fp_test_dev must have an active service with a description.');

        $controller = app(LegacyServiceAjaxController::class);

        // CI Service::search (guest boleh)
        $search = $controller->search($this->guestRequest('POST', ['id' => $service->id]));
        $searchData = $search->getData(true);
        $this->assertSame(200, $search->getStatusCode());
        $this->assertArrayHasKey('msg', $searchData);
        foreach (['category', 'id', 'name', 'type', 'is_custom_price', 'price', 'min', 'max', 'description', 'time', 'is_refill', 'is_cancel'] as $key) {
            $this->assertArrayHasKey($key, $searchData['msg'], "search msg must contain {$key}.");
        }
        $this->assertSame((int) $service->id, $searchData['msg']['id']);
        $this->assertSame('0', $searchData['msg']['is_custom_price']);
        $this->assertSame(number_format((float) $service->price, 0, '.', '.'), $searchData['msg']['price']);
        $this->assertStringContainsString('Harga : Rp. ', $searchData['msg']['description']);
        $this->assertStringContainsString(nl2br((string) $service->description), $searchData['msg']['description']);
        $this->assertNoSensitiveFields($search->getContent());

        // CI Service::detail (POST service)
        $detail = $controller->detail($this->guestRequest('POST', ['service' => $service->id]));
        $detailData = $detail->getData(true);
        $this->assertArrayHasKey('msg', $detailData);
        foreach (['type', 'is_custom_price', 'price', 'min', 'max', 'description', 'time'] as $key) {
            $this->assertArrayHasKey($key, $detailData['msg'], "detail msg must contain {$key}.");
        }
        $this->assertSame('Min :'.(int) $service->min, $detailData['msg']['min']);
        $this->assertSame('Max :'.(int) $service->max, $detailData['msg']['max']);
        $this->assertStringContainsString('Deskripsi :', $detailData['msg']['description']);
        $this->assertNoSensitiveFields($detail->getContent());

        // CI Service::price (POST service + quantity)
        $price = $controller->price($this->guestRequest('POST', ['service' => $service->id, 'quantity' => 1000]));
        $expected = number_format(round(((float) $service->price / 1000) * 1000), 0, ',', '.');
        $this->assertSame($expected, $price->getData(true)['msg']);
        $this->assertNoSensitiveFields($price->getContent());

        // CI Service::service_description/{id}
        $description = $controller->serviceDescription($this->guestRequest('GET', ['id' => $service->id]));
        $descriptionData = $description->getData(true);
        $this->assertArrayHasKey('msg', $descriptionData);
        $this->assertArrayHasKey('html', $descriptionData);
        $this->assertSame((int) $service->id, $descriptionData['msg']['id']);
        $this->assertStringContainsString(
            mb_substr(trim((string) $service->description), 0, 12),
            $descriptionData['html']
        );
        $this->assertStringContainsString('Note', $descriptionData['html']);
        $this->assertStringContainsString('Statistik Pesanan', $descriptionData['html']);
        $this->assertNoSensitiveFields($description->getContent());
    }

    public function test_service_price_list_and_list_as_guest(): void
    {
        $service = $this->activeServiceWithDescription();
        $this->assertNotNull($service);

        $controller = app(LegacyServiceAjaxController::class);

        // CI Service::price_list dengan filter satu kategori nyata
        $priceList = $controller->priceList($this->guestRequest('POST', ['category' => $service->service_category_id]));
        $priceListData = $priceList->getData(true);
        $this->assertArrayHasKey('service', $priceListData);
        $this->assertArrayHasKey('service_category', $priceListData);
        $this->assertNotEmpty($priceListData['service_category']);
        $category = $priceListData['service_category'][0];
        foreach (['id', 'name', 'count'] as $key) {
            $this->assertArrayHasKey($key, $category, "priceList service_category must contain {$key}.");
        }
        $this->assertSame((int) $service->service_category_id, $category['id']);
        $this->assertNotEmpty($priceListData['service'][0], 'priceList must contain an active service in the category.');
        foreach (['id', 'name', 'price', 'min', 'max', 'time', 'category_name'] as $key) {
            $this->assertArrayHasKey($key, $priceListData['service'][0][0], "priceList service row must contain {$key}.");
        }
        $this->assertNoSensitiveFields($priceList->getContent());

        // CI Service::list (POST category)
        $list = $controller->list($this->guestRequest('POST', ['category' => $service->service_category_id]));
        $listData = $list->getData(true);
        $this->assertArrayHasKey('msg', $listData);
        $this->assertStringContainsString('<option value="">Pilih...</option>', $listData['msg']);
        $this->assertStringContainsString('ID: '.(int) $service->id, $listData['msg']);
        $this->assertNoSensitiveFields($list->getContent());

        // Cabang favorit untuk guest: CI selalu kosong (user_id = false)
        $favorite = $controller->list($this->guestRequest('POST', [
            'category' => $service->service_category_id,
            'is_favorite' => '1',
        ]));
        $this->assertSame(
            '<option value="">Layanan tidak tersedia.</option>',
            $favorite->getData(true)['msg']
        );
    }

    public function test_category_list_and_missing_or_invalid_service_responses_match_ci(): void
    {
        $service = $this->activeServiceWithDescription();
        $this->assertNotNull($service);

        $controller = app(LegacyServiceAjaxController::class);

        // CI Category::list (POST category='') -> semua kategori berlayanan aktif
        $categories = $controller->categoryList($this->guestRequest('POST', ['category' => '']));
        $categoriesData = $categories->getData(true);
        $this->assertArrayHasKey('msg', $categoriesData);
        $this->assertStringContainsString('<option value="">Pilih...</option>', $categoriesData['msg']);
        $this->assertStringContainsString('<option value="'.(int) $service->service_category_id.'">', $categoriesData['msg']);

        // Non-POST: CI Category::list tidak mengeluarkan output; Laravel
        // menulis JsonResponse null sebagai body '{}'.
        $nonPost = $controller->categoryList($this->guestRequest('GET', ['category' => '']));
        $this->assertSame('{}', $nonPost->getContent());

        $missingId = ((int) DB::table('service')->max('id')) + 1;

        // search id tidak ada
        $searchMissing = $controller->search($this->guestRequest('POST', ['id' => $missingId]));
        $this->assertSame('Deskripsi layanan.', $searchMissing->getData(true)['msg']['description']);
        $this->assertSame(0, $searchMissing->getData(true)['msg']['price']);

        // search/detail tanpa POST -> 'Invalid request.'
        $searchInvalid = $controller->search($this->guestRequest('GET'));
        $this->assertSame('Invalid request.', $searchInvalid->getData(true)['msg']['description']);
        $detailInvalid = $controller->detail($this->guestRequest('GET'));
        $this->assertSame('Invalid request.', $detailInvalid->getData(true)['msg']['description']);
        $this->assertSame(0, $detailInvalid->getData(true)['msg']['min']);

        // detail service tidak ada
        $detailMissing = $controller->detail($this->guestRequest('POST', ['service' => $missingId]));
        $this->assertSame('Deskripsi layanan.', $detailMissing->getData(true)['msg']['description']);

        // service_description id tidak ada -> respons CI 'Not found'
        $descriptionMissing = $controller->serviceDescription($this->guestRequest('GET', ['id' => $missingId]));
        $this->assertStringContainsString('Not found', $descriptionMissing->getContent());

        // price service tidak ada -> msg '0'
        $priceMissing = $controller->price($this->guestRequest('POST', ['service' => $missingId, 'quantity' => 1000]));
        $this->assertSame('0', $priceMissing->getData(true)['msg']);
    }

    public function test_custom_price_applies_for_logged_in_user_in_search_detail_and_price(): void
    {
        $service = $this->activeServiceWithDescription();
        $this->assertNotNull($service);

        $customPrice = 1234;
        DB::table('custom_price')->insert([
            'user_id' => $this->user->id,
            'service_id' => $service->id,
            'price' => $customPrice,
            'profit' => 999,
        ]);

        $this->actingAs($this->user, 'web');
        $request = $this->makeRequest('POST', ['id' => (string) $service->id, 'service' => (string) $service->id, 'quantity' => '1000']);

        $controller = app(LegacyServiceAjaxController::class);

        $search = $controller->search($request);
        $this->assertSame('1', $search->getData(true)['msg']['is_custom_price']);
        $this->assertEquals($customPrice, $search->getData(true)['msg']['price']);
        $this->assertNoSensitiveFields($search->getContent());

        $detail = $controller->detail($request);
        $this->assertSame('1', $detail->getData(true)['msg']['is_custom_price']);
        $this->assertEquals($customPrice, $detail->getData(true)['msg']['price']);
        $this->assertNoSensitiveFields($detail->getContent());

        $price = $controller->price($request);
        $this->assertSame(
            number_format(round(($customPrice / 1000) * 1000), 0, ',', '.'),
            $price->getData(true)['msg']
        );
    }

    public function test_deposit_method_list_detail_get_balance_shapes_match_ci_when_logged_in(): void
    {
        $method = DB::table('deposit_method')
            ->where('status', 1)
            ->whereIn('type', ['auto', 'manual'])
            ->orderBy('id')
            ->first();
        $this->assertNotNull($method, 'fp_test_dev must have an active auto/manual deposit method.');

        $this->actingAs($this->user, 'web');
        $controller = app(LegacyDepositMethodAjaxController::class);

        // CI Methode_deposit::list
        $list = $controller->list($this->makeRequest('POST', [
            'type' => $method->type,
            'category' => $method->category,
        ]));
        $listData = $list->getData(true);
        $this->assertArrayHasKey('msg', $listData);
        $this->assertStringContainsString('id="method-'.(int) $method->id.'"', $listData['msg']);
        $this->assertStringContainsString(e((string) $method->name), $listData['msg']);
        $this->assertNoSensitiveFields($list->getContent());

        // Combo tidak tersedia -> msg cabang kosong CI
        $emptyList = $controller->list($this->makeRequest('POST', [
            'type' => 'manual',
            'category' => 'usd',
        ]));
        $this->assertSame(
            '<div class="col-12"><p>Metode pembayaran tidak tersedia.</p></div>',
            $emptyList->getData(true)['msg']
        );

        // Type/category di luar whitelist -> pesan exit CI
        $invalidList = $controller->list($this->makeRequest('POST', [
            'type' => 'direct',
            'category' => 'bank',
        ]));
        $this->assertSame('No direct script access allowed', $invalidList->getData(true)['msg']);

        // CI Methode_deposit::detail
        $detail = $controller->detail($this->makeRequest('POST', ['method' => (string) $method->id]));
        $detailData = $detail->getData(true);
        $this->assertArrayHasKey('msg', $detailData);
        $this->assertSame('Rp '.number_format((float) $method->min_deposit, 0, '.', '.'), $detailData['msg']['min_deposit']);
        $this->assertArrayHasKey('detail', $detailData['msg']);
        $this->assertNoSensitiveFields($detail->getContent());

        // detail metode tidak ada -> hanya min_deposit '0' (tanpa kunci detail)
        $missingId = ((int) DB::table('deposit_method')->max('id')) + 1;
        $detailMissing = $controller->detail($this->makeRequest('POST', ['method' => (string) $missingId]));
        $this->assertSame(['min_deposit' => '0'], $detailMissing->getData(true)['msg']);

        // CI Methode_deposit::get_balance: hitung ulang rate bertingkat lokal
        $amount = 10000;
        $expectedRate = (float) $method->rate;
        $params = DB::table('deposit_methode_param')->where('methode_id', $method->id)->get();
        foreach ($params as $param) {
            if ($amount >= $param->pertama && $amount <= $param->kedua) {
                $expectedRate = (float) $param->rate_key;
                break;
            }
        }
        $balance = $controller->getBalance($this->makeRequest('POST', [
            'method' => (string) $method->id,
            'amount' => (string) $amount,
        ]));
        $this->assertEquals(round($expectedRate * $amount), $balance->getData(true)['msg']);
        $this->assertNoSensitiveFields($balance->getContent());

        // get_balance metode tidak ada -> msg 0
        $balanceMissing = $controller->getBalance($this->makeRequest('POST', [
            'method' => (string) $missingId,
            'amount' => '10000',
        ]));
        $this->assertSame(0, $balanceMissing->getData(true)['msg']);

        // get_balance amount non-numerik -> pesan exit CI
        $balanceInvalid = $controller->getBalance($this->makeRequest('POST', [
            'method' => (string) $method->id,
            'amount' => 'bukan-angka',
        ]));
        $this->assertSame('No direct script access allowed', $balanceInvalid->getData(true)['msg']);
    }

    public function test_deposit_method_endpoints_reject_guest_like_ci(): void
    {
        $method = DB::table('deposit_method')
            ->where('status', 1)
            ->whereIn('type', ['auto', 'manual'])
            ->orderBy('id')
            ->first();
        $this->assertNotNull($method);

        $controller = app(LegacyDepositMethodAjaxController::class);

        $list = $controller->list($this->guestRequest('POST', [
            'type' => $method->type,
            'category' => $method->category,
        ]));
        $this->assertSame(401, $list->getStatusCode());
        $this->assertSame('No direct script access allowed', $list->getData(true)['msg']);
        $this->assertStringNotContainsString((string) $method->name, $list->getContent());

        $detail = $controller->detail($this->guestRequest('POST', ['method' => (string) $method->id]));
        $this->assertSame(401, $detail->getStatusCode());
        $this->assertSame('No direct script access allowed', $detail->getData(true)['msg']);

        $balance = $controller->getBalance($this->guestRequest('POST', [
            'method' => (string) $method->id,
            'amount' => '10000',
        ]));
        $this->assertSame(401, $balance->getStatusCode());
        $this->assertSame('No direct script access allowed', $balance->getData(true)['msg']);
    }

    public function test_service_description_average_time_prefers_stats_cache_over_service_time(): void
    {
        $candidate = DB::table('service')
            ->join('service_stats_cache', 'service_stats_cache.service_id', '=', 'service.id')
            ->where('service.status', 1)
            ->whereNotNull('service_stats_cache.average_time_text')
            ->where('service_stats_cache.average_time_text', '<>', '')
            ->where(function ($query): void {
                $query->whereNull('service.time')
                    ->orWhereColumn('service_stats_cache.average_time_text', '<>', 'service.time');
            })
            ->select([
                'service.id',
                'service.time',
                'service_stats_cache.average_time_text',
            ])
            ->orderBy('service.id')
            ->first();

        if (! $candidate) {
            $this->markTestSkipped('fp_test_dev has no active service with a non-empty stats cache average_time_text differing from service.time.');
        }

        $expected = (string) $candidate->average_time_text;
        $controller = app(LegacyServiceAjaxController::class);

        $response = $controller->serviceDescription($this->guestRequest('GET', ['id' => $candidate->id]));
        $data = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($expected, $data['msg']['average_time']);
        $this->assertSame($expected, $data['msg']['time']);
        $this->assertMatchesRegularExpression(
            '/Average Time<\/th>\s*<td>'.preg_quote($expected, '/').'<\/td>\s*<\/tr>\s*<\/table>/',
            $data['html'],
            'Baris Average Time terakhir pada html harus memakai average_time_text dari cache.'
        );

        $this->assertNotSame((string) $candidate->time, $expected);
        $this->assertNoSensitiveFields($response->getContent());
    }

    public function test_service_description_average_time_falls_back_to_service_time_without_cache(): void
    {
        $candidate = DB::table('service')
            ->leftJoin('service_stats_cache', 'service_stats_cache.service_id', '=', 'service.id')
            ->where('service.status', 1)
            ->whereNotNull('service.time')
            ->where('service.time', '<>', '')
            ->where(function ($query): void {
                $query->whereNull('service_stats_cache.service_id')
                    ->orWhereNull('service_stats_cache.average_time_text')
                    ->orWhere('service_stats_cache.average_time_text', '');
            })
            ->select([
                'service.id',
                'service.time',
            ])
            ->orderBy('service.id')
            ->first();

        if (! $candidate) {
            $this->markTestSkipped('fp_test_dev has no active service with empty/missing stats cache to test service.time fallback.');
        }

        $expected = (string) $candidate->time;
        $controller = app(LegacyServiceAjaxController::class);

        $response = $controller->serviceDescription($this->guestRequest('GET', ['id' => $candidate->id]));
        $data = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($expected, $data['msg']['average_time']);
        $this->assertSame($expected, $data['msg']['time']);
        $this->assertMatchesRegularExpression(
            '/Average Time<\/th>\s*<td>'.preg_quote($expected, '/').'<\/td>\s*<\/tr>\s*<\/table>/',
            $data['html']
        );
        $this->assertNoSensitiveFields($response->getContent());
    }

    private function activeServiceWithDescription(): ?object
    {
        return DB::table('service')
            ->where('status', 1)
            ->whereNotNull('description')
            ->where('description', '<>', '')
            ->where('price', '>', 0)
            ->orderBy('id')
            ->first();
    }

    private function assertNoSensitiveFields(string $content): void
    {
        $this->assertStringNotContainsString('"profit"', $content);
        $this->assertStringNotContainsString('api_id', $content);
        $this->assertStringNotContainsString('api_service_id', $content);
        $this->assertStringNotContainsString('custom_profit', $content);
        $this->assertStringNotContainsString('payment_gateway', $content);
    }

    private function guestRequest(string $method, array $parameters = []): Request
    {
        return $this->makeRequest($method, $parameters, guest: true);
    }

    private function makeRequest(string $method, array $parameters = [], bool $guest = false): Request
    {
        $request = Request::create('/request/ajax-legacy-read', $method, $parameters);

        if (! $guest) {
            $request->setUserResolver(fn (): User => $this->user);
        }

        return $request;
    }

    private function makeUser(): User
    {
        $id = DB::table('user')->insertGetId([
            'username' => self::USERNAME,
            'password' => Hash::make(Str::random(16)),
            'full_name' => 'Ajax Legacy Test',
            'email' => self::USERNAME.'@example.test',
            'balance' => 1000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'verification_key' => Str::random(40),
            'is_verif' => 1,
            'pin' => 0,
            'whitelist_ip' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function cleanupDisposableData(): void
    {
        $ids = DB::table('user')->where('username', self::USERNAME)->pluck('id')->all();

        if ($ids !== []) {
            DB::table('custom_price')->whereIn('user_id', $ids)->delete();
            DB::table('user')->whereIn('id', $ids)->delete();
        }
    }
}
