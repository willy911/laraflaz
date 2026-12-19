<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\CustomPriceController;
use App\Http\Controllers\Ajax\LegacyServiceAjaxController;
use App\Models\Admin;
use App\Models\CustomPrice;
use App\Models\Service;
use App\Models\User;
use App\Services\Order\OrderPlacementService;
use App\Services\Pricing\CustomPriceCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Uji harga khusus mode dinamis (diskon persen mengikuti service.price,
 * profit efektif mengikuti service.profit/provider) dan backward-compatibility
 * baris legacy price >= 0.
 *
 * WAJIB DB_DATABASE=fp_test_dev (guard proses + assert DATABASE()).
 * Semua baris uji disposable berawalan zz_cpd_* dan dibersihkan di
 * setUp/tearDown. Skema DB tidak diubah.
 */
class CustomPriceDiscountTest extends TestCase
{
    private const USER_PREFIX = 'zz_cpd_user_';

    private const ADMIN_USERNAME = 'zz_cpd_owner';

    private const SERVICE_PREFIX = 'zz_cpd_svc_';

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $serviceIds = [];

    /** @var list<int> */
    private array $customPriceIds = [];

    /** @var list<int> */
    private array $orderIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Custom price discount tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupAll();

        $this->actingAs($this->makeOwnerAdmin(), 'admin');
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupAll();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_calculator_encodes_decodes_and_computes_dynamic_effective_price_and_profit(): void
    {
        $calculator = new CustomPriceCalculator;

        // Encode diskon -> price negatif: diskon 0 -> -1, 10 -> -11, 100 -> -101.
        $this->assertSame(-1.0, $calculator->encodePrice(0.0));
        $this->assertSame(-11.0, $calculator->encodePrice(10.0));
        $this->assertSame(-101.0, $calculator->encodePrice(100.0));

        $this->assertTrue($calculator->isDynamicPrice(-1.0));
        $this->assertFalse($calculator->isDynamicPrice(0.0));
        $this->assertFalse($calculator->isDynamicPrice(1234.0));

        // Decode diskon = abs(price) - 1, clamp minimal 0.
        $this->assertSame(0.0, $calculator->decodeDiscountPercent(-1.0));
        $this->assertSame(10.0, $calculator->decodeDiscountPercent(-11.0));
        $this->assertSame(100.0, $calculator->decodeDiscountPercent(-101.0));
        $this->assertSame(0.0, $calculator->decodeDiscountPercent(500.0));
        $this->assertSame(0.0, $calculator->decodeDiscountPercent(-0.5));

        $service = new Service(['price' => 100000, 'profit' => 40000, 'max' => 1000]);
        $custom = new CustomPrice([
            'price' => $calculator->encodePrice(10),
            'profit' => 20000,
        ]);

        // Diskon 10%: gross = service.price 100000 (sudah termasuk profit
        // provider 40000) -> diskon 10000 -> harga akhir 90000, profit efektif
        // 40000 - 10000 = 30000 (storedProfit custom 20000 diabaikan).
        $effective = $calculator->effectiveForService($service, $custom);
        $this->assertTrue($effective['is_dynamic']);
        $this->assertEqualsWithDelta(10.0, $effective['discount_percent'], 0.0001);
        $this->assertEqualsWithDelta(10000.0, $effective['discount_amount'], 0.0001);
        $this->assertEqualsWithDelta(90000.0, $effective['price'], 0.0001);
        $this->assertEqualsWithDelta(30000.0, $effective['profit'], 0.0001);

        // service.price berubah -> diskon 10% = 20000 -> harga efektif 180000,
        // profit efektif 40000 - 20000 = 20000.
        $service->price = 200000;
        $changed = $calculator->effectiveForService($service, $custom);
        $this->assertEqualsWithDelta(180000.0, $changed['price'], 0.0001);
        $this->assertEqualsWithDelta(20000.0, $changed['profit'], 0.0001);

        // Legacy price >= 0 tetap override harga final tetap.
        $legacy = new CustomPrice(['price' => 1234, 'profit' => 999]);
        $legacyEffective = $calculator->effectiveForService($service, $legacy);
        $this->assertFalse($legacyEffective['is_dynamic']);
        $this->assertSame(0.0, $legacyEffective['discount_percent']);
        $this->assertEqualsWithDelta(1234.0, $legacyEffective['price'], 0.0001);
        $this->assertEqualsWithDelta(999.0, $legacyEffective['profit'], 0.0001);

        // Scaling quantity: max != 1 -> per 1000; max == 1 -> per unit.
        $service->price = 100000;
        [$priceQty, $profitQty] = $calculator->forQuantity($service, 500, $custom);
        $this->assertEqualsWithDelta(45000.0, $priceQty, 0.0001);
        $this->assertEqualsWithDelta(15000.0, $profitQty, 0.0001);

        $unitService = new Service(['price' => 100000, 'profit' => 40000, 'max' => 1]);
        [$unitPrice, $unitProfit] = $calculator->forQuantity($unitService, 3, $custom);
        $this->assertEqualsWithDelta(270000.0, $unitPrice, 0.0001);
        $this->assertEqualsWithDelta(90000.0, $unitProfit, 0.0001);
    }

