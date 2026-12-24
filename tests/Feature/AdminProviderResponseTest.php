<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ProviderResponseController;
use App\Models\Admin;
use App\Services\Provider\ProviderResponseLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji fondasi log respon API provider: tabel service_provider_responses,
 * ProviderResponseLogger, dan ProviderResponseController.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua data yang disentuh disposable
 * (admin/user/provider/service/order/refill/cancel berawalan `zz_` atau
 * `ZZ Provider Response`) dan selalu dibersihkan di setUp/tearDown, termasuk
 * baris service_provider_responses milik fixture ini saja.
 */
class AdminProviderResponseTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_admin_provider_resp_owner';

    private const STAFF_USERNAME = 'zz_admin_provider_resp_staff';

    private const USER_USERNAME = 'zz_admin_provider_resp_user';

    private const PROVIDER_PREFIX = 'ZZ Provider Response Test';

    private const SERVICE_PREFIX = 'ZZ Provider Response Service';

    private const CATEGORY_SLUG = 'zz-provider-response-cat';

    private Admin $owner;

    private Admin $staff;

    private int $userId = 0;

    private int $providerId = 0;

    private int $serviceId = 0;

    private int $categoryId = 0;

    private int $orderId = 0;

    private int $refillId = 0;

    private int $cancelId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin provider response tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupAll();
        $this->makeDisposableRows();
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

    public function test_non_owner_is_redirected_with_response_error(): void
    {
        $this->actingAs($this->staff, 'admin');

        $response = $this->get('/admin/services/providers/response');
        $response->assertRedirect('/admin');
        $response->assertSessionHas('responseError');
        $this->assertStringContainsString(
            'Akses Tidak Sah!',
            (string) $response->getSession()->get('responseError')
        );

        // Cek defensif controller juga menolak non-owner (redirect + flash sama).
        $direct = app(ProviderResponseController::class)->index(
            Request::create('/admin/services/providers/response', 'GET')
        );
        $this->assertInstanceOf(RedirectResponse::class, $direct);
        $this->assertStringEndsWith('/admin', $direct->getTargetUrl());
        $this->assertStringContainsString(
            'Akses Tidak Sah!',
            (string) $direct->getSession()->get('responseError')
        );
    }

    public function test_owner_gets_response_page_and_logger_rows_are_filterable_without_secret_leak(): void
    {
        $this->actingAs($this->owner, 'admin');

        $logger = app(ProviderResponseLogger::class);
        $searchMarker = 'zz-resp-marker-'.Str::lower(Str::random(8));
        $logs = [
            'order' => 9001,
            'message' => 'Provider accepted order',
            'search_marker' => $searchMarker,
        ];
        $context = [
            'user_id' => $this->userId,
            'order_id' => $this->orderId,
            'order_refill_id' => $this->refillId,
            'order_cancel_id' => $this->cancelId,
            'service_id' => $this->serviceId,
            'service_provider_id' => $this->providerId,
        ];

        $logger->record(ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE, true, $logs, $context);
        $successRow = DB::table('service_provider_responses')
            ->where('service_provider_id', $this->providerId)
            ->where('type', ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($successRow, 'Logger record must insert a success row.');
        $this->assertSame('success', (string) $successRow->status);
        $this->assertSame($this->userId, (int) $successRow->user_id);
        $this->assertSame($this->orderId, (int) $successRow->order_id);
        $this->assertSame($this->refillId, (int) $successRow->order_refill_id);
        $this->assertSame($this->cancelId, (int) $successRow->order_cancel_id);
        $this->assertSame($this->serviceId, (int) $successRow->service_id);
        $this->assertSame($this->providerId, (int) $successRow->service_provider_id);
        $this->assertSame($logs, json_decode((string) $successRow->logs, true));
        $this->assertNotNull($successRow->created_at);

        // String JSON valid di-decode menjadi array; success=false -> status fail.
        $failLogs = [
            'error' => 'Provider rejected order',
            'search_marker' => $searchMarker,
        ];
        $logger->record(
            ProviderResponseLogger::TYPE_ORDER_CANCEL_CREATE,
            false,
            (string) json_encode($failLogs),
            $context
        );
        $failRow = DB::table('service_provider_responses')
            ->where('service_provider_id', $this->providerId)
            ->where('type', ProviderResponseLogger::TYPE_ORDER_CANCEL_CREATE)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($failRow, 'Logger record must insert a failure row.');
        $this->assertSame('fail', (string) $failRow->status);
        $this->assertSame($failLogs, json_decode((string) $failRow->logs, true));

        $successId = (int) $successRow->id;
        $failId = (int) $failRow->id;

        // Halaman owner: komponen + props kontrak.
        $payload = $this->inertiaPayload('/admin/services/providers/response');
        $this->assertSame('admin/providers/Response', $payload['component'] ?? null);
        $props = $payload['props'] ?? [];
        $this->assertArrayHasKey('responses', $props);
        $this->assertArrayHasKey('filters', $props);
        $this->assertArrayHasKey('types', $props);
        $this->assertArrayHasKey('statuses', $props);
        $this->assertSame(
            ['search', 'type', 'status', 'date_from', 'date_to'],
            array_keys((array) ($props['filters'] ?? []))
        );

        $types = [];
        foreach ((array) ($props['types'] ?? []) as $item) {
            $types[(string) ($item['value'] ?? '')] = (string) ($item['label'] ?? '');
        }
        $this->assertSame([
            'order_cancel_create' => 'Order Cancel',
            'order_refill_create' => 'Order Refill',
        ], $types);
        $this->assertArrayNotHasKey('fetch_services', $types);
        $this->assertSame([
            ['value' => 'success', 'label' => 'Success'],
            ['value' => 'fail', 'label' => 'Fail'],
        ], $props['statuses'] ?? null);

        $provider = DB::table('api')->where('id', $this->providerId)->first();
        $this->assertNotNull($provider);
        $serialized = (string) json_encode($props);
        $this->assertFalse(
            str_contains($serialized, (string) $provider->api_key),
            'Props must not contain raw provider api_key.'
        );
        $this->assertFalse(
            str_contains($serialized, (string) $provider->secret_key),
            'Props must not contain raw provider secret_key.'
        );

        $row = $this->findResponseRow($props, $successId);
        $this->assertNotNull($row, 'Success row must be present in index.');
        $this->assertSame(ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE, $row['type'] ?? null);
        $this->assertSame('success', $row['status'] ?? null);
        $this->assertSame(self::USER_USERNAME, $row['username'] ?? null);
        $this->assertSame($this->serviceId, $row['service_id'] ?? null);
        $this->assertSame(
            (string) DB::table('service')->where('id', $this->serviceId)->value('name'),
            $row['service_name'] ?? null
        );
        $this->assertSame($this->providerId, $row['service_provider_id'] ?? null);
        $this->assertSame(
            (string) DB::table('api')->where('id', $this->providerId)->value('name'),
            $row['provider_name'] ?? null
        );
        $this->assertSame($this->orderId, $row['order_id'] ?? null);
        $this->assertSame($this->refillId, $row['order_refill_id'] ?? null);
        $this->assertSame($this->cancelId, $row['order_cancel_id'] ?? null);
        $this->assertSame($logs, $row['logs'] ?? null);
        foreach ([
            'service_provider', 'user', 'service', 'order', 'order_refill', 'order_cancel',
            'api_key', 'secret_key',
        ] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $row, "Row payload must not expose {$forbidden}.");
        }

        // Filter type.
        $byType = $this->inertiaPayload('/admin/services/providers/response', [
            'type' => ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
        ]);
        $this->assertSame(
            ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
            $byType['props']['filters']['type'] ?? null
        );
        $this->assertNotNull($this->findResponseRow($byType['props'], $successId));
        $this->assertNull($this->findResponseRow($byType['props'], $failId));

        // Filter status.
        $byStatus = $this->inertiaPayload('/admin/services/providers/response', ['status' => 'fail']);
        $this->assertSame('fail', $byStatus['props']['filters']['status'] ?? null);
        $this->assertNotNull($this->findResponseRow($byStatus['props'], $failId));
        $this->assertNull($this->findResponseRow($byStatus['props'], $successId));

        // Search username.
        $byUsername = $this->inertiaPayload('/admin/services/providers/response', [
            'search' => self::USER_USERNAME,
        ]);
        $this->assertNotNull($this->findResponseRow($byUsername['props'], $successId));
        $this->assertNotNull($this->findResponseRow($byUsername['props'], $failId));

        // Search numerik (order_id).
        $byOrderId = $this->inertiaPayload('/admin/services/providers/response', [
            'search' => (string) $this->orderId,
        ]);
        $this->assertNotNull($this->findResponseRow($byOrderId['props'], $successId));

        // Search logs.
        $byLogs = $this->inertiaPayload('/admin/services/providers/response', [
            'search' => $searchMarker,
        ]);
        $this->assertNotNull($this->findResponseRow($byLogs['props'], $successId));
        $this->assertNotNull($this->findResponseRow($byLogs['props'], $failId));

        // Filter tanggal hari ini (created_at baru saja).
        $today = now()->toDateString();
        $byDate = $this->inertiaPayload('/admin/services/providers/response', [
            'date_from' => $today,
            'date_to' => $today,
        ]);
        $this->assertSame($today, $byDate['props']['filters']['date_from'] ?? null);
        $this->assertSame($today, $byDate['props']['filters']['date_to'] ?? null);
        $this->assertNotNull($this->findResponseRow($byDate['props'], $successId));

        // Nilai type/status/tanggal tidak dikenal diabaikan (tidak memfilter).
        $invalid = $this->inertiaPayload('/admin/services/providers/response', [
            'type' => 'not_a_type',
            'status' => 'bogus',
            'date_from' => 'not-a-date',
            'date_to' => 'also-bad',
        ]);
        $this->assertSame('', $invalid['props']['filters']['type'] ?? null);
        $this->assertSame('', $invalid['props']['filters']['status'] ?? null);
        $this->assertSame('', $invalid['props']['filters']['date_from'] ?? null);
        $this->assertSame('', $invalid['props']['filters']['date_to'] ?? null);
        $this->assertNotNull($this->findResponseRow($invalid['props'], $successId));
        $this->assertNotNull($this->findResponseRow($invalid['props'], $failId));
    }

    public function test_logger_ignores_types_outside_whitelist(): void
    {
        $logger = app(ProviderResponseLogger::class);
        $context = [
            'user_id' => $this->userId,
            'order_id' => $this->orderId,
            'service_id' => $this->serviceId,
            'service_provider_id' => $this->providerId,
        ];

        $before = DB::table('service_provider_responses')
            ->where('service_provider_id', $this->providerId)
            ->count();

        foreach ([
            ProviderResponseLogger::TYPE_ACCOUNT_PROFILE,
            ProviderResponseLogger::TYPE_ORDER_CREATE,
            ProviderResponseLogger::TYPE_ORDER_STATUS,
            ProviderResponseLogger::TYPE_ORDER_REFILL_STATUS,
            'unknown_type',
        ] as $type) {
            $logger->record($type, true, ['message' => 'ignored'], $context);
            $logger->record($type, false, ['message' => 'ignored'], $context);
        }

        $this->assertSame(
            $before,
            DB::table('service_provider_responses')
                ->where('service_provider_id', $this->providerId)
                ->count(),
            'Non-whitelisted types must not insert rows.'
        );
        $this->assertSame([
            ProviderResponseLogger::TYPE_ORDER_CANCEL_CREATE,
            ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
        ], ProviderResponseLogger::RECORDABLE_TYPES);
    }

    public function test_legacy_non_recordable_rows_are_hidden_from_index(): void
    {
        $this->actingAs($this->owner, 'admin');

        $legacyId = (int) DB::table('service_provider_responses')->insertGetId([
            'type' => ProviderResponseLogger::TYPE_ORDER_STATUS,
            'status' => 'success',
            'user_id' => $this->userId,
            'order_id' => $this->orderId,
            'service_id' => $this->serviceId,
            'service_provider_id' => $this->providerId,
            'logs' => (string) json_encode(['legacy' => true]),
            'created_at' => now(),
        ]);
        $this->assertNotNull(
            DB::table('service_provider_responses')->where('id', $legacyId)->first(),
            'Legacy row fixture must exist in DB.'
        );

        $payload = $this->inertiaPayload('/admin/services/providers/response');
        $this->assertNull(
            $this->findResponseRow($payload['props'], $legacyId),
            'Legacy non-recordable row must not appear in index.'
        );

        // Baris dengan tipe yang diizinkan tetap tampil.
        app(ProviderResponseLogger::class)->record(
            ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE,
            true,
            ['message' => 'visible'],
            [
                'user_id' => $this->userId,
                'order_id' => $this->orderId,
                'service_id' => $this->serviceId,
                'service_provider_id' => $this->providerId,
            ]
        );
        $allowedId = (int) DB::table('service_provider_responses')
            ->where('service_provider_id', $this->providerId)
            ->where('type', ProviderResponseLogger::TYPE_ORDER_REFILL_CREATE)
            ->orderByDesc('id')
            ->value('id');
        $payload = $this->inertiaPayload('/admin/services/providers/response');
        $this->assertNotNull($this->findResponseRow($payload['props'], $allowedId));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function inertiaPayload(string $uri, array $query = []): array
    {
        $request = Request::create($uri, 'GET', $query, [], [], ['HTTP_X_INERTIA' => 'true']);
        $response = app(ProviderResponseController::class)->index($request);
        $this->assertInstanceOf(InertiaResponse::class, $response);

        return $response->toResponse($request)->getData(true);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>|null
     */
    private function findResponseRow(array $props, int $id): ?array
    {
        foreach ((array) ($props['responses']['data'] ?? []) as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                return (array) $row;
            }
        }

        return null;
    }

    private function makeDisposableRows(): void
    {
        $now = now()->toDateTimeString();

        DB::table('admin')->insert([
            'username' => self::OWNER_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Provider Response Owner',
            'level' => 'owner',
        ]);
        DB::table('admin')->insert([
            'username' => self::STAFF_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Provider Response Staff',
            'level' => 'admin',
        ]);

        $this->owner = Admin::query()->where('username', self::OWNER_USERNAME)->firstOrFail();
        $this->staff = Admin::query()->where('username', self::STAFF_USERNAME)->firstOrFail();

        $this->categoryId = (int) DB::table('service_category')->insertGetId([
            'slug' => self::CATEGORY_SLUG,
            'name' => self::SERVICE_PREFIX.' Category',
        ]);

        $this->providerId = (int) DB::table('api')->insertGetId([
            'name' => self::PROVIDER_PREFIX.' '.Str::lower(Str::random(8)),
            'api_id' => 'zz-resp-api-'.Str::lower(Str::random(8)),
            'api_key' => 'zz-provider-resp-key-'.Str::random(16),
            'secret_key' => 'zz-provider-resp-secret-'.Str::random(16),
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_auto_update' => 0,
            'balance' => 0,
            'status' => 1,
            'is_manual' => 0,
        ]);

        $this->serviceId = (int) DB::table('service')->insertGetId([
            'service_category_id' => $this->categoryId,
            'api_id' => $this->providerId,
            'api_service_id' => random_int(700_000_000, 749_999_999),
            'name' => self::SERVICE_PREFIX.' '.Str::lower(Str::random(8)),
            'description' => 'Layanan disposable ZZ Provider Response.',
            'price' => 10000,
            'profit' => 100,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 100,
            'status' => 1,
            'api' => 1,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 0,
            'type' => 'Default',
            'time' => 'New Service',
            'updated_at' => now(),
        ]);

        $this->userId = (int) DB::table('user')->insertGetId([
            'username' => self::USER_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Provider Response User',
            'email' => self::USER_USERNAME.'@test.local',
            'balance' => 1000.0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $serviceName = (string) DB::table('service')->where('id', $this->serviceId)->value('name');

        $this->orderId = (int) DB::table('order_list')->insertGetId([
            'user_id' => $this->userId,
            'service_id' => $this->serviceId,
            'service' => $serviceName,
            'target' => 'https://example.test/zz-provider-response-target',
            'quantity' => 100,
            'price' => 5000.0,
            'profit' => 0.0,
            'status' => 'Pending',
            'is_api' => 1,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0.0,
            'api_id' => $this->providerId,
            'next_refill' => now()->addDays(30)->toDateTimeString(),
            'next_cancel' => now()->addDays(30)->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->refillId = (int) DB::table('refill_list')->insertGetId([
            'api_id' => $this->providerId,
            'user_id' => $this->userId,
            'order_id' => $this->orderId,
            'service' => $serviceName,
            'target' => 'https://example.test/zz-provider-response-target',
            'status' => 'Pending',
            'api_refill_id' => '0',
            'api_log_refill' => '0',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // cancel_list di skema fp_test tidak punya kolom status.
        $this->cancelId = (int) DB::table('cancel_list')->insertGetId([
            'api_id' => $this->providerId,
            'user_id' => $this->userId,
            'order_id' => $this->orderId,
            'service' => $serviceName,
            'target' => 'https://example.test/zz-provider-response-target',
            'api_cancel_id' => '0',
            'api_log_cancel' => '0',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function cleanupAll(): void
    {
        $userIds = DB::table('user')
            ->where('username', self::USER_USERNAME)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $providerIds = DB::table('api')
            ->where('name', 'like', self::PROVIDER_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $serviceIds = DB::table('service')
            ->where('name', 'like', self::SERVICE_PREFIX.'%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($providerIds !== [] || $userIds !== []) {
            DB::table('service_provider_responses')
                ->where(function ($query) use ($providerIds, $userIds) {
                    if ($providerIds !== []) {
                        $query->orWhereIn('service_provider_id', $providerIds);
                    }
                    if ($userIds !== []) {
                        $query->orWhereIn('user_id', $userIds);
                    }
                })
                ->delete();
        }

        if ($userIds !== []) {
            DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
            DB::table('cancel_list')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
        }

        if ($serviceIds !== []) {
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }

        if ($providerIds !== []) {
            DB::table('api')->whereIn('id', $providerIds)->delete();
        }

        DB::table('service_category')->where('slug', self::CATEGORY_SLUG)->delete();
        DB::table('user')->where('username', self::USER_USERNAME)->delete();
        DB::table('admin')->whereIn('username', [self::OWNER_USERNAME, self::STAFF_USERNAME])->delete();
    }
}
