<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\RefillList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin refill — port CI admin/Refill (index, detail, status, delete, filter).
 *
 * Temuan CI yang menentukan perilaku di sini:
 *  - status() hanya mengubah refill_list.status (+ updated_at dari model);
 *    order_list TIDAK pernah disentuh. Daftar status valid persis CI:
 *    Pending, In progress, Processing, Success, Error, Partial.
 *    (Peta tombol pada index CI hanya menampilkan Pending/Processing/
 *    Success/Error — FILTER_STATUSES.)
 *  - index() secara default menyembunyikan status sentinel 'MVHIRDPY'
 *    bila tidak ada filter status; dipertahankan.
 *  - order($i) TIDAK membuat refill baru: isinya memanggil
 *    refill_model->get_rows(['status' => $i]) — kunci 'status' bahkan
 *    diabaikan get_rows(), sehingga mengambil semua baris — lalu me-render
 *    view detail yang field-nya sisa salinan detail order. Method ini
 *    tidak terhubung dari view mana pun dan tidak ada pembuatan baris.
 *    Karena CI Refill::order tidak melakukan pembuatan refill, createOrder
 *    SENGAJA tidak diimplementasikan (pembuatan refill lokal milik
 *    OrderController::forceRefill, di luar modul ini).
 *  - filter() CI berbasis session (filter_refill_*). Di sini filter
 *    stateless via query string pada index(); method filter() tetap
 *    disediakan dengan validasi keberadaan yang sama (api/service/status/
 *    user harus ada), tetapi mengalihkan ke index dengan query string
 *    alih-alih session. Deviasi kecil demi Inertia; perilaku filter sama.
 *    Satu penyesuaian validasi: CI memeriksa status lewat get_rows yang
 *    mengabaikan kunci 'status' (selalu truthy bila ada baris refill);
 *    di sini status harus benar-benar ada sebagai nilai di refill_list.
 *  - Field aman eksplisit: api_refill_id/api_log_refill (identifier & log
 *    operasional provider) hanya dikirim pada show(), tidak pada index;
 *    secret provider (tabel api) tidak pernah ikut.
 *
 * Otorisasi route (auth:admin + level owner, seperti CI) diwiring mandor.
 */
class RefillController extends Controller
{
    use AuthorizesAdminOwner;

    /** Daftar status persis CI Refill::status(). */
    public const STATUSES = ['Pending', 'In progress', 'Processing', 'Success', 'Error', 'Partial'];

    /** Peta tombol filter persis CI Refill::index() ($status). */
    public const FILTER_STATUSES = ['Pending', 'Processing', 'Success', 'Error'];

    private const INDEX_PATH = '/admin/refill';

    /** Pilihan jumlah baris per halaman yang diizinkan untuk daftar refill. */
    private const ROWS_OPTIONS = [10, 15, 25, 50, 100];