    public function test_admin_controller_supports_dynamic_mode_and_legacy_backward_compatible_mode(): void
    {
        $user = $this->makeUser('admin_ctrl');
        $serviceA = $this->makeService(['price' => 100000, 'profit' => 40000]);
        $serviceB = $this->makeService(['price' => 250000, 'profit' => 50000]);

        $controller = app(CustomPriceController::class);

        // Store TANPA field diskon -> jalur legacy, simpan price/profit apa adanya.
        $legacyStore = $controller->store(Request::create('/admin/custom-prices', 'POST', [
            'user_id' => (int) $user->id,
            'service_id' => (int) $serviceB->id,
            'price' => 9876.54,
            'profit' => 123.45,
        ]));
        $this->assertSame(302, $legacyStore->getStatusCode());

        $legacyRow = DB::table('custom_price')
            ->where('user_id', $user->id)
            ->where('service_id', $serviceB->id)
            ->first();
        $this->assertNotNull($legacyRow);
        $this->customPriceIds[] = (int) $legacyRow->id;
        $this->assertEqualsWithDelta(9876.54, (float) $legacyRow->price, 0.001);
        $this->assertEqualsWithDelta(123.45, (float) $legacyRow->profit, 0.001);

        // Edit props baris legacy: mode fixed, diskon 0, harga akhir = override.
        $editLegacy = $controller->edit((int) $legacyRow->id)
            ->toResponse($this->inertiaRequest('/admin/custom-prices/'.$legacyRow->id.'/edit'))
            ->getData(true);
        $legacyProps = $editLegacy['props']['customPrice'] ?? [];
        $this->assertSame('fixed', $legacyProps['mode'] ?? null);
        $this->assertFalse($legacyProps['is_dynamic'] ?? null);
        $this->assertEqualsWithDelta(0.0, (float) ($legacyProps['discount_percent'] ?? -1), 0.001);
        $this->assertEqualsWithDelta(9876.54, (float) ($legacyProps['effective_price'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(250000.0, (float) ($legacyProps['service_price'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(200000.0, (float) ($legacyProps['api_price'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(50000.0, (float) ($legacyProps['profit_provider'] ?? 0), 0.001);

        // Update legacy tanpa diskon tetap menyimpan price apa adanya.
        $legacyUpdate = $controller->update(Request::create('/admin/custom-prices/'.$legacyRow->id, 'PUT', [
            'user_id' => (int) $user->id,
            'service_id' => (int) $serviceB->id,
            'price' => 8765.43,
            'profit' => 222.5,
        ]), (int) $legacyRow->id);
        $this->assertSame(302, $legacyUpdate->getStatusCode());
        $legacyUpdated = DB::table('custom_price')->where('id', $legacyRow->id)->first();
        $this->assertEqualsWithDelta(8765.43, (float) $legacyUpdated->price, 0.001);
        $this->assertEqualsWithDelta(222.5, (float) $legacyUpdated->profit, 0.001);

        // Store DENGAN diskon 10 tanpa profit -> price negatif -(10+1) = -11,
        // profit mengikuti service.profit (provider) = 40000.
        $dynamicStore = $controller->store(Request::create('/admin/custom-prices', 'POST', [
            'user_id' => (int) $user->id,
            'service_id' => (int) $serviceA->id,
            'discount' => 10,
        ]));
        $this->assertSame(302, $dynamicStore->getStatusCode());

        $dynamicRow = DB::table('custom_price')
            ->where('user_id', $user->id)
            ->where('service_id', $serviceA->id)
            ->first();
        $this->assertNotNull($dynamicRow);
        $this->customPriceIds[] = (int) $dynamicRow->id;
        $this->assertEqualsWithDelta(-11.0, (float) $dynamicRow->price, 0.001);
        $this->assertEqualsWithDelta(40000.0, (float) $dynamicRow->profit, 0.001);

        // Edit props mode dinamis: harga efektif 100000 * 0.9 = 90000,
        // profit efektif 40000 - 10000 = 30000, harga API 100000 - 40000 = 60000.
        $editDynamic = $controller->edit((int) $dynamicRow->id)
            ->toResponse($this->inertiaRequest('/admin/custom-prices/'.$dynamicRow->id.'/edit'))
            ->getData(true);
        $dynamicProps = $editDynamic['props']['customPrice'] ?? [];
        $this->assertSame('dynamic', $dynamicProps['mode'] ?? null);
        $this->assertTrue($dynamicProps['is_dynamic'] ?? false);
        $this->assertEqualsWithDelta(10.0, (float) ($dynamicProps['discount_percent'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(90000.0, (float) ($dynamicProps['effective_price'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(30000.0, (float) ($dynamicProps['effective_profit'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(60000.0, (float) ($dynamicProps['api_price'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(40000.0, (float) ($dynamicProps['profit_provider'] ?? 0), 0.001);

        // Opsi layanan untuk Form memuat harga jual, profit provider, dan base price.
        $serviceOptions = collect($editDynamic['props']['services'] ?? [])->keyBy('id');
        $optionA = $serviceOptions[(int) $serviceA->id] ?? [];
        $this->assertEqualsWithDelta(100000.0, (float) ($optionA['price'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(40000.0, (float) ($optionA['profit'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(60000.0, (float) ($optionA['base_price'] ?? 0), 0.001);
        $this->assertArrayHasKey('provider_name', $optionA);
        $this->assertArrayHasKey('provider_profit', $optionA);
        $this->assertArrayHasKey('provider_profit_type', $optionA);

        // Update via alias discount_percent (0) -> price -1, tetap mode dinamis.
        // Profit dari request diabaikan; tetap mengikuti service.profit = 40000.
        $dynamicUpdate = $controller->update(Request::create('/admin/custom-prices/'.$dynamicRow->id, 'PUT', [
            'user_id' => (int) $user->id,
            'service_id' => (int) $serviceA->id,
            'profit' => 999999,
            'discount_percent' => 0,
        ]), (int) $dynamicRow->id);
        $this->assertSame(302, $dynamicUpdate->getStatusCode());
        $dynamicUpdated = DB::table('custom_price')->where('id', $dynamicRow->id)->first();
        $this->assertEqualsWithDelta(-1.0, (float) $dynamicUpdated->price, 0.001);
        $this->assertEqualsWithDelta(40000.0, (float) $dynamicUpdated->profit, 0.001);

        // Index memuat kolom harga API/profit provider/diskon/harga akhir yang sesuai.
        $indexPayload = $controller->index($this->inertiaRequest('/admin/custom-prices'))
            ->toResponse($this->inertiaRequest('/admin/custom-prices'))
            ->getData(true);
        $items = collect($indexPayload['props']['customPrices']['data'] ?? [])->keyBy('id');
        $row = $items[(int) $dynamicRow->id] ?? null;
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(100000.0, (float) $row['service_price'], 0.001);
        $this->assertEqualsWithDelta(60000.0, (float) $row['api_price'], 0.001);
        $this->assertEqualsWithDelta(40000.0, (float) $row['profit_provider'], 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $row['discount_percent'], 0.001);
        $this->assertEqualsWithDelta(100000.0, (float) $row['effective_price'], 0.001);
        $this->assertEqualsWithDelta(40000.0, (float) $row['effective_profit'], 0.001);

        // Diskon di luar 0..100 ditolak.
        try {
            $controller->store(Request::create('/admin/custom-prices', 'POST', [
                'user_id' => (int) $user->id,
                'service_id' => (int) $serviceB->id,
                'discount' => 150,
            ]));
            $this->fail('Discount > 100 must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('discount', $exception->errors());
        }
    }

    public function test_order_and_legacy_ajax_endpoints_use_effective_custom_price_without_leaking_profit(): void
    {
        $user = $this->makeUser('order_ajax');
        $service = $this->makeService([
            'price' => 100000,
            'profit' => 40000,
            'min' => 1,
            'max' => 1000,
            'type' => 'Default',
            'description' => 'ZZ custom price discount description',
        ]);

        $calculator = app(CustomPriceCalculator::class);
        $this->makeCustomPrice(
            (int) $user->id,
            (int) $service->id,
            $calculator->encodePrice(10),
            40000,
        );

        // Order: harga efektif 90000/1000, qty 500 => 45000; profit 30000/1000 => 15000.
        $placement = app(OrderPlacementService::class);
        $order = $placement->place($user, [
            'service_id' => (int) $service->id,
            'target' => 'https://example.test/zz_cpd',
            'quantity' => 500,
            'ip_address' => '127.0.0.1',
        ], 'web');
        $this->orderIds[] = (int) $order->id;

        $orderRow = DB::table('order_list')->where('id', $order->id)->first();
        $this->assertNotNull($orderRow);
        $this->assertEqualsWithDelta(45000.0, (float) $orderRow->price, 0.001);
        $this->assertEqualsWithDelta(15000.0, (float) $orderRow->profit, 0.001);
        $balanceAfter = (float) DB::table('user')->where('id', $user->id)->value('balance');
        $this->assertEqualsWithDelta(1000000.0 - 45000.0, $balanceAfter, 0.001);

        // Endpoint AJAX legacy (user login) memakai harga efektif, tanpa profit.
        $this->actingAs($user, 'web');
        $controller = app(LegacyServiceAjaxController::class);
        $request = Request::create('/request/ajax-legacy-read', 'POST', [
            'id' => (string) $service->id,
            'service' => (string) $service->id,
            'category' => (string) $service->service_category_id,
            'quantity' => '1000',
        ]);
        $request->setUserResolver(fn (): User => $user);

        $search = $controller->search($request);
        $searchData = $search->getData(true);
        $this->assertSame('1', $searchData['msg']['is_custom_price']);
        $this->assertEquals(90000.0, (float) $searchData['msg']['price']);
        $this->assertStringContainsString('90.000', $searchData['msg']['description']);
        $this->assertStringNotContainsString('"profit"', $search->getContent());

        $detail = $controller->detail($request);
        $detailData = $detail->getData(true);
        $this->assertSame('1', $detailData['msg']['is_custom_price']);
        $this->assertEquals(90000.0, (float) $detailData['msg']['price']);
        $this->assertStringNotContainsString('"profit"', $detail->getContent());

        $price = $controller->price($request);
        $this->assertSame('90.000', $price->getData(true)['msg']);

        $list = $controller->list($request);
        $listData = $list->getData(true);
        $this->assertStringContainsString('Rp. 90.000', $listData['msg']);
        $this->assertStringNotContainsString('"profit"', $list->getContent());

        // service.price berubah -> diskon 10% => harga efektif 180000.
        DB::table('service')->where('id', $service->id)->update(['price' => 200000]);
        $service->refresh();

        $searchAfter = $controller->search($request);
        $this->assertEquals(180000.0, (float) $searchAfter->getData(true)['msg']['price']);

        $priceAfter = $controller->price($request);
        $this->assertSame('180.000', $priceAfter->getData(true)['msg']);
    }

    private function inertiaRequest(string $uri): Request
    {
        return Request::create($uri, 'GET', server: ['HTTP_X_INERTIA' => 'true']);
    }

    private function makeOwnerAdmin(): Admin
    {
        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Custom Price Discount Test Owner',
            'level' => 'owner',
        ]);

        return Admin::query()->where('username', self::ADMIN_USERNAME)->firstOrFail();
    }

    private function makeUser(string $suffix): User
    {
        $username = self::USER_PREFIX.$suffix;
        $id = DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(16)),
            'full_name' => 'ZZ Custom Price Discount Test',
            'email' => $username.'@example.test',
            'balance' => 1000000,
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
        $this->userIds[] = (int) $id;

        return User::query()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeService(array $overrides = []): Service
    {
        $categoryId = (int) DB::table('service_category')->orderBy('id')->value('id');
        $this->assertGreaterThan(0, $categoryId, 'fp_test_dev must have a service_category row.');

        $apiId = (int) DB::table('api')->where('is_manual', 1)->orderBy('id')->value('id');
        $this->assertGreaterThan(0, $apiId, 'fp_test_dev must have a manual api row.');

        $defaults = [
            'service_category_id' => $categoryId,
            'api_id' => $apiId,
            'api_service_id' => 0,
            'name' => self::SERVICE_PREFIX.Str::lower(Str::random(10)),
            'description' => 'ZZ custom price discount test service',
            'price' => 100000,
            'profit' => 40000,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 1000,
            'status' => 1,
            'api' => 1,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 1,
            'type' => 'Default',
            'time' => '1 minute',
            'updated_at' => now(),
        ];

        $id = DB::table('service')->insertGetId(array_merge($defaults, $overrides));
        $this->serviceIds[] = (int) $id;

        return Service::query()->findOrFail($id);
    }

    private function makeCustomPrice(int $userId, int $serviceId, float $price, float $profit): CustomPrice
    {
        $id = DB::table('custom_price')->insertGetId([
            'user_id' => $userId,
            'service_id' => $serviceId,
            'price' => $price,
            'profit' => $profit,
        ]);
        $this->customPriceIds[] = (int) $id;

        return CustomPrice::query()->findOrFail($id);
    }

    private function cleanupAll(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::USER_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $serviceIds = DB::table('service')
            ->where('name', 'like', self::SERVICE_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $userIds = array_values(array_unique(array_merge($userIds, $this->userIds)));
        $serviceIds = array_values(array_unique(array_merge($serviceIds, $this->serviceIds)));

        if ($this->orderIds !== []) {
            DB::table('order_list')->whereIn('id', $this->orderIds)->delete();
        }

        if ($userIds !== []) {
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        }

        if ($this->customPriceIds !== []) {
            DB::table('custom_price')->whereIn('id', $this->customPriceIds)->delete();
        }

        if ($userIds !== [] || $serviceIds !== []) {
            DB::table('custom_price')->where(function ($query) use ($userIds, $serviceIds): void {
                if ($userIds !== []) {
                    $query->whereIn('user_id', $userIds);
                }
                if ($serviceIds !== []) {
                    $userIds !== [] ? $query->orWhereIn('service_id', $serviceIds) : $query->whereIn('service_id', $serviceIds);
                }
            })->delete();
        }

        if ($userIds !== []) {
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        if ($serviceIds !== []) {
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();

        $this->userIds = [];
        $this->serviceIds = [];
        $this->customPriceIds = [];
        $this->orderIds = [];
    }
}
