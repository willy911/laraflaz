<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Legacy\LegacyOrderActionException;
use App\Services\Legacy\OrderActionService;
use App\Services\Provider\ProviderResponseLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * Regresi logging respon provider untuk aksi cancel/refill:
 *  - kegagalan provider (HTTP 500/exception/dll) WAJIB tetap tercatat di
 *    service_provider_responses meskipun transaksi aksi sudah rollback;
 *  - sukses provider dicatat setelah commit dengan order_cancel_id /
 *    order_refill_id menunjuk baris cancel_list/refill_list yang dibuat.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev. Semua fixture disposable
 * berprefix `zz_provlog_action_test` / `zz-provlog-action` (user, service
 * category, service, provider api + api_cancel/api_refill/api_request_param,
 * order_list, cancel_list, refill_list, service_provider_responses) dibuat di
 * setUp dan dibersihkan total di tearDown (terverifikasi 0 sisa). Seluruh HTTP
 * di-fake Http::fake; tidak ada jaringan nyata.
 */
class ProviderResponseActionLoggingTest extends TestCase
{
    private const PREFIX = 'zz_provlog_action_test';

    private const SERVICE_PREFIX = 'ZZ Provlog Action Service';

    private const CATEGORY_SLUG = 'zz-provlog-action-cat';

    private const CANCEL_END_POINT = 'https://zz-provlog-action.test/api/cancel';

    private const REFILL_END_POINT = 'https://zz-provlog-action.test/api/refill';

    private const CANCEL_FAILED = 'Gagal Melakukan Permintaan cancel (Waktu cancel Sebelumnya Belum Selesai)';

    private ?User $testUser = null;

    private int $providerId = 0;

    private int $serviceId = 0;

    private string $serviceName = '';

    private int $cancelStatus = 200;

    /** @var array<string, mixed> */
    private array $cancelPayload = ['cancel' => 'ZZ-CAN-123'];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Provider response action logging tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach ([
            'user',
            'service_category',
            'service',
            'order_list',
            'cancel_list',
            'refill_list',
            'api',
            'api_cancel',
            'api_refill',
            'api_request_param',
            'service_provider_responses',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Provider response action logging tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        $this->cancelStatus = 200;
        $this->cancelPayload = ['cancel' => 'ZZ-CAN-123'];

        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, '/cancel')) {
                return Http::response($this->cancelPayload, $this->cancelStatus);
            }

            if (str_contains($url, '/refill')) {
                return Http::response(['refill' => 'zz-ref-1'], 200);
            }

