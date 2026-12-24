<?php

namespace Tests\Feature;

use App\Http\Controllers\User\OrderHistoryController;
use App\Models\OrderList;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use Throwable;

/**
 * Uji aksi Cancel/Refill di halaman riwayat order user (/order/history):
 *  - props list membawa flag kelayakan (is_refill, is_cancel, next_refill,
 *    next_cancel, refill_available, cancel_available), sedangkan detail
 *    show tetap tidak membocorkan field internal;
 *  - POST /order/refill/{id} dan /order/cancel/{id} memakai
 *    OrderActionService (refill default +24 jam, cancel web +24 jam/1440 menit),
 *    memvalidasi kepemilikan, flag layanan (is_refill/is_cancel),
 *    status + is_refund (refill hanya Success/Completed, cancel bukan status
 *    final, order yang sudah direfund selalu ditolak), dan cooldown
 *    next_refill/next_cancel — lalu membalas JSON atau redirect+flash.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — tidak pernah menulis
 * ke database lain. Data disposable berprefix `zz_orderact_test` (user,
 * provider api + api_cancel/api_refill/api_request_param, order_list,
 * cancel_list, refill_list) dibuat di setUp dan dibersihkan total di
 * tearDown (terverifikasi 0 sisa). Provider dipanggil lewat Http::fake
 * deterministik.
 */
class UserOrderActionsTest extends TestCase
{
    private const PREFIX = 'zz_orderact_test';

    private const CANCEL_END_POINT = 'https://zz-orderact.test/api/cancel';

    private const REFILL_END_POINT = 'https://zz-orderact.test/api/refill';

    private const REFILL_FAILED = 'Gagal Melakukan Permintaan Refill (Waktu Refill Sebelumnya Belum Selesai)';

    private const CANCEL_FAILED = 'Gagal Melakukan Permintaan cancel (Waktu cancel Sebelumnya Belum Selesai)';

    private ?User $testUser = null;

    private ?User $otherUser = null;

    private int $apiId = 0;

    private int $fakeSequence = 0;

    private ?string $cancelResponseBody = null;

    private Carbon $frozenNow;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('User order action tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach ([
            'user',
            'order_list',
            'cancel_list',
            'refill_list',
            'api',
            'api_cancel',
            'api_refill',
            'api_request_param',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('User order action tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        $this->frozenNow = Carbon::now();
        Carbon::setTestNow($this->frozenNow);

        $this->fakeSequence = 0;
        $this->cancelResponseBody = null;
        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, '/cancel')) {
                $this->fakeSequence++;

                if ($this->cancelResponseBody !== null) {
                    return Http::response($this->cancelResponseBody, 200);
                }

                return Http::response(['cancel' => 'zz-can-' . $this->fakeSequence], 200);
            }

            if (str_contains($url, '/refill')) {
                $this->fakeSequence++;

                return Http::response(['refill' => 'zz-ref-' . $this->fakeSequence], 200);
            }

