<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Rest\V1\DepositController;
use App\Http\Controllers\Api\Rest\V1\OrderController;
use App\Http\Controllers\Api\Rest\V1\ProfileController;
use App\Http\Controllers\Api\Rest\V1\ServiceController;
use App\Http\Middleware\ApiKeyAuth;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Throwable;

/**
 * Uji REST API v1 (middleware ApiKeyAuth + controller Rest\V1) secara
 * terisolasi: controller dan middleware dipanggil langsung, route TIDAK
 * ditembus (wiring routes/api.php adalah tugas mandor).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — tidak pernah menulis
 * ke database lain. User disposable `zz_rest_test*` dibuat per test beserta
 * seluruh jejak tulisnya dan dibersihkan total di tearDown (terverifikasi
 * 0 sisa). Provider/gateway dipanggil aktif dengan respons HTTP di-fake
 * deterministik via Http::fake().
 */
class RestApiV1Test extends TestCase
{
    private const USERNAME_PREFIX = 'zz_rest_test';

    private const CANCEL_FAILED = 'Gagal Melakukan Permintaan cancel (Waktu cancel Sebelumnya Belum Selesai)';

    private const REFILL_FAILED = 'Gagal Melakukan Permintaan Refill (Waktu Refill Sebelumnya Belum Selesai)';

    private ?User $testUser = null;

    private ?User $otherUser = null;

    private int $fakeSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Rest API v1 tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'service', 'service_category', 'order_list', 'deposit', 'deposit_method', 'cancel_list', 'refill_list', 'log_balance_usage'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Rest API v1 tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        $this->fakeSequence = 0;

