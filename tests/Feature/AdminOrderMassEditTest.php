<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\OrderController;
use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji ubah massal order admin (padanan CI admin/Order::mass_edit /
 * bulk_update) dan boolean aksi admin (can_force_refill / can_force_cancel).
 * WAJIB DB_DATABASE=fp_test_dev — test membuat data disposable berawalan
 * "zz_mass_edit_"/"zz-mass-edit-" dan selalu membersihkannya di tearDown.
 */
class AdminOrderMassEditTest extends TestCase
{
    private const OWNER_USERNAME = 'zz_mass_edit_owner';

    private const PLAIN_ADMIN_USERNAME = 'zz_mass_edit_admin';

    private const USER_USERNAME = 'zz_mass_edit_user';

    private const ORDER_TARGET_PREFIX = 'zz-mass-edit-';

    private const OLD_TIMESTAMP = '2020-01-01 00:00:00';

    private Admin $owner;

    private Admin $plainAdmin;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin order mass edit tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        $this->owner = $this->makeAdmin(self::OWNER_USERNAME, 'owner');
        $this->plainAdmin = $this->makeAdmin(self::PLAIN_ADMIN_USERNAME, 'admin');
        $this->userId = $this->makeUser(self::USER_USERNAME);
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_owner_can_open_mass_edit_with_ids_string_and_editable_flags(): void
    {
        $this->actingAs($this->owner, 'admin');

        $statuses = ['Pending', 'Processing', 'In progress', 'Success', 'Error', 'Partial', 'Refunded'];
        $expectedEditable = [
            'Pending' => true,
            'Processing' => true,
            'In progress' => true,
            'Success' => false,
            'Error' => false,
            'Partial' => false,
            'Refunded' => true,
        ];

        $idsByStatus = [];
        $startCounts = [];
        $remains = [];

        foreach ($statuses as $index => $status) {
            $startCount = 10 + $index;
            $remain = 20 + $index;

            $id = $this->makeOrder($status, [
                'start_count' => $startCount,
                'remains' => $remain,
            ]);

            $idsByStatus[$status] = $id;
            $startCounts[$id] = $startCount;
            $remains[$id] = $remain;
        }

        $request = $this->inertiaRequest('/admin/order/mass-edit', [
            'ids' => implode(',', array_values($idsByStatus)),
        ], $this->owner);

        $response = app(OrderController::class)->massEdit($request);

        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('admin/orders/MassEdit', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertSame(OrderController::STATUSES, $props['statuses'] ?? null);
        $this->assertSame(
            ['Pending', 'In progress', 'Processing', 'Success', 'Error', 'Partial'],
            $props['statuses'] ?? null
        );

        $orders = $props['orders'] ?? null;
        $this->assertIsArray($orders);
        $this->assertCount(count($statuses), $orders);

        $expectedIds = array_values($idsByStatus);
        rsort($expectedIds);
        $this->assertSame($expectedIds, array_column($orders, 'id'));

        foreach ($orders as $row) {
            $this->assertSame(
                ['id', 'start_count', 'remains', 'status', 'editable'],
                array_keys($row)
            );

            $id = $row['id'];
            $this->assertIsInt($id);
            $this->assertIsInt($row['start_count']);
            $this->assertIsInt($row['remains']);
            $this->assertSame($startCounts[$id], $row['start_count']);
            $this->assertSame($remains[$id], $row['remains']);
            $this->assertSame($expectedEditable[$row['status']], $row['editable']);
        }
    }

    public function test_owner_can_open_mass_edit_with_legacy_order_id_alias_and_array_input(): void
    {
        $this->actingAs($this->owner, 'admin');

        $firstId = $this->makeOrder('Pending');
        $secondId = $this->makeOrder('Processing');
        $controller = app(OrderController::class);

        $legacyRequest = $this->inertiaRequest(
            '/admin/order/mass_edit',
            ['order_id' => $firstId.','.$secondId],
            $this->owner,
            'POST'
        );

        $legacyResponse = $controller->massEdit($legacyRequest);
        $this->assertInstanceOf(InertiaResponse::class, $legacyResponse);

        $legacyPayload = $legacyResponse->toResponse($legacyRequest)->getData(true);
        $this->assertSame('admin/orders/MassEdit', $legacyPayload['component'] ?? null);
        $this->assertSame(
            [$secondId, $firstId],
            array_column($legacyPayload['props']['orders'] ?? [], 'id')
        );

        $arrayRequest = $this->inertiaRequest('/admin/order/mass-edit', [
            'ids' => ['abc', '0', '-5', $firstId, (string) $firstId, $secondId],
        ], $this->owner);

        $arrayResponse = $controller->massEdit($arrayRequest);
        $this->assertInstanceOf(InertiaResponse::class, $arrayResponse);

        $arrayPayload = $arrayResponse->toResponse($arrayRequest)->getData(true);
        $this->assertSame(
            [$secondId, $firstId],
            array_column($arrayPayload['props']['orders'] ?? [], 'id')
        );
    }

    public function test_index_exposes_admin_action_booleans_without_leaking_next_dates(): void
    {
        $this->actingAs($this->owner, 'admin');

        $past = '2020-01-02 00:00:00';
        $future = now()->addDays(5)->toDateTimeString();

        // Visibilitas tombol admin = flag layanan + status (trim + lowercase)
        // + is_refund; next_refill/next_cancel hanya metadata, bukan gerbang
        // tampilan. Refill hanya Success/Completed; cancel selain
        // success/completed/partial/error/canceled/cancelled; refund hanya
        // Error/Partial dengan is_refund=0.
        $cases = [
            'success_refill_on_cancel_on_past' => [
                ['status' => 'Success', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                true,
                false,
                false,
            ],
            'success_refill_on_cancel_on_future' => [
                ['status' => 'Success', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $future, 'next_cancel' => $future],
                true,
                false,
                false,
            ],
            'success_refill_on_cancel_on_null' => [
                ['status' => 'Success', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => null, 'next_cancel' => null],
                true,
                false,
                false,
            ],
            'success_refill_off' => [
                ['status' => 'Success', 'is_refill' => 0, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'success_trimmed_mixed_case' => [
                ['status' => '  sUcCeSs ', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $future],
                true,
                false,
                false,
            ],
            'pending_past' => [
                ['status' => 'Pending', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                true,
                false,
            ],
            'pending_future' => [
                ['status' => 'Pending', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $future, 'next_cancel' => $future],
                false,
                true,
                false,
            ],
            'pending_null' => [
                ['status' => 'Pending', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => null, 'next_cancel' => null],
                false,
                true,
                false,
            ],
            'pending_trimmed_mixed_case' => [
                ['status' => '  pEnDiNg ', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                true,
                false,
            ],
            'in_progress' => [
                ['status' => 'In progress', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                true,
                false,
            ],
            'processing' => [
                ['status' => 'Processing', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $future, 'next_cancel' => $future],
                false,
                true,
                false,
            ],
            'partial' => [
                ['status' => 'Partial', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                true,
            ],
            'error' => [
                ['status' => 'Error', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $future, 'next_cancel' => $future],
                false,
                false,
                true,
            ],
            'completed_refill_on_cancel_on' => [
                ['status' => 'Completed', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                true,
                false,
                false,
            ],
            'completed_trimmed_mixed_case' => [
                ['status' => '  cOmPlEtEd ', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                true,
                false,
                false,
            ],
            'canceled' => [
                ['status' => 'Canceled', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'canceled_mixed_case' => [
                ['status' => ' cAnCeLeD ', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'cancelled_cancel_on' => [
                ['status' => 'Cancelled', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'cancelled_mixed_case' => [
                ['status' => ' cAnCeLlEd ', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'pending_cancel_off' => [
                ['status' => 'Pending', 'is_refill' => 1, 'is_cancel' => 0, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'pending_both_off' => [
                ['status' => 'Pending', 'is_refill' => 0, 'is_cancel' => 0, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'empty_status_cancel_on' => [
                ['status' => '', 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                true,
                false,
            ],
            'refunded_success' => [
                ['status' => 'Success', 'is_refund' => 1, 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'refunded_pending' => [
                ['status' => 'Pending', 'is_refund' => 1, 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'refunded_error' => [
                ['status' => 'Error', 'is_refund' => 1, 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
            'refunded_partial' => [
                ['status' => 'Partial', 'is_refund' => 1, 'is_refill' => 1, 'is_cancel' => 1, 'next_refill' => $past, 'next_cancel' => $past],
                false,
                false,
                false,
            ],
        ];

        $expected = [];
        foreach ($cases as $name => [$overrides, $canForceRefill, $canForceCancel, $canRefund]) {
            $expected[$this->makeOrder('Pending', $overrides)] = [$name, $canForceRefill, $canForceCancel, $canRefund];
        }

        $request = $this->inertiaRequest('/admin/order', [
            'username' => self::USER_USERNAME,
            'rows' => '50',
        ], $this->owner);

        $response = app(OrderController::class)->index($request);
        $this->assertInstanceOf(InertiaResponse::class, $response);

        $payload = $response->toResponse($request)->getData(true);
        $this->assertSame('admin/orders/Index', $payload['component'] ?? null);

        $rows = $payload['props']['orders']['data'] ?? null;
        $this->assertIsArray($rows);
        $this->assertCount(count($cases), $rows);

        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $this->assertArrayHasKey($id, $expected, 'Unexpected order row in index props.');
            [$name, $canForceRefill, $canForceCancel, $canRefund] = $expected[$id];

            $this->assertSame($canForceRefill, $row['can_force_refill'] ?? null, $name.': can_force_refill');
            $this->assertSame($canForceCancel, $row['can_force_cancel'] ?? null, $name.': can_force_cancel');
            $this->assertSame($canRefund, $row['can_refund'] ?? null, $name.': can_refund');
            $this->assertIsBool($row['can_force_refill'] ?? null);
            $this->assertIsBool($row['can_force_cancel'] ?? null);
            $this->assertIsBool($row['can_refund'] ?? null);
            $this->assertArrayNotHasKey('next_refill', $row);
            $this->assertArrayNotHasKey('next_cancel', $row);
        }
    }

    public function test_non_owner_is_redirected_to_admin_with_error_flash(): void
    {
        $this->actingAs($this->plainAdmin, 'admin');
        $controller = app(OrderController::class);

        $massRequest = $this->inertiaRequest('/admin/order/mass-edit', ['ids' => '1'], $this->plainAdmin);
        $massResponse = $controller->massEdit($massRequest);

        $this->assertInstanceOf(RedirectResponse::class, $massResponse);
        $this->assertStringEndsWith('/admin', $massResponse->getTargetUrl());
        $this->assertSame(
            'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.',
            $massResponse->getSession()?->get('responseError')
        );

        $bulkRequest = $this->postRequest('/admin/order/bulk-update', [
            'order' => [1 => '1'],
            'status' => [1 => 'Pending'],
            'start_count' => [1 => 0],
            'remains' => [1 => 0],
        ], $this->plainAdmin);
        $bulkResponse = $controller->bulkUpdate($bulkRequest);

        $this->assertInstanceOf(RedirectResponse::class, $bulkResponse);
        $this->assertStringEndsWith('/admin', $bulkResponse->getTargetUrl());
        $this->assertSame(
            'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.',
            $bulkResponse->getSession()?->get('responseError')
        );
    }

    public function test_mass_edit_without_ids_or_with_too_many_ids_redirects_with_error(): void
    {
        $this->actingAs($this->owner, 'admin');
        $controller = app(OrderController::class);

        foreach ([[], ['ids' => 'abc,0,-9']] as $params) {
            $request = $this->inertiaRequest('/admin/order/mass-edit', $params, $this->owner);
            $response = $controller->massEdit($request);

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertStringEndsWith('/admin/order', $response->getTargetUrl());
            $this->assertSame(
                'Tidak ada data untuk diproses.',
                $response->getSession()?->get('responseError')
            );
        }

        $tooManyRequest = $this->inertiaRequest('/admin/order/mass-edit', [
            'ids' => implode(',', range(1, 51)),
        ], $this->owner);
        $tooManyResponse = $controller->massEdit($tooManyRequest);

        $this->assertInstanceOf(RedirectResponse::class, $tooManyResponse);
        $this->assertStringEndsWith('/admin/order', $tooManyResponse->getTargetUrl());
        $this->assertSame(
            'Data yang dipilih terlalu banyak, maksimal 50 data.',
            $tooManyResponse->getSession()?->get('responseError')
        );
    }

    public function test_mass_edit_with_unknown_order_redirects_with_error(): void
    {
        $this->actingAs($this->owner, 'admin');

        $request = $this->inertiaRequest('/admin/order/mass-edit', [
            'ids' => (string) $this->missingOrderId(),
        ], $this->owner);

        $response = app(OrderController::class)->massEdit($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin/order', $response->getTargetUrl());
        $this->assertSame(
            'Pesanan tidak ditemukan.',
            $response->getSession()?->get('responseError')
        );
    }

    public function test_bulk_update_updates_only_editable_orders(): void
    {
        $this->actingAs($this->owner, 'admin');

        $pendingId = $this->makeOrder('Pending', ['start_count' => 1, 'remains' => 2]);
        $processingId = $this->makeOrder('Processing', ['start_count' => 3, 'remains' => 4]);
        $inProgressId = $this->makeOrder('In progress', ['start_count' => 5, 'remains' => 6]);
        $successId = $this->makeOrder('Success', ['start_count' => 10, 'remains' => 11]);
        $errorId = $this->makeOrder('Error', ['start_count' => 12, 'remains' => 13]);
        $partialId = $this->makeOrder('Partial', ['start_count' => 14, 'remains' => 15]);
        $missingId = $this->missingOrderId();

        $beforeEditable = DB::table('order_list')->where('id', $pendingId)->first();
        $this->assertNotNull($beforeEditable);

        $updates = [
            $pendingId => ['Processing', 111, 222],
            $processingId => ['In progress', 333, 444],
            $inProgressId => ['Pending', 555, 666],
            // Status final tetap dikirim dengan nilai berbeda: harus diabaikan.
            $successId => ['Pending', 901, 902],
            $errorId => ['Pending', 903, 904],
            $partialId => ['Pending', 905, 906],
            // Order tidak ada: harus diabaikan.
            $missingId => ['Processing', 1, 1],
        ];

        $payload = $this->bulkPayload($updates);
        $startedAt = now()->timestamp;

        $response = app(OrderController::class)->bulkUpdate(
            $this->postRequest('/admin/order/bulk-update', $payload, $this->owner)
        );

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin/order', $response->getTargetUrl());
        $this->assertSame(
            'Berhasil melakukan update pesanan massal',
            $response->getSession()?->get('responseSuccess')
        );
        $this->assertNull($response->getSession()?->get('responseError'));

        foreach ([$pendingId, $processingId, $inProgressId] as $id) {
            [$status, $startCount, $remains] = $updates[$id];
            $row = DB::table('order_list')->where('id', $id)->first();
            $this->assertNotNull($row);
            $this->assertSame($status, (string) $row->status);
            $this->assertSame($startCount, (int) $row->start_count);
            $this->assertSame($remains, (int) $row->remains);
            $this->assertNotSame(self::OLD_TIMESTAMP, (string) $row->updated_at);

            $updatedAt = strtotime((string) $row->updated_at);
            $this->assertNotFalse($updatedAt);
            $this->assertGreaterThanOrEqual($startedAt - 1, $updatedAt);
        }

        $lockedBefore = [
            $successId => ['Success', 10, 11],
            $errorId => ['Error', 12, 13],
            $partialId => ['Partial', 14, 15],
        ];

        foreach ($lockedBefore as $id => [$status, $startCount, $remains]) {
            $row = DB::table('order_list')->where('id', $id)->first();
            $this->assertNotNull($row);
            $this->assertSame($status, (string) $row->status);
            $this->assertSame($startCount, (int) $row->start_count);
            $this->assertSame($remains, (int) $row->remains);
            $this->assertSame(self::OLD_TIMESTAMP, (string) $row->updated_at);
        }

        $this->assertSame(0, DB::table('order_list')->where('id', $missingId)->count());

        // Field lain dan saldo tidak boleh berubah.
        $afterEditable = DB::table('order_list')->where('id', $pendingId)->first();
        $this->assertNotNull($afterEditable);
        $this->assertSame((int) $beforeEditable->user_id, (int) $afterEditable->user_id);
        $this->assertSame((int) $beforeEditable->api_id, (int) $afterEditable->api_id);
        $this->assertSame((string) $beforeEditable->target, (string) $afterEditable->target);
        $this->assertSame((string) $beforeEditable->service, (string) $afterEditable->service);
        $this->assertSame((int) $beforeEditable->quantity, (int) $afterEditable->quantity);
        $this->assertSame((float) $beforeEditable->price, (float) $afterEditable->price);
        $this->assertSame((float) $beforeEditable->profit, (float) $afterEditable->profit);
        $this->assertSame((string) $beforeEditable->created_at, (string) $afterEditable->created_at);
        $this->assertSame(0.0, (float) DB::table('user')->where('id', $this->userId)->value('balance'));
        $this->assertSame(0, DB::table('refill_list')->where('user_id', $this->userId)->count());
        $this->assertSame(0, DB::table('cancel_list')->where('user_id', $this->userId)->count());
    }

    public function test_bulk_update_without_eligible_order_redirects_with_error(): void
    {
        $this->actingAs($this->owner, 'admin');

        $successId = $this->makeOrder('Success', ['start_count' => 10, 'remains' => 11]);
        $missingId = $this->missingOrderId();

        $payload = $this->bulkPayload([
            $successId => ['Pending', 901, 902],
            $missingId => ['Processing', 1, 2],
        ]);

        $response = app(OrderController::class)->bulkUpdate(
            $this->postRequest('/admin/order/bulk-update', $payload, $this->owner)
        );

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/admin/order', $response->getTargetUrl());
        $this->assertSame(
            'Tidak ada pesanan yang dapat diubah.',
            $response->getSession()?->get('responseError')
        );
        $this->assertNull($response->getSession()?->get('responseSuccess'));

        $row = DB::table('order_list')->where('id', $successId)->first();
        $this->assertNotNull($row);
        $this->assertSame('Success', (string) $row->status);
        $this->assertSame(10, (int) $row->start_count);
        $this->assertSame(11, (int) $row->remains);
        $this->assertSame(self::OLD_TIMESTAMP, (string) $row->updated_at);
    }

    public function test_bulk_update_validation_rejects_invalid_input_without_changing_db(): void
    {
        $this->actingAs($this->owner, 'admin');

        $orderId = $this->makeOrder('Pending', ['start_count' => 3, 'remains' => 7]);
        $otherKey = $orderId + 500000;

        $invalidStatusPayload = [
            'order' => [$orderId => (string) $orderId],
            'status' => [$orderId => 'BukanStatus'],
            'start_count' => [$orderId => 9],
            'remains' => [$orderId => 9],
        ];
        $errors = $this->captureBulkValidationErrors($invalidStatusPayload);
        $this->assertArrayHasKey('status.'.$orderId, $errors);

        $negativeStartCountPayload = [
            'order' => [$orderId => (string) $orderId],
            'status' => [$orderId => 'Processing'],
            'start_count' => [$orderId => -1],
            'remains' => [$orderId => 9],
        ];
        $errors = $this->captureBulkValidationErrors($negativeStartCountPayload);
        $this->assertArrayHasKey('start_count.'.$orderId, $errors);

        $negativeRemainsPayload = [
            'order' => [$orderId => (string) $orderId],
            'status' => [$orderId => 'Processing'],
            'start_count' => [$orderId => 9],
            'remains' => [$orderId => -2],
        ];
        $errors = $this->captureBulkValidationErrors($negativeRemainsPayload);
        $this->assertArrayHasKey('remains.'.$orderId, $errors);

        $nonIntegerOrderIdPayload = [
            'order' => [$orderId => 'abc'],
            'status' => [$orderId => 'Processing'],
            'start_count' => [$orderId => 9],
            'remains' => [$orderId => 9],
        ];
        $errors = $this->captureBulkValidationErrors($nonIntegerOrderIdPayload);
        $this->assertArrayHasKey('order.'.$orderId, $errors);

        $incompletePayload = [
            'order' => [$orderId => (string) $orderId],
            'status' => [$otherKey => 'Processing'],
            'start_count' => [$orderId => 9],
            'remains' => [$orderId => 9],
        ];
        $errors = $this->captureBulkValidationErrors($incompletePayload);
        $this->assertSame('Data ubah massal tidak lengkap.', $errors['order'][0] ?? null);

        $row = DB::table('order_list')->where('id', $orderId)->first();
        $this->assertNotNull($row);
        $this->assertSame('Pending', (string) $row->status);
        $this->assertSame(3, (int) $row->start_count);
        $this->assertSame(7, (int) $row->remains);
        $this->assertSame(self::OLD_TIMESTAMP, (string) $row->updated_at);
    }

    /**
     * @return array<string, list<string>>
     */
    private function captureBulkValidationErrors(array $payload): array
    {
        try {
            app(OrderController::class)->bulkUpdate(
                $this->postRequest('/admin/order/bulk-update', $payload, $this->owner)
            );
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        $this->fail('Expected ValidationException.');
        throw new \RuntimeException('Unreachable');
    }

    /**
     * @param  array<int, array{0: string, 1: int, 2: int}>  $updates
     * @return array<string, array<int, int|string>>
     */
    private function bulkPayload(array $updates): array
    {
        $payload = [
            'order' => [],
            'status' => [],
            'start_count' => [],
            'remains' => [],
        ];

        foreach ($updates as $id => [$status, $startCount, $remains]) {
            $payload['order'][$id] = (string) $id;
            $payload['status'][$id] = $status;
            $payload['start_count'][$id] = $startCount;
            $payload['remains'][$id] = $remains;
        }

        return $payload;
    }

    private function inertiaRequest(string $uri, array $params, Admin $admin, string $method = 'GET'): Request
    {
        $request = Request::create($uri, $method, $params, server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => $admin);

        return $request;
    }

    private function postRequest(string $uri, array $params, Admin $admin): Request
    {
        $request = Request::create($uri, 'POST', $params);
        $request->setUserResolver(fn () => $admin);

        return $request;
    }

    private function makeAdmin(string $username, string $level): Admin
    {
        DB::table('admin')->insert([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Mass Edit Admin '.$level,
            'level' => $level,
        ]);

        return Admin::query()->where('username', $username)->firstOrFail();
    }

    private function makeUser(string $username): int
    {
        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Mass Edit User',
            'email' => $username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000000',
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);
    }

    private function makeOrder(string $status, array $overrides = []): int
    {
        return (int) DB::table('order_list')->insertGetId(array_merge([
            'user_id' => $this->userId,
            'service_id' => null,
            'service' => 'ZZ Mass Edit Service',
            'target' => self::ORDER_TARGET_PREFIX.Str::random(16),
            'quantity' => 10,
            'price' => 1000.0,
            'profit' => 100.0,
            'status' => $status,
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'total_refund' => 0.0,
            'api_id' => 0,
            'start_count' => 3,
            'remains' => 7,
            'next_refill' => null,
            'next_cancel' => null,
            'created_at' => self::OLD_TIMESTAMP,
            'updated_at' => self::OLD_TIMESTAMP,
        ], $overrides));
    }

    private function missingOrderId(): int
    {
        $id = (int) DB::table('order_list')->max('id') + 100000;

        while (DB::table('order_list')->where('id', $id)->exists()) {
            $id += 100000;
        }

        return $id;
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', self::USER_USERNAME)
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        // Jaring pengaman bila ada baris disposable tersisa tanpa user terkait.
        DB::table('order_list')->where('target', 'like', self::ORDER_TARGET_PREFIX.'%')->delete();
        DB::table('admin')
            ->whereIn('username', [self::OWNER_USERNAME, self::PLAIN_ADMIN_USERNAME])
            ->delete();
    }
}