            return Http::response(['status' => false], 404);
        });

        $this->cleanupTestData();
        $this->testUser = $this->makeTestUser('main');
        $this->otherUser = $this->makeTestUser('other');
        $this->apiId = $this->createApiFixture(manual: false);
    }

    protected function tearDown(): void
    {
        $remainingUsers = null;
        $remainingApis = null;

        try {
            $this->cleanupTestData();

            if (env('DB_DATABASE') === 'fp_test_dev') {
                try {
                    $remainingUsers = DB::table('user')
                        ->where('username', 'like', self::PREFIX . '%')
                        ->count();
                    $remainingApis = DB::table('api')
                        ->where('name', 'like', self::PREFIX . '%')
                        ->count();
                } catch (Throwable) {
                    $remainingUsers = null;
                    $remainingApis = null;
                }
            }
        } finally {
            $this->testUser = null;
            $this->otherUser = null;
            $this->apiId = 0;

            Carbon::setTestNow();

            if ($remainingUsers !== null) {
                $this->assertSame(0, $remainingUsers, 'Cleanup must leave zero zz_orderact_test users.');
            }

            if ($remainingApis !== null) {
                $this->assertSame(0, $remainingApis, 'Cleanup must leave zero zz_orderact_test api rows.');
            }

            parent::tearDown();
        }
    }

    public function test_index_exposes_action_fields_and_detail_keeps_internal_fields_hidden(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $future = now()->addHour()->toDateTimeString();

        $readyId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 1,
            'is_cancel' => 1,
            'next_refill' => $past,
            'next_cancel' => $future,
        ]);
        $freshId = $this->createOrderRow($this->testUser, [
            'is_refill' => 0,
            'is_cancel' => 0,
            'next_refill' => null,
            'next_cancel' => null,
        ]);

        $props = $this->indexProps($this->testUser);
        $rows = collect($props['orders']['data'] ?? [])->keyBy('id');

        $this->assertTrue($rows->has($readyId));
        $this->assertTrue($rows->has($freshId));

        $ready = $rows[$readyId];
        foreach ([
            'id',
            'service_id',
            'service',
            'target',
            'quantity',
            'price',
            'status',
            'start_count',
            'remains',
            'created_at',
        ] as $legacyField) {
            $this->assertArrayHasKey($legacyField, $ready, "List row must keep legacy field {$legacyField}.");
        }

        $this->assertFalse($ready['is_refund']);
        $this->assertTrue($ready['is_refill']);
        $this->assertTrue($ready['is_cancel']);
        $this->assertSame($past, $ready['next_refill']);
        $this->assertSame($future, $ready['next_cancel']);
        $this->assertTrue($ready['refill_available']);
        $this->assertFalse($ready['cancel_available']);

        $fresh = $rows[$freshId];
        $this->assertFalse($fresh['is_refund']);
        $this->assertFalse($fresh['is_refill']);
        $this->assertFalse($fresh['is_cancel']);
        $this->assertNull($fresh['next_refill']);
        $this->assertNull($fresh['next_cancel']);
        $this->assertFalse($fresh['refill_available']);
        $this->assertFalse($fresh['cancel_available']);

        // Detail (JSON) tetap hanya field aman lama.
        $detail = $this->actingAs($this->testUser, 'web')
            ->getJson('/order/history/' . $readyId)
            ->assertOk()
            ->json('order');

        $this->assertIsArray($detail);
        foreach ([
            'is_refill',
            'is_cancel',
            'next_refill',
            'next_cancel',
            'refill_available',
            'cancel_available',
            'profit',
            'total_refund',
            'ip_address',
            'api_id',
            'api_order_id',
            'api_log_order',
            'api_log_status',
        ] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $detail, "Detail order must not expose {$hidden}.");
        }
        $this->assertArrayHasKey('updated_at', $detail);
        $this->assertArrayHasKey('custom_comments', $detail);
        $this->assertArrayHasKey('is_api', $detail);
        $this->assertArrayHasKey('is_refund', $detail);

        // Detail via Inertia juga tidak membocorkan field internal/flag aksi.
        $this->actingAs($this->testUser, 'web')
            ->get('/order/history/' . $readyId)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('user/order/detail')
                ->where('order.id', $readyId)
                ->missing('order.is_refill')
                ->missing('order.is_cancel')
                ->missing('order.next_refill')
                ->missing('order.next_cancel')
                ->missing('order.refill_available')
                ->missing('order.cancel_available'));
    }

    public function test_index_refill_available_requires_flag_and_cooldown(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $future = now()->addHour()->toDateTimeString();

        $rows = [
            'success_past' => [
                'status' => 'Success',
                'is_refill' => 1,
                'next_refill' => $past,
                'expected' => true,
            ],
            'completed_past' => [
                'status' => 'Completed',
                'is_refill' => 1,
                'next_refill' => $past,
                'expected' => true,
            ],
            'completed_trim_case_past' => [
                'status' => '  cOmPlEtEd ',
                'is_refill' => 1,
                'next_refill' => $past,
                'expected' => true,
            ],
            'success_null_cooldown' => [
                'status' => 'Success',
                'is_refill' => 1,
                'next_refill' => null,
                'expected' => true,
            ],
            'pending_past' => [
                'status' => 'Pending',
                'is_refill' => 1,
                'next_refill' => $past,
                'expected' => true,
            ],
            'processing_past' => [
                'status' => 'Processing',
                'is_refill' => 1,
                'next_refill' => $past,
                'expected' => true,
            ],
            'in_progress_past' => [
                'status' => 'In progress',
                'is_refill' => 1,
                'next_refill' => $past,
                'expected' => true,
            ],
            'error_past' => [
                'status' => 'Error',
                'is_refill' => 1,
                'next_refill' => $past,
                'expected' => true,
            ],
            'partial_past' => [
                'status' => 'Partial',
                'is_refill' => 1,
                'next_refill' => $past,
                'expected' => true,
            ],
            'success_future' => [
                'status' => 'Success',
                'is_refill' => 1,
                'next_refill' => $future,
                'expected' => false,
            ],
            'success_flag_off' => [
                'status' => 'Success',
                'is_refill' => 0,
                'next_refill' => $past,
                'expected' => false,
            ],
        ];

        $ids = [];
        foreach ($rows as $key => $row) {
            unset($row['expected']);
            $ids[$key] = $this->createOrderRow($this->testUser, $row);
        }

        $indexed = collect($this->indexProps($this->testUser)['orders']['data'] ?? [])->keyBy('id');

        foreach ($rows as $key => $row) {
            $this->assertTrue($indexed->has($ids[$key]), "Order {$key} must appear in index.");
            $this->assertSame(
                $row['expected'],
                $indexed[$ids[$key]]['refill_available'],
                "refill_available mismatch for case {$key}."
            );
        }
    }

    public function test_index_cancel_available_requires_flag_and_cooldown(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $future = now()->addHour()->toDateTimeString();

        $rows = [
            'pending_past' => [
                'status' => 'Pending',
                'is_cancel' => 1,
                'next_cancel' => $past,
                'expected' => true,
            ],
            'processing_null' => [
                'status' => 'Processing',
                'is_cancel' => 1,
                'next_cancel' => null,
                'expected' => true,
            ],
            'in_progress_past' => [
                'status' => 'In progress',
                'is_cancel' => 1,
                'next_cancel' => $past,
                'expected' => true,
            ],
            'error_past' => [
                'status' => 'Error',
                'is_cancel' => 1,
                'next_cancel' => $past,
                'expected' => true,
            ],
            'partial_past' => [
                'status' => 'Partial',
                'is_cancel' => 1,
                'next_cancel' => $past,
                'expected' => true,
            ],
            'success_past' => [
                'status' => 'Success',
                'is_cancel' => 1,
                'next_cancel' => $past,
                'expected' => true,
            ],
            'completed_past' => [
                'status' => 'Completed',
                'is_cancel' => 1,
                'next_cancel' => $past,
                'expected' => true,
            ],
            'success_trim_case_past' => [
                'status' => '  sUcCeSs ',
                'is_cancel' => 1,
                'next_cancel' => $past,
                'expected' => true,
            ],
            'success_null_cooldown' => [
                'status' => 'Success',
                'is_cancel' => 1,
                'next_cancel' => null,
                'expected' => true,
            ],
            'pending_future' => [
                'status' => 'Pending',
                'is_cancel' => 1,
                'next_cancel' => $future,
                'expected' => false,
            ],
            'pending_flag_off' => [
                'status' => 'Pending',
                'is_cancel' => 0,
                'next_cancel' => null,
                'expected' => false,
            ],
        ];

        $ids = [];
        foreach ($rows as $key => $row) {
            unset($row['expected']);
            $ids[$key] = $this->createOrderRow($this->testUser, $row);
        }

        $indexed = collect($this->indexProps($this->testUser)['orders']['data'] ?? [])->keyBy('id');

        foreach ($rows as $key => $row) {
            $this->assertTrue($indexed->has($ids[$key]), "Order {$key} must appear in index.");
            $this->assertSame(
                $row['expected'],
                $indexed[$ids[$key]]['cancel_available'],
                "cancel_available mismatch for case {$key}."
            );
        }
    }

    public function test_refill_success_and_cooldown_or_flag_rejection(): void
    {
        $orderId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 1,
            'next_refill' => now()->subDay()->toDateTimeString(),
        ]);

        $response = $this->actingAs($this->testUser, 'web')
            ->postJson('/order/refill/' . $orderId)
            ->assertOk()
            ->assertJson([
                'status' => true,
                'message' => 'Refill berhasil diproses',
                'data' => ['order_id' => $orderId],
            ]);

        $payload = $response->json();
        $this->assertSame(['refill_id', 'order_id'], array_keys($payload['data'] ?? []));
        $this->assertIsInt($payload['data']['refill_id'] ?? null);
        $refillId = (int) $payload['data']['refill_id'];
        $this->assertGreaterThan(0, $refillId);

        $this->assertDatabaseHas('refill_list', [
            'id' => $refillId,
            'user_id' => $this->testUser->id,
            'order_id' => $orderId,
            'api_id' => $this->apiId,
            'status' => 'Pending',
        ]);
        $this->assertStringStartsWith(
            'zz-ref-',
            (string) DB::table('refill_list')->where('id', $refillId)->value('api_refill_id')
        );
        $this->assertSame(
            now()->addDay()->toDateTimeString(),
            (string) DB::table('order_list')->where('id', $orderId)->value('next_refill')
        );
        Http::assertSent(fn ($request) => $request->url() === self::REFILL_END_POINT);
        Http::assertSentCount(1);

        // Cooldown: permintaan kedua ditolak 422 tanpa HTTP maupun insert.
        $this->actingAs($this->testUser, 'web')
            ->postJson('/order/refill/' . $orderId)
            ->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => self::REFILL_FAILED,
            ]);
        $this->assertSame(1, DB::table('refill_list')->where('order_id', $orderId)->count());
        Http::assertSentCount(1);

        // Flag is_refill != 1 ditolak sebelum memanggil service.
        $disabledId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 0,
            'next_refill' => now()->subDay()->toDateTimeString(),
        ]);

        $this->actingAs($this->testUser, 'web')
            ->postJson('/order/refill/' . $disabledId)
            ->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'Refill belum bisa digunakan.',
            ]);
        $this->assertSame(0, DB::table('refill_list')->where('order_id', $disabledId)->count());

        // Status selain Success/Completed ditolak 422 tanpa HTTP maupun insert.
        $rejectedStatuses = ['Pending', 'Processing', 'In progress', 'Error', 'Partial'];
        foreach ($rejectedStatuses as $status) {
            $rejectedOrderId = $this->createOrderRow($this->testUser, [
                'status' => $status,
                'is_refill' => 1,
                'next_refill' => now()->subDay()->toDateTimeString(),
            ]);

            $this->actingAs($this->testUser, 'web')
                ->postJson('/order/refill/' . $rejectedOrderId)
                ->assertStatus(422)
                ->assertJson([
                    'status' => false,
                    'message' => 'Refill belum bisa digunakan.',
                ]);
            $this->assertSame(0, DB::table('refill_list')->where('order_id', $rejectedOrderId)->count());
        }

        // Order yang sudah direfund selalu ditolak.
        $refundedOrderId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refund' => 1,
            'is_refill' => 1,
            'next_refill' => now()->subDay()->toDateTimeString(),
        ]);

        $this->actingAs($this->testUser, 'web')
            ->postJson('/order/refill/' . $refundedOrderId)
            ->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'Refill belum bisa digunakan.',
            ]);
        $this->assertSame(0, DB::table('refill_list')->where('order_id', $refundedOrderId)->count());
        Http::assertSentCount(1);

        // Status Success/Completed (trim + case-insensitive) tetap diizinkan.
        $allowedStatuses = ['Completed', ' completed ', 'SUCCESS'];
        foreach ($allowedStatuses as $status) {
            $statusOrderId = $this->createOrderRow($this->testUser, [
                'status' => $status,
                'is_refill' => 1,
                'next_refill' => now()->subDay()->toDateTimeString(),
            ]);

            $statusResponse = $this->actingAs($this->testUser, 'web')
                ->postJson('/order/refill/' . $statusOrderId)
                ->assertOk()
                ->assertJson([
                    'status' => true,
                    'message' => 'Refill berhasil diproses',
                    'data' => ['order_id' => $statusOrderId],
                ]);

            $statusRefillId = (int) $statusResponse->json('data.refill_id');
            $this->assertGreaterThan(0, $statusRefillId);

            $this->assertDatabaseHas('refill_list', [
                'id' => $statusRefillId,
                'user_id' => $this->testUser->id,
                'order_id' => $statusOrderId,
                'api_id' => $this->apiId,
                'status' => 'Pending',
            ]);
            $this->assertStringStartsWith(
                'zz-ref-',
                (string) DB::table('refill_list')->where('id', $statusRefillId)->value('api_refill_id')
            );
            $this->assertSame(
                now()->addDay()->toDateTimeString(),
                (string) DB::table('order_list')->where('id', $statusOrderId)->value('next_refill')
            );
        }
        Http::assertSentCount(1 + count($allowedStatuses));
    }

    public function test_cancel_success_cooldown_and_flag_rejection(): void
    {
        $past = now()->subDay()->toDateTimeString();
        $orderId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_cancel' => 1,
            'next_cancel' => $past,
        ]);

        $response = $this->actingAs($this->testUser, 'web')
            ->postJson('/order/cancel/' . $orderId)
            ->assertOk()
            ->assertJson([
                'status' => true,
                'message' => 'Cancel berhasil diproses, Mohon tunggu 10-20 Menit',
                'data' => ['order_id' => $orderId],
            ]);

        $payload = $response->json();
        $this->assertSame(['cancel_id', 'order_id'], array_keys($payload['data'] ?? []));
        $this->assertIsInt($payload['data']['cancel_id'] ?? null);
        $cancelId = (int) $payload['data']['cancel_id'];
        $this->assertGreaterThan(0, $cancelId);

        $this->assertDatabaseHas('cancel_list', [
            'id' => $cancelId,
            'user_id' => $this->testUser->id,
            'order_id' => $orderId,
            'api_id' => $this->apiId,
        ]);
        $this->assertStringStartsWith(
            'zz-can-',
            (string) DB::table('cancel_list')->where('id', $cancelId)->value('api_cancel_id')
        );
        $this->assertSame(
            now()->addMinutes(1440)->toDateTimeString(),
            (string) DB::table('order_list')->where('id', $orderId)->value('next_cancel')
        );
        Http::assertSent(fn ($request) => $request->url() === self::CANCEL_END_POINT);
        Http::assertSentCount(1);

        // Cooldown 24 jam (1440 menit): permintaan kedua ditolak 422 tanpa HTTP/insert.
        $this->actingAs($this->testUser, 'web')
            ->postJson('/order/cancel/' . $orderId)
            ->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => self::CANCEL_FAILED,
            ]);
        $this->assertSame(1, DB::table('cancel_list')->where('order_id', $orderId)->count());
        Http::assertSentCount(1);

        // Status final/terminal ditolak 422 tanpa HTTP maupun insert.
        $rejectedStatuses = ['Success', '  cOmPlEtEd ', 'Error', 'Partial', 'Canceled', 'Cancelled'];
        foreach ($rejectedStatuses as $status) {
            $rejectedOrderId = $this->createOrderRow($this->testUser, [
                'status' => $status,
                'is_cancel' => 1,
                'next_cancel' => $past,
            ]);

            $this->actingAs($this->testUser, 'web')
                ->postJson('/order/cancel/' . $rejectedOrderId)
                ->assertStatus(422)
                ->assertJson([
                    'status' => false,
                    'message' => 'Pesanan tidak dapat dibatalkan.',
                ]);
            $this->assertSame(0, DB::table('cancel_list')->where('order_id', $rejectedOrderId)->count());
        }

        // Order yang sudah direfund selalu ditolak.
        $refundedId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_refund' => 1,
            'is_cancel' => 1,
            'next_cancel' => $past,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->postJson('/order/cancel/' . $refundedId)
            ->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'Pesanan tidak dapat dibatalkan.',
            ]);
        $this->assertSame(0, DB::table('cancel_list')->where('order_id', $refundedId)->count());
        Http::assertSentCount(1);

        // Status non-final tetap diizinkan.
        $allowedStatuses = ['Processing', 'In progress', 'processing'];
        foreach ($allowedStatuses as $status) {
            $statusOrderId = $this->createOrderRow($this->testUser, [
                'status' => $status,
                'is_cancel' => 1,
                'next_cancel' => $past,
            ]);

            $statusResponse = $this->actingAs($this->testUser, 'web')
                ->postJson('/order/cancel/' . $statusOrderId)
                ->assertOk()
                ->assertJson([
                    'status' => true,
                    'message' => 'Cancel berhasil diproses, Mohon tunggu 10-20 Menit',
                    'data' => ['order_id' => $statusOrderId],
                ]);

            $statusCancelId = (int) $statusResponse->json('data.cancel_id');
            $this->assertGreaterThan(0, $statusCancelId);

            $this->assertDatabaseHas('cancel_list', [
                'id' => $statusCancelId,
                'user_id' => $this->testUser->id,
                'order_id' => $statusOrderId,
                'api_id' => $this->apiId,
            ]);
            $this->assertStringStartsWith(
                'zz-can-',
                (string) DB::table('cancel_list')->where('id', $statusCancelId)->value('api_cancel_id')
            );
            $this->assertSame(
                now()->addMinutes(1440)->toDateTimeString(),
                (string) DB::table('order_list')->where('id', $statusOrderId)->value('next_cancel')
            );
        }

        // Flag layanan is_cancel != 1 tetap ditolak tanpa HTTP/insert.
        $disabledId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_cancel' => 0,
            'next_cancel' => $past,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->postJson('/order/cancel/' . $disabledId)
            ->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'Pesanan tidak dapat dibatalkan.',
            ]);
        $this->assertSame(0, DB::table('cancel_list')->where('order_id', $disabledId)->count());

        Http::assertSentCount(1 + count($allowedStatuses));
    }

    public function test_cancel_with_four_byte_emoji_service_and_provider_log_is_stored_safely(): void
    {
        // Mojibake UTF-8 yang dibaca sebagai Windows-1252: setelah repairName()
        // menjadi emoji 4-byte (🚀) yang ditolak kolom utf8mb3 cancel_list.
        $serviceMojibake = mb_convert_encoding('zz orderact 🚀 service', 'UTF-8', 'Windows-1252');
        $targetMojibake = mb_convert_encoding('https://example.test/zz_orderact_test/🚀', 'UTF-8', 'Windows-1252');

        $orderId = $this->createOrderRow($this->testUser, [
            'service' => $serviceMojibake,
            'target' => $targetMojibake,
            'status' => 'Pending',
            'is_cancel' => 1,
            'next_cancel' => now()->subDay()->toDateTimeString(),
        ]);

        $order = OrderList::query()->findOrFail($orderId);
        $this->assertStringContainsString('🚀', (string) $order->service, 'Accessor harus memulihkan emoji dari mojibake.');

        // Body gateway berisi emoji 4-byte (raw string, bukan array) agar
        // api_cancel_id dan api_log_cancel ikut teruji.
        $this->cancelResponseBody = '{"cancel":"zz-can-🚀-1","note":"emoji 🚀 log"}';

        $response = $this->actingAs($this->testUser, 'web')
            ->postJson('/order/cancel/' . $orderId)
            ->assertOk()
            ->assertJson([
                'status' => true,
                'message' => 'Cancel berhasil diproses, Mohon tunggu 10-20 Menit',
                'data' => ['order_id' => $orderId],
            ]);

        $cancelId = (int) $response->json('data.cancel_id');
        $this->assertGreaterThan(0, $cancelId);

        $cancel = DB::table('cancel_list')->where('id', $cancelId)->first();
        $this->assertNotNull($cancel, 'Cancel dengan emoji 4-byte harus tetap membuat baris cancel_list.');

        foreach (['service', 'target', 'api_cancel_id', 'api_log_cancel'] as $column) {
            $raw = (string) $cancel->{$column};
            $this->assertTrue(mb_check_encoding($raw, 'UTF-8'), "cancel_list.{$column} harus UTF-8 valid.");
            $this->assertSame(
                0,
                preg_match('/[\x{10000}-\x{10FFFF}]/u', $raw),
                "cancel_list.{$column} tidak boleh mengandung code point > U+FFFF."
            );
        }

        $this->assertStringContainsString('zz orderact', (string) $cancel->service);
        $this->assertStringContainsString('service', (string) $cancel->service);
        $this->assertStringContainsString('zz_orderact_test', (string) $cancel->target);
        $this->assertStringStartsWith('zz-can-', (string) $cancel->api_cancel_id);
        $this->assertStringContainsString('emoji', (string) $cancel->api_log_cancel);

        Http::assertSent(fn ($request) => $request->url() === self::CANCEL_END_POINT);
        Http::assertSentCount(1);
    }

    public function test_refill_and_cancel_truncate_long_service_and_target_to_legacy_varchar_width(): void
    {
        // order_list.service/target bertipe text (utf8mb3), sedangkan kolom
        // cancel_list/refill_list adalah varchar(111). Susun nilai >111 karakter:
        // 111 karakter pertama memuat multibyte BMP (é, 中) dan emoji 4-byte
        // diletakkan SETELAH batas potong (via mojibake agar bisa disimpan di
        // order_list utf8mb3 lalu dipulihkan accessor service).
        $emojiMojibake = mb_convert_encoding('🚀', 'UTF-8', 'Windows-1252');

        $serviceCore = str_repeat('S', 108) . 'é中Z';
        $this->assertSame(111, mb_strlen($serviceCore, 'UTF-8'));
        $serviceStored = $serviceCore . $emojiMojibake . str_repeat('x', 20);

        $targetCore = 'https://example.test/' . self::PREFIX . '/' . str_repeat('t', 70) . 'é中Z';
        $this->assertSame(111, mb_strlen($targetCore, 'UTF-8'));
        $targetStored = $targetCore . $emojiMojibake . str_repeat('y', 20);

        $refillOrderId = $this->createOrderRow($this->testUser, [
            'service' => $serviceStored,
            'target' => $targetStored,
            'status' => 'Success',
            'is_refill' => 1,
            'next_refill' => now()->subDay()->toDateTimeString(),
        ]);

        $cancelOrderId = $this->createOrderRow($this->testUser, [
            'service' => $serviceStored,
            'target' => $targetStored,
            'status' => 'Pending',
            'is_cancel' => 1,
            'next_cancel' => now()->subDay()->toDateTimeString(),
        ]);

        $refillOrder = OrderList::query()->findOrFail($refillOrderId);
        $this->assertStringContainsString('🚀', (string) $refillOrder->service);
        $expectedService = mb_substr((string) $refillOrder->service, 0, 111, 'UTF-8');
        $this->assertSame($serviceCore, $expectedService);

        $refillResponse = $this->actingAs($this->testUser, 'web')
            ->postJson('/order/refill/' . $refillOrderId)
            ->assertOk()
            ->assertJson([
                'status' => true,
                'message' => 'Refill berhasil diproses',
                'data' => ['order_id' => $refillOrderId],
            ]);

        $refillId = (int) $refillResponse->json('data.refill_id');
        $this->assertGreaterThan(0, $refillId);

        $refill = DB::table('refill_list')->where('id', $refillId)->first();
        $this->assertNotNull($refill, 'Refill dengan service/target panjang harus membuat baris refill_list.');
        $this->assertSame($expectedService, $refill->service);
        $this->assertSame($serviceCore, $refill->service);
        $this->assertSame($targetCore, $refill->target);
        $this->assertSame(111, mb_strlen((string) $refill->service, 'UTF-8'));
        $this->assertSame(111, mb_strlen((string) $refill->target, 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $refill->service, 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $refill->target, 'UTF-8'));
        $this->assertSame('Pending', (string) $refill->status);

        $cancelResponse = $this->actingAs($this->testUser, 'web')
            ->postJson('/order/cancel/' . $cancelOrderId)
            ->assertOk()
            ->assertJson([
                'status' => true,
                'message' => 'Cancel berhasil diproses, Mohon tunggu 10-20 Menit',
                'data' => ['order_id' => $cancelOrderId],
            ]);

        $cancelId = (int) $cancelResponse->json('data.cancel_id');
        $this->assertGreaterThan(0, $cancelId);

        $cancel = DB::table('cancel_list')->where('id', $cancelId)->first();
        $this->assertNotNull($cancel, 'Cancel dengan service/target panjang harus membuat baris cancel_list.');
        $this->assertSame($expectedService, $cancel->service);
        $this->assertSame($serviceCore, $cancel->service);
        $this->assertSame($targetCore, $cancel->target);
        $this->assertSame(111, mb_strlen((string) $cancel->service, 'UTF-8'));
        $this->assertSame(111, mb_strlen((string) $cancel->target, 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $cancel->service, 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $cancel->target, 'UTF-8'));
        $this->assertLessThanOrEqual(111, mb_strlen((string) $cancel->api_cancel_id, 'UTF-8'));
        $this->assertLessThanOrEqual(111, mb_strlen((string) $cancel->api_log_cancel, 'UTF-8'));

        Http::assertSentCount(2);
    }

    public function test_manual_provider_refill_and_cancel_run_without_http(): void
    {
        $manualApiId = $this->createApiFixture(manual: true);
        $past = now()->subDay()->toDateTimeString();

        $cancelOrderId = $this->createOrderRow($this->testUser, [
            'api_id' => $manualApiId,
            'is_cancel' => 1,
            'status' => 'Pending',
            'next_cancel' => $past,
        ]);

        $cancel = $this->actingAs($this->testUser, 'web')
            ->postJson('/order/cancel/' . $cancelOrderId)
            ->assertOk();
        $cancelId = (int) $cancel->json('data.cancel_id');
        $this->assertGreaterThan(0, $cancelId);
        $this->assertSame(
            0,
            (int) DB::table('cancel_list')->where('id', $cancelId)->value('api_cancel_id')
        );
        $this->assertSame(
            0,
            (int) DB::table('cancel_list')->where('id', $cancelId)->value('api_log_cancel')
        );
        $this->assertSame(
            now()->addMinutes(1440)->toDateTimeString(),
            (string) DB::table('order_list')->where('id', $cancelOrderId)->value('next_cancel')
        );

        // Order terpisah untuk refill dengan status yang lolos gerbang.
        $refillOrderId = $this->createOrderRow($this->testUser, [
            'api_id' => $manualApiId,
            'is_refill' => 1,
            'status' => 'Success',
            'next_refill' => $past,
        ]);

        $refill = $this->actingAs($this->testUser, 'web')
            ->postJson('/order/refill/' . $refillOrderId)
            ->assertOk();
        $refillId = (int) $refill->json('data.refill_id');
        $this->assertGreaterThan(0, $refillId);
        $this->assertSame(
            0,
            (int) DB::table('refill_list')->where('id', $refillId)->value('api_refill_id')
        );
        $this->assertSame(
            0,
            (int) DB::table('refill_list')->where('id', $refillId)->value('api_log_refill')
        );
        $this->assertSame(
            now()->addDay()->toDateTimeString(),
            (string) DB::table('order_list')->where('id', $refillOrderId)->value('next_refill')
        );

        Http::assertNothingSent();
    }

    public function test_foreign_order_returns_404_json_and_redirect_flash(): void
    {
        $otherOrderId = $this->createOrderRow($this->otherUser, [
            'is_refill' => 1,
            'is_cancel' => 1,
            'next_refill' => now()->subDay()->toDateTimeString(),
            'next_cancel' => now()->subDay()->toDateTimeString(),
        ]);

        $this->actingAs($this->testUser, 'web')
            ->postJson('/order/refill/' . $otherOrderId)
            ->assertStatus(404)
            ->assertExactJson([
                'status' => false,
                'message' => 'Pesanan tidak ditemukan',
            ]);

        $this->actingAs($this->testUser, 'web')
            ->postJson('/order/cancel/' . $otherOrderId)
            ->assertStatus(404)
            ->assertExactJson([
                'status' => false,
                'message' => 'Pesanan tidak ditemukan',
            ]);

        $this->actingAs($this->testUser, 'web')
            ->post('/order/refill/' . $otherOrderId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseError', 'Pesanan tidak ditemukan.');

        $this->actingAs($this->testUser, 'web')
            ->post('/order/cancel/' . $otherOrderId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseError', 'Pesanan tidak ditemukan.');

        $this->assertSame(0, DB::table('refill_list')->where('order_id', $otherOrderId)->count());
        $this->assertSame(0, DB::table('cancel_list')->where('order_id', $otherOrderId)->count());
        Http::assertNothingSent();
    }

    public function test_non_json_requests_redirect_with_success_and_error_flash(): void
    {
        $past = now()->subDay()->toDateTimeString();

        $refillOrderId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 1,
            'next_refill' => $past,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->post('/order/refill/' . $refillOrderId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseSuccess', 'Refill berhasil diproses');

        // Cooldown exception pada request form juga menjadi flash responseError.
        $this->actingAs($this->testUser, 'web')
            ->post('/order/refill/' . $refillOrderId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseError', self::REFILL_FAILED);

        $cancelOrderId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_cancel' => 1,
            'next_cancel' => $past,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->post('/order/cancel/' . $cancelOrderId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseSuccess', 'Cancel berhasil diproses, Mohon tunggu 10-20 Menit');

        $disabledRefillId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 0,
            'next_refill' => $past,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->post('/order/refill/' . $disabledRefillId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseError', 'Refill belum bisa digunakan.');

        // Status Pending untuk refill ditolak lewat request form (flash error).
        $pendingRefillId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_refill' => 1,
            'next_refill' => $past,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->post('/order/refill/' . $pendingRefillId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseError', 'Refill belum bisa digunakan.');

        // Status Success untuk cancel ditolak lewat request form (flash error).
        $successCancelOrderId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_cancel' => 1,
            'next_cancel' => $past,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->post('/order/cancel/' . $successCancelOrderId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseError', 'Pesanan tidak dapat dibatalkan.');

        // Cooldown cancel pada request form juga menjadi flash responseError.
        $this->actingAs($this->testUser, 'web')
            ->post('/order/cancel/' . $cancelOrderId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseError', self::CANCEL_FAILED);

        // Flag cancel mati tetap error.
        $disabledCancelId = $this->createOrderRow($this->testUser, [
            'status' => 'Pending',
            'is_cancel' => 0,
            'next_cancel' => $past,
        ]);

        $this->actingAs($this->testUser, 'web')
            ->post('/order/cancel/' . $disabledCancelId)
            ->assertRedirect('/order/history')
            ->assertSessionHas('responseError', 'Pesanan tidak dapat dibatalkan.');
    }

    public function test_inertia_header_with_json_accept_still_redirects_and_flashes(): void
    {
        $orderId = $this->createOrderRow($this->testUser, [
            'status' => 'Success',
            'is_refill' => 1,
            'next_refill' => now()->subDay()->toDateTimeString(),
        ]);

        $response = $this->actingAs($this->testUser, 'web')
            ->withHeaders([
                'X-Inertia' => 'true',
                'Accept' => 'application/json',
            ])
            ->post('/order/refill/' . $orderId);

        $response->assertRedirect('/order/history');
        $response->assertSessionHas('responseSuccess', 'Refill berhasil diproses');
        $this->assertSame(1, DB::table('refill_list')->where('order_id', $orderId)->count());
    }

    private function indexProps(User $user): array
    {
        $request = Request::create('/order/history', 'GET', server: [
            'HTTP_X_INERTIA' => 'true',
        ]);
        $request->setUserResolver(fn () => $user);

        $response = app(OrderHistoryController::class)->index($request);
        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('user/order/history', $payload['component'] ?? null);

        return $payload['props'] ?? [];
    }

    private function createOrderRow(User $user, array $overrides = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $user->id,
            'service_id' => 0,
            'service' => 'zz orderact service',
            'target' => 'https://example.test/' . self::PREFIX . '/' . Str::lower(Str::random(8)),
            'quantity' => 1,
            'price' => 0,
            'profit' => 0,
            'status' => 'Pending',
            'is_api' => 1,
            'is_refund' => 0,
            'is_refill' => 1,
            'is_cancel' => 1,
            'total_refund' => 0,
            'api_id' => $this->apiId,
            'api_order_id' => 'zz-orderact-' . Str::lower(Str::random(8)),
            'ip_address' => '127.0.0.1',
            'next_refill' => null,
            'next_cancel' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function createApiFixture(bool $manual): int
    {
        $apiId = (int) DB::table('api')->insertGetId([
            'name' => self::PREFIX . '_api_' . Str::lower(Str::random(8)),
            'api_id' => 'zz-orderact-' . Str::lower(Str::random(8)),
            'api_key' => Str::random(16),
            'secret_key' => Str::random(16),
            'is_manual' => $manual ? 1 : 0,
            'status' => 1,
        ]);

        if ($manual) {
            return $apiId;
        }

        DB::table('api_cancel')->insert([
            'api_id' => $apiId,
            'end_point' => self::CANCEL_END_POINT,
            'success_response' => '{}',
            'method' => 'POST',
            'cancel_id_key' => 'cancel',
        ]);
        DB::table('api_refill')->insert([
            'api_id' => $apiId,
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
                'api_id' => $apiId,
            ]);
        }

        return $apiId;
    }

    private function makeTestUser(string $suffix): User
    {
        $now = now()->toDateTimeString();
        $username = self::PREFIX . '_' . $suffix . '_' . Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('user-order-actions-test-password'),
            'full_name' => 'User Order Actions Test',
            'email' => $username . '@example.test',
            'balance' => 1000000000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'whatsapp_number' => '081200000003',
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

    private function cleanupTestData(): void
    {
        $apiIds = DB::table('api')
            ->where('name', 'like', self::PREFIX . '%')
            ->pluck('id');

        if ($apiIds->isNotEmpty()) {
            DB::table('api_request_param')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_cancel')->whereIn('api_id', $apiIds)->delete();
            DB::table('api_refill')->whereIn('api_id', $apiIds)->delete();
            DB::table('api')->whereIn('id', $apiIds)->delete();
        }

        $userIds = DB::table('user')
            ->where('username', 'like', self::PREFIX . '%')
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        DB::table('refill_list')->whereIn('user_id', $userIds)->delete();
        DB::table('cancel_list')->whereIn('user_id', $userIds)->delete();
        DB::table('order_list')->whereIn('user_id', $userIds)->delete();

        if (Schema::hasTable('log_balance_usage')) {
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        }

        DB::table('user')->whereIn('id', $userIds)->delete();
    }
}