    private const DEFAULT_ROWS = 15;

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $status = (string) $request->query('status', '');
        $userId = trim((string) $request->query('user_id', ''));
        $apiId = trim((string) $request->query('api_id', ''));
        $service = trim((string) $request->query('service', ''));
        $search = trim((string) $request->query('search', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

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

        $refillsQuery = RefillList::query()
            ->leftJoin('user as u', 'u.id', '=', 'refill_list.user_id')
            ->leftJoin('api as a', 'a.id', '=', 'refill_list.api_id')
            ->leftJoin('order_list as o', 'o.id', '=', 'refill_list.order_id')
            // Default CI: sembunyikan sentinel MVHIRDPY bila status kosong.
            ->when($status === '', fn ($query) => $query->where('refill_list.status', '<>', 'MVHIRDPY'))
            ->when($status !== '', fn ($query) => $query->where('refill_list.status', $status))
            ->when($userId !== '' && ctype_digit($userId), fn ($query) => $query->where('refill_list.user_id', (int) $userId))
            ->when($apiId !== '' && ctype_digit($apiId), fn ($query) => $query->where('refill_list.api_id', (int) $apiId))
            ->when($service !== '', fn ($query) => $query->where('refill_list.service', 'like', '%'.$service.'%'))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    // Dukung awalan '#' (mis. "#123") tanpa mengubah LIKE target/service.
                    $numericSearch = str_starts_with($search, '#') ? substr($search, 1) : $search;

                    if (ctype_digit($numericSearch)) {
                        $query->where('refill_list.id', (int) $numericSearch)
                            ->orWhere('refill_list.order_id', (int) $numericSearch);
                    }
                    $query->orWhere('refill_list.target', 'like', '%'.$search.'%')
                        ->orWhere('refill_list.service', 'like', '%'.$search.'%');
                });
            })
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1, fn ($query) => $query->where('refill_list.created_at', '>=', $dateFrom.' 00:00:00'))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1, fn ($query) => $query->where('refill_list.created_at', '<=', $dateTo.' 23:59:59'));

        $refills = $this->applyTableSort($refillsQuery, $request, 'id', 'desc', 'refill_list', [
            'username' => 'u.username',
            'api_name' => 'a.name',
        ])
            ->select([
                'refill_list.id', 'refill_list.user_id', 'u.username',
                'u.full_name as user_name', 'refill_list.order_id',
                'o.service_id as order_service_id', 'refill_list.service',
                'refill_list.api_id', 'a.name as api_name',
                'refill_list.target', 'refill_list.status',
                'refill_list.created_at', 'refill_list.updated_at',
            ])
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (RefillList $refill): array => $this->safeRefill($refill, false));

        return Inertia::render('admin/refills/Index', [
            'refills' => $refills,
            'filters' => [
                'status' => $status,
                'user_id' => $userId,
                'api_id' => $apiId,
                'service' => $service,
                'search' => $search,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'rows' => (string) $perPage,
            ],
            'statuses' => self::STATUSES,
            'filter_statuses' => self::FILTER_STATUSES,
            'rowsOptions' => self::ROWS_OPTIONS,
        ]);
    }

    public function show(Request $request, $id): InertiaResponse|JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $refill = RefillList::query()
            ->leftJoin('user as u', 'u.id', '=', 'refill_list.user_id')
            ->leftJoin('api as a', 'a.id', '=', 'refill_list.api_id')
            ->leftJoin('order_list as o', 'o.id', '=', 'refill_list.order_id')
            ->where('refill_list.id', $id)
            ->select([
                'refill_list.*', 'u.username', 'u.full_name as user_name',
                'a.name as api_name', 'o.service_id as order_service_id',
            ])
            ->first();

        abort_if($refill === null, 404);

        $data = [
            'refill' => $this->safeRefill($refill, true),
            'statuses' => self::STATUSES,
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/refills/Show', $data);
    }

    /**
     * CI Refill::status(): hanya refill_list.status (+ updated_at) diubah;
     * order_list tidak disentuh.
     */
    public function updateStatus(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $refill = RefillList::query()->findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', self::STATUSES)],
        ], [
            'status.required' => 'Status wajib diisi.',
            'status.in' => 'Status tidak valid.',
        ]);

        $refill->forceFill([
            'status' => $validated['status'],
            'updated_at' => now()->toDateTimeString(),
        ])->save();

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Data #'.$refill->id.' berhasil diubah.');
    }

    public function destroy(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $refill = RefillList::query()->findOrFail($id);
        $refill->delete();

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Data #'.$id.' berhasil dihapus.');
    }

    /**
     * CI Refill::filter(): validasi keberadaan api/service/status/user,
     * lalu terapkan sebagai filter. Session diganti query string (lihat
     * docblock kelas); index() menerima parameter yang sama.
     */
    public function filter(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $params = [];

        $apiId = trim((string) $request->input('api_id', $request->input('api', '')));
        if ($apiId !== '' && ctype_digit($apiId) && DB::table('api')->where('id', (int) $apiId)->exists()) {
            $params['api_id'] = $apiId;
        }

        $service = trim((string) $request->input('service', ''));
        if ($service !== '' && DB::table('service')->where('name', $service)->exists()) {
            $params['service'] = $service;
        }

        $status = trim((string) $request->input('status', ''));
        if ($status !== '' && RefillList::query()->where('status', $status)->exists()) {
            $params['status'] = $status;
        }

        $userId = trim((string) $request->input('user_id', $request->input('user', '')));
        if ($userId !== '' && ctype_digit($userId) && DB::table('user')->where('id', (int) $userId)->exists()) {
            $params['user_id'] = $userId;
        }

        $query = http_build_query($params);

        return redirect()->to(self::INDEX_PATH.($query !== '' ? '?'.$query : ''));
    }

    /**
     * Field aman eksplisit ke React. api_refill_id/api_log_refill hanya
     * pada detail ($detail), tidak pada index.
     *
     * @return array<string, mixed>
     */
    private function safeRefill(RefillList $refill, bool $detail): array
    {
        $data = [
            'id' => (int) $refill->id,
            'user_id' => (int) $refill->user_id,
            'username' => $refill->getAttribute('username'),
            'user_name' => $refill->getAttribute('user_name'),
            'order_id' => (int) $refill->order_id,
            'order_service_id' => $refill->getAttribute('order_service_id') !== null
                ? (int) $refill->getAttribute('order_service_id')
                : null,
            'service' => $refill->service,
            'api_id' => (int) $refill->api_id,
            'api_name' => $refill->getAttribute('api_name'),
            'target' => $refill->target,
            'status' => $refill->status,
            'created_at' => $refill->created_at,
            'updated_at' => $refill->updated_at,
        ];

        if ($detail) {
            // Identifier & log operasional provider — detail admin saja.
            $data['api_refill_id'] = $refill->api_refill_id;
            $data['api_log_refill'] = $refill->api_log_refill;
        }

        return $data;
    }
}
