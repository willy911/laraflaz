<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CancelList;
use App\Models\OrderList;
use App\Models\RefillList;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin order — port CI admin/Order (index, detail, status, delete,
 * force_refill, force_cancel). Ritual report/filter massal tidak diporting
 * (filter sederhana status + search via query string, sesuai brief).
 *
 * Mode lokal penuh: TIDAK ada panggilan provider eksternal di sini.
 * forceRefill/forceCancel meniru cabang manual CI (api_*_id = 0, log = 0)
 * secara eksplisit sebagai BYPASS controller: CI force_* memang tidak
 * memeriksa gerbang waktu next_refill/next_cancel (hanya refill()/cancel
 * dari sisi user/API yang memeriksanya lewat OrderActionService), jadi
 * service gerbang waktu sengaja TIDAK dipakai di sini — ia juga bisa
 * memanggil provider bila provider calls enabled, yang dilarang brief.
 * Deviasi dari CI non-manual: CI force_* memanggil provider lalu memakai
 * id/log responsnya; di sini selalu 0/0 (mode lokal), next_* dimajukan
 * +1 hari di dalam transaksi yang sama, persis cabang manual CI.
 *
 * Field aman eksplisit: api_id tidak pernah dikirim. api_order_id (POID
 * provider) dikirim pada index & show untuk kebutuhan operasional admin.
 * api_log_order/api_log_status (log operasional provider, ditampilkan CI
 * di detail admin) hanya dikirim pada show(), tidak pada index.
 */
class OrderController extends Controller
{
    /** Daftar status persis CI admin/Order::status()/index(). */
    public const STATUSES = ['Pending', 'In progress', 'Processing', 'Success', 'Error', 'Partial'];

    private const INDEX_PATH = '/admin/order';

    public function index(Request $request): InertiaResponse
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('search', ''));
        $username = trim((string) $request->query('username', ''));
        $target = trim((string) $request->query('target', ''));

        $orders = OrderList::query()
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
            ->orderByDesc('order_list.id')
            ->select([
                'order_list.id', 'order_list.user_id', 'u.username',
                'order_list.service_id', 'order_list.service', 's.name as service_name', 'a.name as api_name',
                'order_list.target', 'order_list.quantity', 'order_list.price', 'order_list.status',
                'order_list.api_order_id',
                'order_list.start_count', 'order_list.remains',
                'order_list.is_api', 'order_list.is_refund', 'order_list.is_refill', 'order_list.is_cancel',
                'order_list.created_at', 'order_list.updated_at',
            ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (OrderList $order): array => $this->safeOrder($order, false));

        return Inertia::render('admin/orders/Index', [
            'orders' => $orders,
            'filters' => [
                'status' => $status,
                'search' => $search,
                'username' => $username,
                'target' => $target,
            ],
            'statuses' => self::STATUSES,
        ]);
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

    public function updateStatus(Request $request, $id): RedirectResponse
    {
        $order = OrderList::query()->findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', self::STATUSES)],
        ], [
            'status.required' => 'Status wajib diisi.',
            'status.in' => 'Status tidak valid.',
        ]);

        // CI Order::status(): hanya kolom status (+ updated_at) yang diubah.
        $order->forceFill([
            'status' => $validated['status'],
            'updated_at' => now()->toDateTimeString(),
        ])->save();

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Data #'.$order->id.' berhasil diubah.');
    }

    /**
     * Force refill admin (CI force_refill) — bypass gerbang waktu di
     * controller, mode lokal. Lihat docblock kelas.
     */
    public function forceRefill(Request $request, $id): RedirectResponse
    {
        $order = OrderList::query()->findOrFail($id);

        if (! User::query()->whereKey($order->user_id)->exists()) {
            return back(fallback: self::INDEX_PATH)
                ->with('responseError', 'Pengguna pemilik pesanan tidak ditemukan.');
        }

        if ((int) $order->is_refill !== 1) {
            return back(fallback: self::INDEX_PATH)
                ->with('responseError', 'Layanan ini tidak mendukung refill.');
        }

        $now = now()->toDateTimeString();

        DB::transaction(function () use ($order, $now) {
            $attributes = [
                'user_id' => (int) $order->user_id,
                'order_id' => (int) $order->id,
                'api_id' => (int) ($order->api_id ?? 0),
                // Kolom refill_list varchar(111) di skema; potong aman.
                'service' => mb_substr((string) $order->service, 0, 111),
                'target' => mb_substr((string) $order->target, 0, 111),
                'api_refill_id' => 0,
                'api_log_refill' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (Schema::hasColumn('refill_list', 'status')) {
                $attributes['status'] = 'Pending';
            }

            RefillList::query()->create($attributes);

            $order->forceFill([
                'next_refill' => now()->addDay()->toDateTimeString(),
            ])->save();
        });

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Force refill berhasil diproses.');
    }

    /**
     * Force cancel admin (CI force_cancel) — bypass gerbang waktu di
     * controller, mode lokal. Lihat docblock kelas.
     */
    public function forceCancel(Request $request, $id): RedirectResponse
    {
        $order = OrderList::query()->findOrFail($id);

        if (! User::query()->whereKey($order->user_id)->exists()) {
            return back(fallback: self::INDEX_PATH)
                ->with('responseError', 'Pengguna pemilik pesanan tidak ditemukan.');
        }

        if ((int) $order->is_cancel !== 1) {
            return back(fallback: self::INDEX_PATH)
                ->with('responseError', 'Layanan ini tidak mendukung cancel.');
        }

        $now = now()->toDateTimeString();

        DB::transaction(function () use ($order, $now) {
            $attributes = [
                'user_id' => (int) $order->user_id,
                'order_id' => (int) $order->id,
                'api_id' => (int) ($order->api_id ?? 0),
                'service' => mb_substr((string) $order->service, 0, 111),
                'target' => mb_substr((string) $order->target, 0, 111),
                'api_cancel_id' => 0,
                'api_log_cancel' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            // cancel_list di skema tidak punya kolom status (seperti yang
            // dicatat OrderActionService) — isi hanya bila kolomnya ada.
            if (Schema::hasColumn('cancel_list', 'status')) {
                $attributes['status'] = 'Pending';
            }

            CancelList::query()->create($attributes);

            $order->forceFill([
                'next_cancel' => now()->addDay()->toDateTimeString(),
            ])->save();
        });

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Force cancel berhasil diproses.');
    }

    public function destroy(Request $request, $id): RedirectResponse
    {
        $order = OrderList::query()->findOrFail($id);
        $order->delete();

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Data #'.$id.' berhasil dihapus.');
    }

    /**
     * Field aman eksplisit ke React. api_log_* hanya pada detail ($detail).
     *
     * @return array<string, mixed>
     */
    private function safeOrder(OrderList $order, bool $detail): array
    {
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
}