            return Http::response(['status' => false], 404);
        });

        $this->cleanupFixtures();
        $this->testUser = $this->makeTestUser();
        $this->makeProviderFixtures();
    }

    protected function tearDown(): void
    {
        $remainingUsers = null;
        $remainingProviders = null;
        $remainingServices = null;
        $remainingResponses = null;
        $fixtureProviderId = $this->providerId;

        try {
            $this->cleanupFixtures();

            if (env('DB_DATABASE') === 'fp_test_dev') {
                try {
                    $remainingUsers = DB::table('user')
                        ->where('username', 'like', self::PREFIX . '%')
                        ->count();
                    $remainingProviders = DB::table('api')
                        ->where('name', 'like', self::PREFIX . '%')
                        ->count();
                    $remainingServices = DB::table('service')
                        ->where('name', 'like', self::SERVICE_PREFIX . '%')
                        ->count();
                    $remainingResponses = $fixtureProviderId > 0
                        ? DB::table('service_provider_responses')
                            ->where('service_provider_id', $fixtureProviderId)
                            ->count()
                        : 0;
                } catch (Throwable) {
                    $remainingUsers = null;
                    $remainingProviders = null;
                    $remainingServices = null;
                    $remainingResponses = null;
                }
            }
        } finally {
            $this->testUser = null;
            $this->providerId = 0;
            $this->serviceId = 0;
            $this->serviceName = '';

            if ($remainingUsers !== null) {
                $this->assertSame(0, $remainingUsers, 'Cleanup must leave zero fixture users.');
            }

            if ($remainingProviders !== null) {
                $this->assertSame(0, $remainingProviders, 'Cleanup must leave zero fixture providers.');
            }

            if ($remainingServices !== null) {
                $this->assertSame(0, $remainingServices, 'Cleanup must leave zero fixture services.');
            }

            if ($remainingResponses !== null) {
                $this->assertSame(0, $remainingResponses, 'Cleanup must leave zero fixture provider responses.');
            }

            parent::tearDown();
        }
    }

    public function test_cancel_provider_failure_is_logged_after_transaction_rollback(): void
    {
        $orderId = $this->createOrder();

        $this->cancelStatus = 500;
        $this->cancelPayload = ['error' => 'zz-cancel-boom'];

        $beforeCancelRows = DB::table('cancel_list')->where('order_id', $orderId)->count();

        $caught = null;
        try {
            app(OrderActionService::class)->requestCancel($this->testUser, $orderId);
        } catch (LegacyOrderActionException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'requestCancel must throw LegacyOrderActionException on provider HTTP 500.');
        $this->assertSame(self::CANCEL_FAILED, $caught->getMessage());

        // Rollback penuh: tidak ada baris cancel_list baru dan next_cancel tetap kosong.
        $this->assertSame($beforeCancelRows, DB::table('cancel_list')->where('order_id', $orderId)->count());
        $this->assertNull(DB::table('order_list')->where('id', $orderId)->value('next_cancel'));

        // Log kegagalan provider tetap tersimpan setelah rollback.
        $row = DB::table('service_provider_responses')
            ->where('service_provider_id', $this->providerId)
            ->where('order_id', $orderId)
            ->where('type', ProviderResponseLogger::TYPE_ORDER_CANCEL_CREATE)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($row, 'Provider failure must be logged to service_provider_responses after rollback.');
        $this->assertSame('fail', (string) $row->status);
        $this->assertSame($this->providerId, (int) $row->service_provider_id);
        $this->assertSame($orderId, (int) $row->order_id);
        $this->assertSame((int) $this->testUser->id, (int) $row->user_id);
        $this->assertSame($this->serviceId, (int) $row->service_id);
        $this->assertNull($row->order_cancel_id);

        $logs = json_decode((string) $row->logs, true);
        $this->assertIsArray($logs, 'Logs column must decode to an array.');
        $this->assertSame(500, (int) ($logs['http_status'] ?? 0));
        $this->assertSame(
            ['error' => 'zz-cancel-boom'],
            json_decode((string) ($logs['body'] ?? ''), true)
        );
        $this->assertStringContainsString('zz-cancel-boom', (string) json_encode($logs));

        Http::assertSent(fn ($request) => $request->url() === self::CANCEL_END_POINT);
        Http::assertSentCount(1);
    }

    public function test_cancel_provider_success_logs_with_order_cancel_id(): void
    {
        $orderId = $this->createOrder();

        $this->cancelStatus = 200;
        $this->cancelPayload = ['cancel' => 'ZZ-CAN-123'];

        $result = app(OrderActionService::class)->requestCancel($this->testUser, $orderId);

        $this->assertSame($orderId, (int) $result['order_id']);
        $cancelId = (int) $result['cancel_id'];
        $this->assertGreaterThan(0, $cancelId);

        $cancelRow = DB::table('cancel_list')
            ->where('order_id', $orderId)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($cancelRow, 'Successful cancel must create a cancel_list row.');
        $this->assertSame($cancelId, (int) $cancelRow->id);
        $this->assertSame('ZZ-CAN-123', (string) $cancelRow->api_cancel_id);

        $row = DB::table('service_provider_responses')
            ->where('service_provider_id', $this->providerId)
            ->where('order_id', $orderId)
            ->where('type', ProviderResponseLogger::TYPE_ORDER_CANCEL_CREATE)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($row, 'Successful cancel must be logged to service_provider_responses.');
        $this->assertSame('success', (string) $row->status);
        $this->assertSame($this->providerId, (int) $row->service_provider_id);
        $this->assertSame($orderId, (int) $row->order_id);
        $this->assertSame((int) $this->testUser->id, (int) $row->user_id);
        $this->assertSame($this->serviceId, (int) $row->service_id);
        $this->assertSame($cancelId, (int) $row->order_cancel_id);

        $logs = json_decode((string) $row->logs, true);
        $this->assertIsArray($logs, 'Logs column must decode to an array.');
        $this->assertSame('ZZ-CAN-123', $logs['cancel'] ?? null);

        Http::assertSent(fn ($request) => $request->url() === self::CANCEL_END_POINT);
        Http::assertSentCount(1);
    }

    private function createOrder(array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return (int) DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $this->testUser->id,
            'service_id' => $this->serviceId,
            'service' => $this->serviceName,
            'target' => 'https://example.test/' . self::PREFIX . '/' . Str::lower(Str::random(8)),
            'quantity' => 1,
            'price' => 0,
            'profit' => 0,
            'status' => 'Pending',
            'is_api' => 1,
            'is_refund' => 0,
            'is_refill' => 0,
            'is_cancel' => 1,
            'total_refund' => 0,
            'api_id' => $this->providerId,
            'api_order_id' => 'zz-provlog-' . Str::lower(Str::random(8)),
            'ip_address' => '127.0.0.1',
            'next_refill' => null,
            'next_cancel' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function makeProviderFixtures(): void
    {
        $now = now()->toDateTimeString();

        $categoryId = (int) DB::table('service_category')->insertGetId([
            'slug' => self::CATEGORY_SLUG,
            'name' => self::SERVICE_PREFIX . ' Category',
        ]);

        $this->providerId = (int) DB::table('api')->insertGetId([
            'name' => self::PREFIX . '_api_' . Str::lower(Str::random(8)),
            'api_id' => 'zz-provlog-' . Str::lower(Str::random(8)),
            'api_key' => Str::random(16),
            'secret_key' => Str::random(16),
            'is_manual' => 0,
            'status' => 1,
        ]);

        $this->serviceName = self::SERVICE_PREFIX . ' ' . Str::lower(Str::random(8));

        $this->serviceId = (int) DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => $this->providerId,
            'api_service_id' => random_int(750_000_000, 799_999_999),
            'name' => $this->serviceName,
            'description' => 'Layanan disposable ZZ Provlog Action.',
            'price' => 10000,
            'profit' => 100,
            'custom_profit' => 0,
            'min' => 1,
            'max' => 100,
            'status' => 1,
            'api' => 1,
            'is_refill' => 0,
            'is_cancel' => 1,
            'is_auto_update' => 0,
            'type' => 'Default',
            'time' => 'New Service',
            'updated_at' => $now,
        ]);

        DB::table('api_cancel')->insert([
            'api_id' => $this->providerId,
            'end_point' => self::CANCEL_END_POINT,
            'success_response' => '{}',
            'method' => 'POST',
            'cancel_id_key' => 'cancel',
        ]);
        DB::table('api_refill')->insert([
            'api_id' => $this->providerId,
            'end_point' => self::REFILL_END_POINT,
            'success_response' => '{}',
            'method' => 'POST',
            'refill_id_key' => 'refill',
        ]);

        foreach (['cancel', 'refill'] as $type) {
            DB::table('api_request_param')->insert([
                'param_key' => 'order_id',
                'param_value' => 'order_id',
                'param_type' => 'table_column',
                'api_type' => $type,
                'api_id' => $this->providerId,
            ]);
        }
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();
        $username = self::PREFIX . '_user_' . Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('provider-response-action-logging-test-password'),
            'full_name' => 'ZZ Provlog Action Test',
            'email' => $username . '@example.test',
            'balance' => 1000000000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'whatsapp_number' => '081200000004',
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

    private function cleanupFixtures(): void
    {
        $providerIds = DB::table('api')
            ->where('name', 'like', self::PREFIX . '%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $userIds = DB::table('user')
            ->where('username', 'like', self::PREFIX . '%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $serviceIds = DB::table('service')
            ->where('name', 'like', self::SERVICE_PREFIX . '%')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $orderIds = $userIds !== []
            ? DB::table('order_list')
                ->whereIn('user_id', $userIds)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all()
            : [];

        if ($providerIds !== [] || $userIds !== [] || $orderIds !== []) {
            DB::table('service_provider_responses')
                ->where(function ($query) use ($providerIds, $userIds, $orderIds) {
                    if ($providerIds !== []) {
                        $query->orWhereIn('service_provider_id', $providerIds);
                    }
                    if ($userIds !== []) {
                        $query->orWhereIn('user_id', $userIds);
                    }
                    if ($orderIds !== []) {
                        $query->orWhereIn('order_id', $orderIds);
                    }
                })
                ->delete();
        }

        if ($userIds !== []) {
            DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
            DB::table('cancel_list')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();

            if (Schema::hasTable('log_balance_usage')) {
                DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            }
        }

        if ($serviceIds !== []) {
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }

        if ($providerIds !== []) {
            DB::table('api_request_param')->whereIn('api_id', $providerIds)->delete();
            DB::table('api_cancel')->whereIn('api_id', $providerIds)->delete();
            DB::table('api_refill')->whereIn('api_id', $providerIds)->delete();
            DB::table('api')->whereIn('id', $providerIds)->delete();
        }

        DB::table('service_category')->where('slug', self::CATEGORY_SLUG)->delete();

        if ($userIds !== []) {
            DB::table('user')->whereIn('id', $userIds)->delete();
        }
    }
}
