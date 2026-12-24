<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\ApiProvider;
use App\Models\OrderList;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Services\Legacy\LegacyOrderActionException;
use App\Services\Legacy\OrderActionService;
use App\Services\Order\OrderRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin order — port CI admin/Order (index, detail, status, delete,
 * force_refill, force_cancel). Ritual report/filter massal tidak diporting
 * (filter sederhana status + search via query string, sesuai brief).
 *
 * forceRefill/forceCancel didelegasikan ke OrderActionService force
 * method: mencari order berdasarkan id, melewati gerbang waktu/cooldown
 * saja (gerbang layanan, status, dan is_refund tetap ditegakkan service),
 * lalu memanggil provider (non-manual: HTTP dengan id/log respons; manual:
 * 0/0 tanpa HTTP) dan memajukan next_refill/next_cancel +1 hari di dalam
 * transaksi yang sama.
 *
 * Field aman eksplisit: api_id tidak pernah dikirim. api_order_id (POID
 * provider) dikirim pada index & show untuk kebutuhan operasional admin.
 * api_log_order/api_log_status (log operasional provider, ditampilkan CI
 * di detail admin) hanya dikirim pada show(), tidak pada index.
 */
class OrderController extends Controller
{
    use AuthorizesAdminOwner;

    /** Daftar status persis CI admin/Order::status()/index(). */
    public const STATUSES = ['Pending', 'In progress', 'Processing', 'Success', 'Error', 'Partial'];

    /** Status yang terkunci pada ubah massal (persis CI mass_edit/bulk_update). */
    public const MASS_EDIT_LOCKED_STATUSES = ['Error', 'Partial', 'Success'];

    private const INDEX_PATH = '/admin/order';

    /** Pilihan jumlah baris per halaman yang diizinkan untuk daftar order. */
    private const ROWS_OPTIONS = [10, 15, 25, 50, 100];

    private const DEFAULT_ROWS = 15;