        // Provider/gateway dipanggil aktif: semua respons di-fake deterministik.
        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, 'flazpay.id')) {
                return Http::response([
                    'status' => true,
                    'data' => ['unique_code' => 'zz-dep-'.Str::lower(Str::random(8))],
                ], 200);
            }

            $this->fakeSequence++;

            return Http::response([
                'order' => 'zz-ord-'.$this->fakeSequence,
                'refill' => 'zz-ref-'.$this->fakeSequence,
                'cancel' => 'zz-can-'.$this->fakeSequence,
                'status' => 'Completed',
                'start_count' => 10,
                'remains' => 0,
            ], 200);
        });

        $this->cleanupTestUsers();
        $this->testUser = $this->makeTestUser('main', 1000000000.0);
        $this->otherUser = $this->makeTestUser('other', 0.0);
    }

    protected function tearDown(): void
    {
        $remaining = null;

        try {
            $this->cleanupTestUsers();

            if (env('DB_DATABASE') === 'fp_test_dev') {
                try {
                    $remaining = DB::table('user')
                        ->where('username', 'like', self::USERNAME_PREFIX . '%')
                        ->count();
                } catch (Throwable) {
                    $remaining = null;
                }
            }
        } finally {
            $this->testUser = null;
            $this->otherUser = null;

            if ($remaining !== null) {
                $this->assertSame(0, $remaining, 'Cleanup must leave zero zz_rest_test users.');
            }

            parent::tearDown();
        }
    }

    public function test_middleware_rejects_missing_or_wrong_key_and_accepts_bearer_and_x_api_key(): void
    {
        $middleware = new ApiKeyAuth;

        // Tanpa header sama sekali -> 401, $next tidak dipanggil.
        $called = false;
        $response = $middleware->handle($this->middlewareRequest([]), function ($request) use (&$called) {
            $called = true;

            return response()->json(['ok' => true]);
        });
        $this->assertFalse($called);
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(['message' => 'Unauthenticated.'], $this->decode($response));

        // Bearer salah -> 401.
        $called = false;
        $response = $middleware->handle(
            $this->middlewareRequest(['Authorization' => 'Bearer zz-invalid-api-key']),
            function ($request) use (&$called) {
                $called = true;

                return response()->json(['ok' => true]);
            }
        );
        $this->assertFalse($called);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(['message' => 'Unauthenticated.'], $this->decode($response));

        // X-Api-Key salah -> 401.
        $response = $middleware->handle(
            $this->middlewareRequest(['X-Api-Key' => 'zz-invalid-api-key']),
            fn () => response()->json(['ok' => true])
        );
        $this->assertSame(401, $response->getStatusCode());

        // User berstatus non-aktif ditolak walau api_key benar.
        DB::table('user')->where('id', $this->otherUser->id)->update(['status' => 0]);
        try {
            $response = $middleware->handle(
                $this->middlewareRequest(['Authorization' => 'Bearer ' . $this->otherUser->api_key]),
                fn () => response()->json(['ok' => true])
            );
            $this->assertSame(401, $response->getStatusCode());
        } finally {
            DB::table('user')->where('id', $this->otherUser->id)->update(['status' => 1]);
        }

        // Bearer benar -> lanjut, user teresolve ke user yang cocok.
        $resolved = null;
        $response = $middleware->handle(
            $this->middlewareRequest(['Authorization' => 'Bearer ' . $this->testUser->api_key]),
            function ($request) use (&$resolved) {
                $resolved = $request->user();

                return response()->json(['ok' => true]);
            }
        );
        $this->assertSame(200, $response->getStatusCode());
        $this->assertInstanceOf(User::class, $resolved);
        $this->assertSame($this->testUser->id, (int) $resolved->id);

        // X-Api-Key benar -> lanjut.
        $resolved = null;
        $response = $middleware->handle(
            $this->middlewareRequest(['X-Api-Key' => (string) $this->testUser->api_key]),
            function ($request) use (&$resolved) {
                $resolved = $request->user();

                return response()->json(['ok' => true]);
            }
        );
        $this->assertSame(200, $response->getStatusCode());
        $this->assertInstanceOf(User::class, $resolved);
        $this->assertSame($this->testUser->id, (int) $resolved->id);
    }

    public function test_profile_returns_safe_fields_without_secrets(): void
    {
        $response = app(ProfileController::class)->show($this->requestFor($this->testUser));

        $this->assertSame(200, $response->getStatusCode());

        $payload = $this->decode($response);
        $this->assertArrayHasKey('data', $payload);
        $data = $payload['data'];

        $this->assertEqualsCanonicalizing(
            ['id', 'username', 'full_name', 'email', 'balance', 'level', 'whatsapp_number'],
            array_keys($data)
        );
        $this->assertSame($this->testUser->id, $data['id']);
        $this->assertSame($this->testUser->username, $data['username']);
        $this->assertSame($this->testUser->email, $data['email']);

        foreach (['password', 'pin', 'api_key', 'secret_key', 'token', 'log_token', 'remember_token'] as $secretKey) {
            $this->assertArrayNotHasKey($secretKey, $data);
        }

        $raw = (string) $response->getContent();
        $this->assertStringNotContainsString((string) $this->testUser->api_key, $raw);
        $this->assertStringNotContainsString((string) $this->testUser->password, $raw);
    }

    public function test_services_index_envelope_meta_search_and_category_filter(): void
    {
        $controller = app(ServiceController::class);

        // Default: envelope data+meta, per_page default 50.
        $response = $controller->index($this->requestFor($this->testUser));
        $this->assertSame(200, $response->getStatusCode());

        $payload = $this->decode($response);
        $this->assertArrayHasKey('data', $payload);
        $this->assertArrayHasKey('meta', $payload);
        $this->assertEqualsCanonicalizing(
            ['current_page', 'last_page', 'per_page', 'total'],
            array_keys($payload['meta'])
        );
        $this->assertSame(50, $payload['meta']['per_page']);
        $this->assertGreaterThan(0, $payload['meta']['total']);
        $this->assertCount(min(50, (int) $payload['meta']['total']), $payload['data']);

        if ($payload['data'] !== []) {
            $this->assertEqualsCanonicalizing(
                ['id', 'name', 'category_name', 'price', 'min', 'max', 'type', 'is_refill', 'is_cancel', 'description'],
                array_keys($payload['data'][0])
            );
            $this->assertIsBool($payload['data'][0]['is_refill']);
            $this->assertIsBool($payload['data'][0]['is_cancel']);
        }

        // per_page di-clamp ke maksimum 100.
        $clamped = $this->decode($controller->index(
            $this->requestFor($this->testUser, 'GET', '/api/v1/services', ['per_page' => 500])
        ));
        $this->assertSame(100, $clamped['meta']['per_page']);

        $sample = Service::query()->where('status', 1)->orderBy('id')->first();
        $this->assertNotNull($sample, 'fp_test_dev must have an active service.');

        // Search (nama LIKE).
        $needle = $this->searchNeedle((string) $sample->name);
        $this->assertNotSame('', $needle);

        $searchPayload = $this->decode($controller->index(
            $this->requestFor($this->testUser, 'GET', '/api/v1/services', ['search' => $needle, 'per_page' => 100])
        ));
        $ids = array_column($searchPayload['data'], 'id');
        $this->assertContains((int) $sample->id, $ids);
        foreach ($searchPayload['data'] as $item) {
            $this->assertStringContainsStringIgnoringCase($needle, (string) $item['name']);
        }

        // Filter category_id numerik.
        if ((int) $sample->service_category_id > 0) {
            $categoryName = DB::table('service_category')
                ->where('id', $sample->service_category_id)
                ->value('name');

            $categoryPayload = $this->decode($controller->index(
                $this->requestFor($this->testUser, 'GET', '/api/v1/services', [
                    'category_id' => $sample->service_category_id,
                    'per_page' => 100,
                ])
            ));
            $this->assertContains((int) $sample->id, array_column($categoryPayload['data'], 'id'));
            foreach ($categoryPayload['data'] as $item) {
                $this->assertSame($categoryName !== null ? (string) $categoryName : null, $item['category_name']);
            }
        }

        // field sensitif tidak pernah ikut.
        $this->assertStringNotContainsString('api_service_id', (string) $response->getContent());
    }

    public function test_service_show_active_and_missing_returns_404(): void
    {
        $controller = app(ServiceController::class);
        $sample = Service::query()->where('status', 1)->orderBy('id')->first();
        $this->assertNotNull($sample, 'fp_test_dev must have an active service.');

        $response = $controller->show($this->requestFor($this->testUser), $sample->id);
        $this->assertSame(200, $response->getStatusCode());
        $data = $this->decode($response)['data'] ?? null;
        $this->assertIsArray($data);
        $this->assertSame((int) $sample->id, $data['id']);
        $this->assertSame((string) $sample->name, $data['name']);

        $missingId = ((int) DB::table('service')->max('id')) + 100000;
        $missing = $controller->show($this->requestFor($this->testUser), $missingId);
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame(['message' => 'Data tidak ditemukan.'], $this->decode($missing));
    }

    public function test_order_store_201_calls_provider_and_exact_balance_debit(): void
    {
        $service = $this->placeableService();
        if (! $service) {
            $this->markTestSkipped('fp_test_dev has no placeable active API service with positive price.');
        }

        $quantity = $this->quantityFor($service);
        $target = 'https://example.test/zz_rest_' . Str::lower(Str::random(8));
        $balanceBefore = (float) DB::table('user')->where('id', $this->testUser->id)->value('balance');

        $response = app(OrderController::class)->store($this->requestFor($this->testUser, 'POST', '/api/v1/orders', [
            'service_id' => $service->id,
            'target' => $target,
            'quantity' => $quantity,
        ]));

        $this->assertSame(201, $response->getStatusCode());

        $payload = $this->decode($response);
        $this->assertArrayHasKey('data', $payload);
        $data = $payload['data'];
        $this->assertEqualsCanonicalizing(
            ['id', 'service_id', 'target', 'quantity', 'price', 'status', 'created_at'],
            array_keys($data)
        );

        $orderId = (int) $data['id'];
        $this->assertGreaterThan(0, $orderId);
        $this->assertSame((int) $service->id, $data['service_id']);
        $this->assertSame($target, $data['target']);
        $this->assertSame($quantity, $data['quantity']);
        $this->assertGreaterThan(0, (float) $data['price']);

        $this->assertDatabaseHas('order_list', [
            'id' => $orderId,
            'user_id' => $this->testUser->id,
            'service_id' => $service->id,
            'target' => $target,
        ]);

        $dbPrice = (float) DB::table('order_list')->where('id', $orderId)->value('price');
        $balanceAfter = (float) DB::table('user')->where('id', $this->testUser->id)->value('balance');

        // Saldo berkurang tepat sebesar harga order.
        $this->assertEqualsWithDelta($balanceBefore - $dbPrice, $balanceAfter, 0.001);
        $this->assertEqualsWithDelta($dbPrice, (float) $data['price'], 0.001);
        $this->assertStringNotContainsString((string) $this->testUser->api_key, (string) $response->getContent());
        $this->assertStringNotContainsString('api_log_order', (string) $response->getContent());

        $order = DB::table('order_list')->where('id', $orderId)->first();
        $this->assertNotNull($order);
        $this->assertStringStartsWith('zz-ord-', (string) $order->api_order_id);
        $this->assertSame((int) $service->api_id, (int) $order->api_id);

        $endPoint = DB::table('api_order')->where('api_id', (int) $service->api_id)->value('end_point');
        $this->assertNotEmpty($endPoint);
        Http::assertSent(fn ($request) => $request->url() === $endPoint);
        Http::assertSentCount(1);
    }

    public function test_order_store_insufficient_balance_returns_422_and_validation_is_422(): void
    {
        $service = $this->placeableService();
        if (! $service) {
            $this->markTestSkipped('fp_test_dev has no placeable active API service with positive price.');
        }

        // otherUser ber saldo 0 -> gagal bisnis service menjadi 422.
        $response = app(OrderController::class)->store($this->requestFor($this->otherUser, 'POST', '/api/v1/orders', [
            'service_id' => $service->id,
            'target' => 'https://example.test/zz_rest_poor',
            'quantity' => $this->quantityFor($service),
        ]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['message' => 'Saldo tidak mencukupi'], $this->decode($response));
        $this->assertSame(0, DB::table('order_list')->where('user_id', $this->otherUser->id)->count());
        $this->assertEqualsWithDelta(0.0, (float) DB::table('user')->where('id', $this->otherUser->id)->value('balance'), 0.001);

        // Validasi bawaan Laravel: quantity hilang -> ValidationException (422 saat dirender Laravel).
        try {
            app(OrderController::class)->store($this->requestFor($this->testUser, 'POST', '/api/v1/orders', [
                'service_id' => $service->id,
                'target' => 'https://example.test/zz_rest_invalid',
            ]));
            $this->fail('Expected ValidationException for missing quantity.');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);
            $this->assertArrayHasKey('quantity', $e->errors());
        }

        Http::assertNothingSent();
    }

    public function test_order_index_only_own_and_show_other_returns_404(): void
    {
        $controller = app(OrderController::class);
        $token = 'zzrest' . Str::lower(Str::random(6));

        $ownOrderId = $this->createOrderRowFor($this->testUser, 'https://example.test/' . $token . '-own');
        $otherOrderId = $this->createOrderRowFor($this->otherUser, 'https://example.test/' . $token . '-other');

        // Index tanpa filter: hanya milik sendiri.
        $payload = $this->decode($controller->index($this->requestFor($this->testUser)));
        $ids = array_column($payload['data'], 'id');
        $this->assertContains($ownOrderId, $ids);
        $this->assertNotContains($otherOrderId, $ids);
        $this->assertArrayHasKey('meta', $payload);

        // Filter status exact.
        $statusPayload = $this->decode($controller->index(
            $this->requestFor($this->testUser, 'GET', '/api/v1/orders', ['status' => 'Pending'])
        ));
        $this->assertContains($ownOrderId, array_column($statusPayload['data'], 'id'));
        foreach ($statusPayload['data'] as $item) {
            $this->assertSame('Pending', $item['status']);
        }

        // Search target.
        $searchPayload = $this->decode($controller->index(
            $this->requestFor($this->testUser, 'GET', '/api/v1/orders', ['search' => $token . '-own'])
        ));
        $this->assertContains($ownOrderId, array_column($searchPayload['data'], 'id'));
        $this->assertNotContains($otherOrderId, array_column($searchPayload['data'], 'id'));

        // Show milik sendiri 200, milik orang lain 404.
        $own = $controller->show($this->requestFor($this->testUser), $ownOrderId);
        $this->assertSame(200, $own->getStatusCode());
        $this->assertSame($ownOrderId, $this->decode($own)['data']['id'] ?? null);
        $this->assertStringNotContainsString('api_log_order', (string) $own->getContent());

        $other = $controller->show($this->requestFor($this->testUser), $otherOrderId);
        $this->assertSame(404, $other->getStatusCode());
        $this->assertSame(['message' => 'Data tidak ditemukan.'], $this->decode($other));
    }

    public function test_cancel_and_refill_disposable_order_succeed(): void
    {
        $apiId = $this->actionCapableApiId();
        if ($apiId === null) {
            $this->markTestSkipped('fp_test_dev has no non-manual api with complete cancel+refill config.');
        }

        $cancelEndPoint = (string) DB::table('api_cancel')->where('api_id', $apiId)->value('end_point');
        $refillEndPoint = (string) DB::table('api_refill')->where('api_id', $apiId)->value('end_point');
        $this->assertNotSame('', $cancelEndPoint);
        $this->assertNotSame('', $refillEndPoint);

        $controller = app(OrderController::class);
        $orderId = $this->createOrderRowFor(
            $this->testUser,
            'https://example.test/zz_rest_cancel_refill',
            $apiId,
            'zz-rest-order-'.Str::lower(Str::random(8))
        );
        $past = now()->subDay()->toDateTimeString();

        DB::table('order_list')->where('id', $orderId)->update([
            'status' => 'Pending',
            'is_cancel' => 1,
            'is_refill' => 1,
            'next_cancel' => $past,
        ]);

        $cancel = $controller->cancel($this->requestFor($this->testUser, 'POST', '/api/v1/orders/' . $orderId . '/cancel'), $orderId);
        $this->assertSame(200, $cancel->getStatusCode());
        $cancelData = $this->decode($cancel)['data'] ?? null;
        $this->assertIsArray($cancelData);
        $this->assertSame($orderId, $cancelData['order_id'] ?? null);
        $this->assertGreaterThan(0, (int) ($cancelData['cancel_id'] ?? 0));
        $this->assertNotEmpty($cancelData['message'] ?? null);
        $this->assertDatabaseHas('cancel_list', [
            'id' => (int) $cancelData['cancel_id'],
            'user_id' => $this->testUser->id,
            'order_id' => $orderId,
        ]);
        $this->assertStringStartsWith(
            'zz-can-',
            (string) DB::table('cancel_list')->where('id', (int) $cancelData['cancel_id'])->value('api_cancel_id')
        );

        DB::table('order_list')->where('id', $orderId)->update([
            'status' => 'Success',
            'next_refill' => $past,
        ]);

        $refill = $controller->refill($this->requestFor($this->testUser, 'POST', '/api/v1/orders/' . $orderId . '/refill'), $orderId);
        $this->assertSame(200, $refill->getStatusCode());
        $refillData = $this->decode($refill)['data'] ?? null;
        $this->assertIsArray($refillData);
        $this->assertSame($orderId, $refillData['order_id'] ?? null);
        $this->assertGreaterThan(0, (int) ($refillData['refill_id'] ?? 0));
        $this->assertNotEmpty($refillData['message'] ?? null);
        $this->assertDatabaseHas('refill_list', [
            'id' => (int) $refillData['refill_id'],
            'user_id' => $this->testUser->id,
            'order_id' => $orderId,
        ]);
        $this->assertStringStartsWith(
            'zz-ref-',
            (string) DB::table('refill_list')->where('id', (int) $refillData['refill_id'])->value('api_refill_id')
        );

        // Cancel milik orang lain -> 404 envelope standar.
        $otherOrderId = $this->createOrderRowFor(
            $this->otherUser,
            'https://example.test/zz_rest_not_mine',
            $apiId,
            'zz-rest-order-'.Str::lower(Str::random(8))
        );
        DB::table('order_list')->where('id', $otherOrderId)->update(['next_cancel' => $past]);
        $notMine = $controller->cancel($this->requestFor($this->testUser, 'POST', '/api/v1/orders/' . $otherOrderId . '/cancel'), $otherOrderId);
        $this->assertSame(404, $notMine->getStatusCode());
        $this->assertSame(['message' => 'Data tidak ditemukan.'], $this->decode($notMine));

        Http::assertSent(fn ($request) => $request->url() === $cancelEndPoint);
        Http::assertSent(fn ($request) => $request->url() === $refillEndPoint);
        Http::assertSentCount(2);
    }

    public function test_cancel_and_refill_reject_forbidden_status_flag_and_cooldown(): void
    {
        $controller = app(OrderController::class);
        $past = now()->subDay()->toDateTimeString();
        $future = now()->addHour()->toDateTimeString();

        $cancelCases = [
            ['status' => 'Error', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Partial', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Success', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Completed', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => '  cOmPlEtEd ', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Canceled', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Cancelled', 'is_cancel' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Pending', 'is_cancel' => 1, 'is_refund' => 1, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Pending', 'is_cancel' => 0, 'next_cancel' => $past, 'message' => 'Pesanan tidak dapat dibatalkan.'],
            ['status' => 'Pending', 'is_cancel' => 1, 'next_cancel' => $future, 'message' => self::CANCEL_FAILED],
        ];

        foreach ($cancelCases as $case) {
            $message = $case['message'];
            unset($case['message']);

            $orderId = $this->createOrderRowFor(
                $this->testUser,
                'https://example.test/zz_rest_reject_cancel_' . Str::lower(Str::random(8))
            );
            DB::table('order_list')->where('id', $orderId)->update($case);

            $response = $controller->cancel(
                $this->requestFor($this->testUser, 'POST', '/api/v1/orders/' . $orderId . '/cancel'),
                $orderId
            );

            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame(['message' => $message], $this->decode($response));
            $this->assertSame(0, DB::table('cancel_list')->where('order_id', $orderId)->count());
        }

        $refillCases = [
            ['status' => 'Pending', 'is_refill' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Processing', 'is_refill' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Error', 'is_refill' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Partial', 'is_refill' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Success', 'is_refill' => 0, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Success', 'is_refill' => 1, 'is_refund' => 1, 'next_refill' => $past, 'message' => 'Refill belum bisa digunakan.'],
            ['status' => 'Success', 'is_refill' => 1, 'next_refill' => $future, 'message' => self::REFILL_FAILED],
        ];

        foreach ($refillCases as $case) {
            $message = $case['message'];
            unset($case['message']);

            $orderId = $this->createOrderRowFor(
                $this->testUser,
                'https://example.test/zz_rest_reject_refill_' . Str::lower(Str::random(8))
            );
            DB::table('order_list')->where('id', $orderId)->update($case);

            $response = $controller->refill(
                $this->requestFor($this->testUser, 'POST', '/api/v1/orders/' . $orderId . '/refill'),
                $orderId
            );

            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame(['message' => $message], $this->decode($response));
            $this->assertSame(0, DB::table('refill_list')->where('order_id', $orderId)->count());
        }

        Http::assertNothingSent();
    }

    public function test_deposit_store_201_pending_index_only_own_and_show_other_404(): void
    {
        $method = $this->activeNonDirectMethod();
        if (! $method) {
            $this->markTestSkipped('fp_test_dev has no active non-direct deposit method.');
        }

        $controller = app(DepositController::class);
        $amount = max((float) $method->min_deposit, 10000.0);

        $response = $controller->store($this->requestFor($this->testUser, 'POST', '/api/v1/deposits', [
            'method_id' => $method->id,
            'amount' => $amount,
            'phone_number' => '081200000000',
        ]));

        $this->assertSame(201, $response->getStatusCode());

        $payload = $this->decode($response);
        $this->assertArrayHasKey('data', $payload);
        $data = $payload['data'];
        $this->assertEqualsCanonicalizing(
            ['id', 'amount', 'status', 'redirect_url', 'qrcode_url', 'invoice_url'],
            array_keys($data)
        );

        $depositId = (int) $data['id'];
        $this->assertGreaterThan(0, $depositId);
        $this->assertSame('Pending', $data['status']);
        $this->assertGreaterThanOrEqual($amount, (float) $data['amount']);
        $this->assertArrayHasKey('redirect_url', $data);
        $this->assertArrayHasKey('qrcode_url', $data);
        $this->assertSame('/deposit/' . $depositId . '/invoice', $data['invoice_url']);

        $this->assertDatabaseHas('deposit', [
            'id' => $depositId,
            'user_id' => $this->testUser->id,
            'deposit_method_id' => (int) $method->id,
            'status' => 'Pending',
        ]);

        $deposit = DB::table('deposit')->where('id', $depositId)->first();
        $this->assertNotNull($deposit);
        $this->assertStringStartsWith('zz-dep-', (string) $deposit->reference);
        $decodedGateway = json_decode((string) $deposit->payment_gateway_response, true);
        $this->assertIsArray($decodedGateway);
        $this->assertTrue($decodedGateway['status'] ?? false);

        Http::assertSent(fn ($request) => $request->url() === 'https://flazpay.id/snap/v1/request/create');
        Http::assertSentCount(1);

        // Deposit milik orang lain (baris langsung) tidak boleh muncul di index user ini.
        $otherDepositId = $this->createDepositRowFor($this->otherUser, (int) $method->id);

        $indexPayload = $this->decode($controller->index($this->requestFor($this->testUser)));
        $ids = array_column($indexPayload['data'], 'id');
        $this->assertContains($depositId, $ids);
        $this->assertNotContains($otherDepositId, $ids);
        $this->assertArrayHasKey('meta', $indexPayload);

        $statusPayload = $this->decode($controller->index(
            $this->requestFor($this->testUser, 'GET', '/api/v1/deposits', ['status' => 'Pending'])
        ));
        $this->assertContains($depositId, array_column($statusPayload['data'], 'id'));
        foreach ($statusPayload['data'] as $item) {
            $this->assertSame('Pending', $item['status']);
            $this->assertEqualsCanonicalizing(
                ['id', 'amount', 'status', 'deposit_method_id', 'created_at'],
                array_keys($item)
            );
        }

        $own = $controller->show($this->requestFor($this->testUser), $depositId);
        $this->assertSame(200, $own->getStatusCode());
        $this->assertSame($depositId, $this->decode($own)['data']['id'] ?? null);
        $this->assertStringNotContainsString('payment_gateway_response', (string) $own->getContent());
        $this->assertStringNotContainsString((string) $this->testUser->api_key, (string) $own->getContent());

        $other = $controller->show($this->requestFor($this->testUser), $otherDepositId);
        $this->assertSame(404, $other->getStatusCode());
        $this->assertSame(['message' => 'Data tidak ditemukan.'], $this->decode($other));
    }

    private function decode(JsonResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($decoded, 'Response must be a JSON object.');

        return $decoded;
    }

    private function requestFor(User $user, string $method = 'GET', string $uri = '/api/v1/rest-test', array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function middlewareRequest(array $headers): Request
    {
        $request = Request::create('/api/v1/rest-test', 'GET');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    private function actionCapableApiId(): ?int
    {
        $id = DB::table('api')
            ->where('is_manual', 0)
            ->whereExists(fn ($query) => $query->select(DB::raw(1))
                ->from('api_cancel')
                ->whereColumn('api_cancel.api_id', 'api.id')
                ->where('api_cancel.end_point', '<>', '')
                ->where('api_cancel.cancel_id_key', '<>', ''))
            ->whereExists(fn ($query) => $query->select(DB::raw(1))
                ->from('api_refill')
                ->whereColumn('api_refill.api_id', 'api.id')
                ->where('api_refill.end_point', '<>', '')
                ->where('api_refill.refill_id_key', '<>', ''))
            ->whereExists(fn ($query) => $query->select(DB::raw(1))
                ->from('api_request_param')
                ->whereColumn('api_request_param.api_id', 'api.id')
                ->where('api_request_param.api_type', 'cancel'))
            ->whereExists(fn ($query) => $query->select(DB::raw(1))
                ->from('api_request_param')
                ->whereColumn('api_request_param.api_id', 'api.id')
                ->where('api_request_param.api_type', 'refill'))
            ->orderBy('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function placeableService(): ?Service
    {
        $candidates = Service::query()
            ->where('status', 1)
            ->where('api', 1)
            ->where('price', '>', 0)
            ->where('min', '>', 0)
            ->whereColumn('max', '>=', 'min')
            ->whereNotIn('type', ['Custom Comments', 'Package', 'Custom Comments Package', 'Mentions Custom List'])
            ->whereIn('api_id', function ($query) {
                $query->select('api.id')
                    ->from('api')
                    ->join('api_order', 'api_order.api_id', '=', 'api.id')
                    ->where('api.is_manual', 0)
                    ->whereNotNull('api_order.end_point')
                    ->where('api_order.end_point', '<>', '');
            })
            ->orderBy('id')
            ->limit(50)
            ->get();

        foreach ($candidates as $service) {
            $quantity = $this->quantityFor($service);
            $estimated = (int) $service->max === 1
                ? $quantity * (float) $service->price
                : $quantity * ((float) $service->price / 1000);

            if ($estimated > 0 && $estimated <= 1000000.0) {
                return $service;
            }
        }

        return null;
    }

    private function quantityFor(Service $service): int
    {
        $quantity = max(1, (int) $service->min);

        if ((int) $service->max > 0) {
            $quantity = min($quantity, (int) $service->max);
        }

        return $quantity;
    }

    private function searchNeedle(string $name): string
    {
        $cleaned = preg_replace('/[^A-Za-z0-9 ]+/', ' ', $name) ?? '';
        $tokens = array_values(array_filter(
            explode(' ', trim($cleaned)),
            static fn (string $token): bool => strlen($token) >= 4
        ));

        if ($tokens !== []) {
            return $tokens[0];
        }

        return trim(Str::substr($cleaned, 0, 10));
    }

    private function createOrderRowFor(User $user, string $target, int $apiId = 0, ?string $apiOrderId = null): int
    {
        $now = now()->toDateTimeString();

        return DB::table('order_list')->insertGetId([
            'user_id' => $user->id,
            'service_id' => 0,
            'service' => 'zz rest test service',
            'target' => $target,
            'quantity' => 1,
            'price' => 0,
            'profit' => 0,
            'status' => 'Pending',
            'is_api' => 1,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0,
            'api_id' => $apiId,
            'api_order_id' => $apiOrderId ?? 'local-zz-rest',
            'ip_address' => '127.0.0.1',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createDepositRowFor(User $user, int $methodId): int
    {
        $now = now()->toDateTimeString();

        return DB::table('deposit')->insertGetId([
            'user_id' => $user->id,
            'deposit_method_id' => $methodId,
            'amount' => 1000,
            'balance' => 1000,
            'status' => 'Pending',
            'phone_number' => null,
            'payment_gateway' => null,
            'payment_gateway_response' => json_encode(['local' => true]),
            'payment_gateway_callback' => null,
            'reference' => 'local-zz-rest-' . Str::random(16),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function activeNonDirectMethod(): ?object
    {
        return DB::table('deposit_method')
            ->where('status', 1)
            ->where('type', '!=', 'direct')
            ->orderBy('id')
            ->first();
    }

    private function makeTestUser(string $suffix, float $balance): User
    {
        $now = now()->toDateTimeString();
        $username = self::USERNAME_PREFIX . '_' . $suffix . '_' . Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('rest-api-v1-test-password'),
            'full_name' => 'REST API v1 Test',
            'email' => $username . '@example.test',
            'balance' => $balance,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'whatsapp_number' => '081200000002',
            'pin' => 0,
            'is_verif' => 0,
            'is_read_popup' => 0,
            'whitelist_ip' => '',
            'mode' => 'false',
            'layout' => 'preset-10',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $user->save();

        return $user;
    }

    private function cleanupTestUsers(): void
    {
        $ids = DB::table('user')
            ->where('username', 'like', self::USERNAME_PREFIX . '%')
            ->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        DB::table('log_balance_usage')->whereIn('user_id', $ids)->delete();
        DB::table('refill_list')->whereIn('user_id', $ids)->delete();
        DB::table('cancel_list')->whereIn('user_id', $ids)->delete();
        DB::table('order_list')->whereIn('user_id', $ids)->delete();
        DB::table('deposit')->whereIn('user_id', $ids)->delete();
        DB::table('user')->whereIn('id', $ids)->delete();
    }
}