    public function index(Request $request): InertiaResponse
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('search', ''));
        $username = trim((string) $request->query('username', ''));
        $target = trim((string) $request->query('target', ''));

        $categoryRaw = $request->query('category_id');
        if ($categoryRaw === null || $categoryRaw === '') {
            $categoryRaw = $request->query('service_category_id');
        }

        $categoryId = $this->normalizeNumericFilter($categoryRaw);
        $serviceId = $this->normalizeNumericFilter($request->query('service_id'));
        $apiId = $this->normalizeNumericFilter($request->query('api_id'));

        $rowsInput = $request->query('rows');
        $rowsInput = is_int($rowsInput)
            ? (string) $rowsInput
            : (is_string($rowsInput) ? trim($rowsInput) : '');
        $perPage = self::DEFAULT_ROWS;

        if (preg_match('/^[0-9]+$/', $rowsInput) === 1) {
            $rowsCandidate = (int) $rowsInput;

            if (in_array($rowsCandidate, self::ROWS_OPTIONS, true)) {
                $perPage = $rowsCandidate;
            }
        }

        $ordersQuery = OrderList::query()
            ->leftJoin('user as u', 'u.id', '=', 'order_list.user_id')
            ->leftJoin('service as s', 's.id', '=', 'order_list.service_id')
            ->leftJoin('api as a', 'a.id', '=', 'order_list.api_id')
            ->where('order_list.target', '!=', 'bot_fake_order')
            ->when($status !== '', fn ($query) => $query->where('order_list.status', $status))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    if (ctype_digit($search)) {
                        $query->where('order_list.id', (int) $search);
                    }
                    $query->orWhere('u.username', 'like', '%'.$search.'%')
                        ->orWhere('order_list.target', 'like', '%'.$search.'%');
                });
            })
            ->when($username !== '', fn ($query) => $query->where('u.username', 'like', '%'.$username.'%'))
            ->when($target !== '', fn ($query) => $query->where('order_list.target', 'like', '%'.$target.'%'))
            ->when($categoryId !== null, fn ($query) => $query->where('s.service_category_id', $categoryId))
            ->when($serviceId !== null, fn ($query) => $query->where('order_list.service_id', $serviceId))
            ->when($apiId !== null, fn ($query) => $query->where('order_list.api_id', $apiId));

        $orders = $this->applyTableSort($ordersQuery, $request, 'id', 'desc', 'order_list', [
            'username' => 'u.username',
            'service_name' => 's.name',
            'api_name' => 'a.name',
        ])
            ->select([
                'order_list.id', 'order_list.user_id', 'u.username',
                'order_list.service_id', 'order_list.service', 's.name as service_name', 'a.name as api_name',
                'order_list.target', 'order_list.quantity', 'order_list.price', 'order_list.status',
                'order_list.api_order_id',
                'order_list.start_count', 'order_list.remains',
                'order_list.is_api', 'order_list.is_refund', 'order_list.is_refill', 'order_list.is_cancel',
                'order_list.next_refill',
                'order_list.created_at', 'order_list.updated_at',
            ])
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (OrderList $order): array => $this->safeOrder($order, false));

        return Inertia::render('admin/orders/Index', [
            'orders' => $orders,
            'filters' => [
                'status' => $status,
                'search' => $search,
                'username' => $username,
                'target' => $target,
                'category_id' => $categoryId !== null ? (string) $categoryId : '',
                'service_id' => $serviceId !== null ? (string) $serviceId : '',
                'api_id' => $apiId !== null ? (string) $apiId : '',
                'rows' => (string) $perPage,
            ],
            'statuses' => self::STATUSES,
            'categories' => $this->categoryOptions(),
            'services' => $this->serviceOptions(),
            'providers' => $this->providerOptions(),
            'rowsOptions' => self::ROWS_OPTIONS,
        ]);
    }

    /**
     * Halaman ubah massal order (padanan CI admin/Order::mass_edit).
     * Owner-only; ID diterima dari `ids` atau alias legacy `order_id`
     * (string dipisah koma maupun array).
     */
    public function massEdit(Request $request): InertiaResponse|RedirectResponse
    {
        $admin = $request->user('admin') ?? Auth::guard('admin')->user();

        if ($admin?->level !== 'owner') {
            return redirect('/admin')
                ->with('responseError', 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.');
        }

        $ids = $this->parseOrderIds($request->input('ids'));

        if ($ids === []) {
            $ids = $this->parseOrderIds($request->input('order_id'));
        }

        if ($ids === []) {
            return redirect(self::INDEX_PATH)
                ->with('responseError', 'Tidak ada data untuk diproses.');
        }

        if (count($ids) > 50) {
            return redirect(self::INDEX_PATH)
                ->with('responseError', 'Data yang dipilih terlalu banyak, maksimal 50 data.');
        }

        $orders = OrderList::query()
            ->whereIn('id', $ids)
            ->orderByDesc('id')
            ->select(['id', 'start_count', 'remains', 'status'])
            ->get()
            ->map(fn (OrderList $row): array => [
                'id' => (int) $row->id,
                'start_count' => (int) ($row->start_count ?? 0),
                'remains' => (int) ($row->remains ?? 0),
                'status' => (string) $row->status,
                'editable' => ! in_array((string) $row->status, self::MASS_EDIT_LOCKED_STATUSES, true),
            ])
            ->values()
            ->all();

        if ($orders === []) {
            return redirect(self::INDEX_PATH)
                ->with('responseError', 'Pesanan tidak ditemukan.');
        }

        return Inertia::render('admin/orders/MassEdit', [
            'orders' => $orders,
            'statuses' => self::STATUSES,
        ]);
    }

    /**
     * Update massal order (padanan CI admin/Order::bulk_update). Hanya order
     * dengan status di luar Error/Partial/Success yang diubah; field lain,
     * saldo, dan provider tidak disentuh.
     */
    public function bulkUpdate(Request $request): RedirectResponse
    {
        $admin = $request->user('admin') ?? Auth::guard('admin')->user();

        if ($admin?->level !== 'owner') {
            return redirect('/admin')
                ->with('responseError', 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.');
        }

        $validated = $request->validate([
            'order' => ['required', 'array', 'min:1', 'max:50'],
            'order.*' => ['required', 'integer', 'distinct', 'min:1'],
            'status' => ['required', 'array'],
            'status.*' => ['required', 'string', Rule::in(self::STATUSES)],
            'start_count' => ['required', 'array'],
            'start_count.*' => ['required', 'integer', 'min:0'],
            'remains' => ['required', 'array'],
            'remains.*' => ['required', 'integer', 'min:0'],
        ], [
            'order.required' => 'Daftar pesanan wajib diisi.',
            'order.array' => 'Daftar pesanan tidak valid.',
            'order.min' => 'Pilih minimal satu pesanan.',
            'order.max' => 'Data yang dipilih terlalu banyak, maksimal 50 data.',
            'order.*.required' => 'ID pesanan wajib diisi.',
            'order.*.integer' => 'ID pesanan tidak valid.',
            'order.*.distinct' => 'ID pesanan tidak boleh duplikat.',
            'order.*.min' => 'ID pesanan tidak valid.',
            'status.required' => 'Status wajib diisi.',
            'status.array' => 'Data status tidak valid.',
            'status.*.required' => 'Status wajib dipilih untuk setiap pesanan.',
            'status.*.string' => 'Status tidak valid.',
            'status.*.in' => 'Status tidak valid.',
            'start_count.required' => 'Jumlah awal wajib diisi.',
            'start_count.array' => 'Data jumlah awal tidak valid.',
            'start_count.*.required' => 'Jumlah awal wajib diisi untuk setiap pesanan.',
            'start_count.*.integer' => 'Jumlah awal harus berupa angka bulat.',
            'start_count.*.min' => 'Jumlah awal tidak boleh negatif.',
            'remains.required' => 'Jumlah akhir wajib diisi.',
            'remains.array' => 'Data jumlah akhir tidak valid.',
            'remains.*.required' => 'Jumlah akhir wajib diisi untuk setiap pesanan.',
            'remains.*.integer' => 'Jumlah akhir harus berupa angka bulat.',
            'remains.*.min' => 'Jumlah akhir tidak boleh negatif.',
        ]);

        $statuses = $validated['status'];
        $startCounts = $validated['start_count'];
        $remains = $validated['remains'];
        $rows = [];

        foreach ($validated['order'] as $key => $orderId) {
            if (! array_key_exists($key, $statuses)
                || ! array_key_exists($key, $startCounts)
                || ! array_key_exists($key, $remains)) {
                throw ValidationException::withMessages([
                    'order' => 'Data ubah massal tidak lengkap.',
                ]);
            }

            $keyString = (string) $key;
            $id = ctype_digit($keyString) && (int) $keyString > 0 ? (int) $keyString : (int) $orderId;

            $rows[$id] = [
                'status' => (string) $statuses[$key],
                'start_count' => (int) $startCounts[$key],
                'remains' => (int) $remains[$key],
            ];
        }

        $now = now()->toDateTimeString();
        $updated = 0;

        DB::transaction(function () use ($rows, $now, &$updated): void {
            $existing = OrderList::query()
                ->whereIn('id', array_keys($rows))
                ->select(['id', 'status'])
                ->get()
                ->keyBy('id');

            foreach ($rows as $id => $attributes) {
                $order = $existing->get($id);

                if ($order === null) {
                    continue;
                }

                if (in_array((string) $order->status, self::MASS_EDIT_LOCKED_STATUSES, true)) {
                    continue;
                }

                DB::table('order_list')->where('id', $id)->update([
                    'start_count' => $attributes['start_count'],
                    'remains' => $attributes['remains'],
                    'status' => $attributes['status'],
                    'updated_at' => $now,
                ]);

                $updated++;
            }
        });

        if ($updated === 0) {
            return redirect(self::INDEX_PATH)
                ->with('responseError', 'Tidak ada pesanan yang dapat diubah.');
        }

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', 'Berhasil melakukan update pesanan massal');
    }

    public function show(Request $request, $id): InertiaResponse|JsonResponse
    {
        $order = OrderList::query()
            ->leftJoin('user as u', 'u.id', '=', 'order_list.user_id')
            ->leftJoin('service as s', 's.id', '=', 'order_list.service_id')
            ->leftJoin('api as a', 'a.id', '=', 'order_list.api_id')
            ->where('order_list.id', $id)
            ->select([
                'order_list.*', 'u.username', 's.name as service_name', 'a.name as api_name',
            ])
            ->first();

        abort_if($order === null, 404);

        $data = [
            'order' => $this->safeOrder($order, true),
            'statuses' => self::STATUSES,
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/orders/Show', $data);
    }

    public function updateStatus(Request $request, $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $this->isJsonActionRequest($request)
                ? $this->actionError($request, 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.', 403)
                : $denied;
        }

        $order = OrderList::query()->findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', self::STATUSES)],
        ], [
            'status.required' => 'Status wajib diisi.',
            'status.in' => 'Status tidak valid.',
        ]);

        // Error/Partial memicu refund otomatis cron; hanya boleh lewat aksi
        // Refund eksplisit (refund()) yang mencatat aktor admin.
        if (in_array($validated['status'], ['Error', 'Partial'], true)) {
            return $this->actionError($request, 'Status Error/Partial hanya dapat diubah melalui aksi Refund eksplisit.');
        }

        // CI Order::status(): hanya kolom status (+ updated_at) yang diubah.
        $order->forceFill([
            'status' => $validated['status'],
            'updated_at' => now()->toDateTimeString(),
        ])->save();

        return $this->actionSuccess($request, 'Data #'.$order->id.' berhasil diubah.');
    }

    /**
     * Aksi refund eksplisit admin: hanya untuk order sumber berstatus
     * Error/Partial dan is_refund=0. Pengecekan awal memberi pesan ramah;
     * keputusan final diambil ulang di dalam transaksi dengan baris order
     * dikunci (lockForUpdate), lalu status target/remains diubah dan saldo
     * dikredit lewat OrderRefundService. is_refund dikunci 1 sehingga cron
     * tidak memproses ulang; log saldo mencatat ID admin pelaku.
     */
    public function refund(Request $request, $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $this->isJsonActionRequest($request)
                ? $this->actionError($request, 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.', 403)
                : $denied;
        }

        $order = OrderList::query()->findOrFail($id);

        if (! User::query()->whereKey($order->user_id)->exists()) {
            return $this->actionError($request, 'Pengguna pemilik pesanan tidak ditemukan.');
        }

        if ((int) $order->is_refund !== 0) {
            return $this->actionError($request, 'Pesanan sudah direfund.');
        }

        if (! in_array((string) $order->status, ['Error', 'Partial'], true)) {
            return $this->actionError($request, 'Hanya pesanan berstatus Error atau Partial yang dapat direfund.');
        }

        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(['Error', 'Partial'])],
            'remains' => ['nullable', 'integer', 'min:0'],
        ], [
            'status.in' => 'Status refund hanya boleh Error atau Partial.',
            'remains.integer' => 'Jumlah akhir harus berupa angka bulat.',
            'remains.min' => 'Jumlah akhir tidak boleh negatif.',
        ]);

        $targetStatus = (string) ($validated['status'] ?? 'Error');
        $remains = array_key_exists('remains', $validated) && $validated['remains'] !== null
            ? (int) $validated['remains']
            : null;

        if ($targetStatus === 'Partial') {
            $quantity = (int) $order->quantity;

            // Partial wajib punya remains bermakna agar nominal refund tidak
            // nol; status Partial dengan remains 0 akan mengunci is_refund=1
            // tanpa mengkredit apa pun.
            if ($remains === null || $remains < 1 || $remains > $quantity) {
                throw ValidationException::withMessages([
                    'remains' => 'Jumlah akhir (remains) untuk refund Partial harus antara 1 dan '.$quantity.'.',
                ]);
            }
        }

        $admin = $request->user('admin') ?? Auth::guard('admin')->user();
        $adminId = $admin !== null ? (int) $admin->id : null;
        $orderId = (int) $order->id;

        try {
            DB::transaction(function () use ($orderId, $targetStatus, $remains, $adminId): void {
                // Lock ulang dan ambil keputusan final dari state terbaru.
                $locked = OrderList::query()->whereKey($orderId)->lockForUpdate()->first();

                if (! $locked) {
                    throw new \RuntimeException('Pesanan tidak ditemukan.');
                }

                if ((int) $locked->is_refund !== 0) {
                    throw new \RuntimeException('Pesanan sudah direfund.');
                }

                if (! in_array((string) $locked->status, ['Error', 'Partial'], true)) {
                    throw new \RuntimeException('Hanya pesanan berstatus Error atau Partial yang dapat direfund.');
                }

                $lockedRemains = $remains;

                if ($targetStatus === 'Partial') {
                    $quantity = (int) $locked->quantity;

                    if ($lockedRemains === null || $lockedRemains < 1 || $lockedRemains > $quantity) {
                        throw ValidationException::withMessages([
                            'remains' => 'Jumlah akhir (remains) untuk refund Partial harus antara 1 dan '.$quantity.'.',
                        ]);
                    }
                }

                $attributes = [
                    'status' => $targetStatus,
                    'updated_at' => now()->toDateTimeString(),
                ];

                if ($lockedRemains !== null) {
                    $attributes['remains'] = $lockedRemains;
                }

                $locked->forceFill($attributes)->save();

                $freshLocked = OrderList::query()->whereKey($locked->id)->lockForUpdate()->firstOrFail();

                if (! app(OrderRefundService::class)->refundOrder($freshLocked, $adminId)) {
                    throw new \RuntimeException('Refund order gagal diproses.');
                }
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            return $this->actionError($request, 'Refund order gagal diproses.');
        }

        return $this->actionSuccess($request, 'Refund order #'.$order->id.' berhasil diproses.');
    }

    /**
     * Force refill admin (CI force_refill) — bypass waktu/cooldown lewat
     * OrderActionService::forceRefill; gerbang layanan, status, dan
     * is_refund tetap ditegakkan service (memanggil provider).
     */
    public function forceRefill(Request $request, $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $this->isJsonActionRequest($request)
                ? $this->actionError($request, 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.', 403)
                : $denied;
        }

        $order = OrderList::query()->findOrFail($id);

        if (! User::query()->whereKey($order->user_id)->exists()) {
            return $this->actionError($request, 'Pengguna pemilik pesanan tidak ditemukan.');
        }

        if ((int) $order->is_refill !== 1) {
            return $this->actionError($request, 'Layanan ini tidak mendukung refill.');
        }

        try {
            app(OrderActionService::class)->forceRefill((int) $order->id);
        } catch (LegacyOrderActionException) {
            return $this->actionError($request, 'Force refill gagal diproses.');
        }

        return $this->actionSuccess($request, 'Force refill berhasil diproses.');
    }

    /**
     * Force cancel admin (CI force_cancel) — bypass waktu/cooldown lewat
     * OrderActionService::forceCancel; gerbang layanan, status, dan
     * is_refund tetap ditegakkan service (memanggil provider).
     */
    public function forceCancel(Request $request, $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $this->isJsonActionRequest($request)
                ? $this->actionError($request, 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.', 403)
                : $denied;
        }

        $order = OrderList::query()->findOrFail($id);

        if (! User::query()->whereKey($order->user_id)->exists()) {
            return $this->actionError($request, 'Pengguna pemilik pesanan tidak ditemukan.');
        }

        if ((int) $order->is_cancel !== 1) {
            return $this->actionError($request, 'Layanan ini tidak mendukung cancel.');
        }

        try {
            app(OrderActionService::class)->forceCancel((int) $order->id);
        } catch (LegacyOrderActionException) {
            return $this->actionError($request, 'Force cancel gagal diproses.');
        }

        return $this->actionSuccess($request, 'Force cancel berhasil diproses.');
    }

    public function destroy(Request $request, $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $this->isJsonActionRequest($request)
                ? $this->actionError($request, 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.', 403)
                : $denied;
        }

        $order = OrderList::query()->findOrFail($id);
        $order->delete();

        return $this->actionSuccess($request, 'Data #'.$id.' berhasil dihapus.');
    }

    /**
     * Request JSON murni mendapat JSON; request Inertia (header X-Inertia)
     * tetap redirect + flash walau menerima Accept JSON.
     */
    private function isJsonActionRequest(Request $request): bool
    {
        return ($request->wantsJson() || $request->expectsJson())
            && ! $request->headers->has('X-Inertia');
    }

    private function actionSuccess(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($this->isJsonActionRequest($request)) {
            return response()->json([
                'status' => true,
                'message' => $message,
            ]);
        }

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', $message);
    }

    private function actionError(Request $request, string $message, int $status = 422): RedirectResponse|JsonResponse
    {
        if ($this->isJsonActionRequest($request)) {
            return response()->json([
                'status' => false,
                'message' => $message,
            ], $status);
        }

        return back(fallback: self::INDEX_PATH)
            ->with('responseError', $message);
    }

    /**
     * Field aman eksplisit ke React. api_log_* hanya pada detail ($detail).
     *
     * @return array<string, mixed>
     */
    private function safeOrder(OrderList $order, bool $detail): array
    {
        $normalizedStatus = strtolower(trim((string) $order->status));
        $notRefunded = (int) $order->is_refund === 0;
        $canForceRefill = $notRefunded
            && (int) $order->is_refill === 1
            && in_array($normalizedStatus, ['success', 'completed'], true);
        $canForceCancel = $notRefunded
            && (int) $order->is_cancel === 1
            && ! in_array($normalizedStatus, ['success', 'completed', 'partial', 'error', 'canceled', 'cancelled'], true);
        $canRefund = $notRefunded
            && in_array($normalizedStatus, ['error', 'partial'], true);

        $data = [
            'id' => (int) $order->id,
            'user_id' => (int) $order->user_id,
            'username' => $order->getAttribute('username'),
            'service_id' => $order->service_id !== null ? (int) $order->service_id : null,
            'service' => $order->service,
            'service_name' => $order->getAttribute('service_name'),
            'api_name' => $order->getAttribute('api_name'),
            'api_order_id' => $order->api_order_id !== null ? (string) $order->api_order_id : null,
            'target' => $order->target,
            'quantity' => (int) $order->quantity,
            'price' => (float) $order->price,
            'status' => $order->status,
            'start_count' => $order->start_count !== null ? (int) $order->start_count : null,
            'remains' => $order->remains !== null ? (int) $order->remains : null,
            'is_api' => (int) $order->is_api,
            'is_refund' => (int) $order->is_refund,
            'is_refill' => (int) $order->is_refill,
            'is_cancel' => (int) $order->is_cancel,
            'can_force_refill' => $canForceRefill,
            'can_force_cancel' => $canForceCancel,
            'can_refund' => $canRefund,
            'created_at' => $order->created_at,
            'updated_at' => $order->updated_at,
        ];

        if ($detail) {
            $data['profit'] = (float) $order->profit;
            $data['total_refund'] = (float) $order->total_refund;
            $data['custom_comments'] = $order->custom_comments;
            $data['custom_link'] = $order->custom_link;
            $data['next_refill'] = $order->next_refill;
            $data['next_cancel'] = $order->next_cancel;
            // Log operasional provider — detail admin saja (CI detail.php).
            $data['api_log_order'] = $order->api_log_order;
            $data['api_log_status'] = $order->api_log_status;
        }

        return $data;
    }

    private function normalizeNumericFilter(mixed $raw): ?int
    {
        if (! is_scalar($raw)) {
            return null;
        }

        $value = trim((string) $raw);

        if ($value === '' || ! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    /** @return list<array{id: int, name: string}> */
    private function categoryOptions(): array
    {
        return ServiceCategory::query()
            ->orderBy('name')
            ->select(['id', 'name'])
            ->get()
            ->map(fn (ServiceCategory $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ])
            ->all();
    }

    /** @return list<array{id: int, name: string}> */
    private function serviceOptions(): array
    {
        return Service::query()
            ->orderBy('name')
            ->select(['id', 'name'])
            ->get()
            ->map(fn (Service $service): array => [
                'id' => (int) $service->id,
                'name' => (string) $service->name,
            ])
            ->all();
    }

    /** @return list<array{id: int, name: string}> */
    private function providerOptions(): array
    {
        return ApiProvider::query()
            ->orderBy('name')
            ->select(['id', 'name'])
            ->get()
            ->map(fn (ApiProvider $provider): array => [
                'id' => (int) $provider->id,
                'name' => (string) $provider->name,
            ])
            ->all();
    }

    /**
     * Ambil ID order positif unik dari string dipisah koma atau array.
     *
     * @return list<int>
     */
    private function parseOrderIds(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        $tokens = is_array($raw) ? $raw : [$raw];
        $ids = [];

        foreach ($tokens as $token) {
            if (is_array($token)) {
                $token = implode(',', array_map(static fn ($item): string => (string) $item, $token));
            }

            if (! is_scalar($token)) {
                continue;
            }

            foreach (explode(',', (string) $token) as $part) {
                $part = trim($part);

                if ($part === '' || ! ctype_digit($part)) {
                    continue;
                }

                $id = (int) $part;

                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }
}
