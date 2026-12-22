<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\ApiProvider;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin layanan: index/detail/create/edit/delete/status.
 * Padanan CI admin/Service (index, form, delete, detail, status,
 * filter). Aksi massal terpilih (padanan delete_mass/nonaktif_massal)
 * dilayani bulkAction(); active_all_data/nonactive_all_data,
 * update_service_by_api, service_off_by_api, dan insight TIDAK
 * termasuk kontrak modul ini.
 *
 * Semantik harga mengikuti CI: nilai `price` dari form adalah harga
 * dasar; yang disimpan adalah price + profit. Form edit menerima
 * `base_price` (= price - profit) agar tidak terjadi profit ganda.
 * Perubahan status juga menyelaraskan is_auto_update dan menulis
 * service_log, sama seperti CI status()/delete().
 *
 * Keamanan props: provider hanya id + name (api_key/secret_key
 * provider tidak pernah dikirim). Filter kategori/status memakai
 * query string (pengganti session filter CI pada filter()).
 */
class ServiceController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_URL = '/admin/service';

    /**
     * Pilihan jumlah baris per halaman yang diizinkan untuk daftar admin.
     */
    private const ROWS_OPTIONS = [10, 15, 25, 50, 100];

    private const DEFAULT_ROWS = 15;

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->input('search', ''));
        $categoryId = $request->input('category_id', $request->input('service_category_id'));
        $status = $request->input('status');
        $apiId = $request->input('api_id');

        $rowsInput = $request->input('rows');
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

        $baseQuery = $this->serviceQuery(withDescription: false)
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';

                $query->where(function ($query) use ($like) {
                    $query->where('service.name', 'like', $like)
                        ->orWhereRaw('CAST(service.id AS CHAR) LIKE ?', [$like])
                        ->orWhereRaw('CAST(service.api_service_id AS CHAR) LIKE ?', [$like]);
                });
            })
            ->when($categoryId !== null && $categoryId !== '' && is_numeric($categoryId), fn ($query) => $query->where('service.service_category_id', (int) $categoryId))
            ->when($apiId !== null && $apiId !== '' && is_numeric($apiId), fn ($query) => $query->where('service.api_id', (int) $apiId));

        $queries = [
            'total' => (clone $baseQuery)->count('service.id'),
            'active' => (clone $baseQuery)->where('service.status', 1)->count('service.id'),
            'inactive' => (clone $baseQuery)->where('service.status', 0)->count('service.id'),
            'categories' => ServiceCategory::query()->count(),
        ];

        $servicesQuery = (clone $baseQuery)
            ->when($status !== null && $status !== '' && in_array((string) $status, ['0', '1'], true), fn ($query) => $query->where('service.status', (int) $status));

        $services = $this->applyTableSort($servicesQuery, $request, 'id', 'desc', 'service', [
            'service_category_name' => 'sc.name',
            'api_name' => 'a.name',
        ])
            ->paginate($perPage)
            ->appends($request->except(['detail', 'edit', 'page']));

        $detailParam = filter_var($request->input('detail'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $editParam = filter_var($request->input('edit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return Inertia::render('admin/services/Index', [
            'services' => $services,
            'queries' => $queries,
            'rowsOptions' => self::ROWS_OPTIONS,
            'filters' => [
                'search' => $search,
                'category_id' => $categoryId !== null && $categoryId !== '' ? (string) $categoryId : '',
                'status' => $status !== null && $status !== '' ? (string) $status : '',
                'api_id' => $apiId !== null && $apiId !== '' ? (string) $apiId : '',
                'rows' => (string) $perPage,
            ],
            'categories' => $this->categoryOptions(),
            'providers' => $this->providerOptions(),
            'openDetailId' => $detailParam === false ? null : $detailParam,
            'openEditId' => $editParam === false ? null : $editParam,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $service = $this->serviceQuery()
            ->where('service.id', $id)
            ->firstOrFail();

        $orderStats = DB::table('order_list')
            ->where('service_id', $id)
            ->selectRaw('COUNT(*) AS total, COALESCE(SUM(price), 0) AS revenue')
            ->first();

        $data = [
            'service' => $service,
            'orderStats' => [
                'total' => (int) ($orderStats->total ?? 0),
                'revenue' => (float) ($orderStats->revenue ?? 0),
            ],
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return redirect()->to(self::INDEX_URL.'?detail='.$id);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/services/Create', [
            'categories' => $this->categoryOptions(),
            'providers' => $this->providerOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $this->normalizeCategoryInput($request);
        $validated = $this->validateService($request);

        $service = Service::create($this->buildPayload($validated, $request, null));

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$service->id} berhasil ditambahkan.");
    }

    public function edit(Request $request, int $id): JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $service = Service::query()->findOrFail($id);
        $data = $service->toArray();
        // Harga dasar form (CI): price tersimpan sudah termasuk profit.
        $data['base_price'] = round((float) $service->price - (float) $service->profit, 2);

        if ($request->wantsJson()) {
            return response()->json([
                'service' => $data,
                'categories' => $this->categoryOptions(),
                'providers' => $this->providerOptions(),
            ]);
        }

        return redirect()->to(self::INDEX_URL.'?edit='.$id);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $this->normalizeCategoryInput($request);
        $service = Service::query()->findOrFail($id);
        $validated = $this->validateService($request, $service);

        $service->forceFill($this->buildPayload($validated, $request, $service))->save();

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$service->id} berhasil diperbarui.");
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $service = Service::query()->findOrFail($id);

        DB::transaction(function () use ($service): void {
            // CI delete(): tulis log DIHAPUS lalu hapus layanan.
            ServiceLog::create([
                'service_id' => (string) $service->id,
                'name' => (string) $service->name,
                'type' => 'DIHAPUS',
                'note' => 'Layanan dihapus',
                'update_type' => 'DELETED',
                'updated_at' => now(),
            ]);

            $service->delete();
        });

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    public function toggleStatus(Request $request, int $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $service = Service::query()->findOrFail($id);

        if ($request->filled('status') && in_array((string) $request->input('status'), ['0', '1'], true)) {
            $status = (int) $request->input('status');
        } else {
            $status = (int) $service->status === 1 ? 0 : 1;
        }

        // CI status(): is_auto_update mengikuti status aktif/nonaktif.
        $service->forceFill([
            'status' => $status,
            'is_auto_update' => $status,
            'updated_at' => now(),
        ])->save();

        ServiceLog::create([
            'service_id' => (string) $service->id,
            'name' => (string) $service->name,
            'type' => $status === 1 ? 'LAYANAN AKTIF' : 'MAINTENANCE',
            'note' => $status === 1 ? 'Layanan bisa digunakan kembali' : 'Layanan tidak bisa digunakan',
            'update_type' => $status === 1 ? 'ACTIVATED' : 'DISABLED',
            'updated_at' => now(),
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Status berhasil diubah']);
        }

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', 'Status berhasil diubah');
    }

    /**
     * Aksi massal atas layanan terpilih: nonaktifkan, aktifkan, atau hapus.
     * Semantik mengikuti toggleStatus()/destroy(): aktif/nonaktif menyelaraskan
     * is_auto_update + menulis service_log; hapus menulis log DIHAPUS lalu
     * menghapus layanan, semuanya dalam satu transaksi.
     */
    public function bulkAction(Request $request): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['disable', 'activate', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'min:1'],
        ], [
            'action.required' => 'Aksi wajib dipilih.',
            'action.in' => 'Aksi tidak valid.',
            'ids.required' => 'Pilih minimal satu layanan.',
            'ids.array' => 'Daftar layanan tidak valid.',
            'ids.min' => 'Pilih minimal satu layanan.',
            'ids.max' => 'Maksimal 500 layanan per aksi massal.',
            'ids.*.integer' => 'ID layanan tidak valid.',
            'ids.*.min' => 'ID layanan tidak valid.',
        ]);

        $action = (string) $validated['action'];
        // Normalisasi: integer unik agar hitungan & pesan tidak dobel.
        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));

        $affected = DB::transaction(function () use ($ids, $action): int {
            $services = Service::query()->whereIn('id', $ids)->get();

            foreach ($services as $service) {
                if ($action === 'disable' || $action === 'activate') {
                    // CI nonaktif_massal: status=0, is_auto_update ikut 0 + log.
                    // Aktifkan adalah kebalikannya: status=1, is_auto_update=1.
                    $activating = $action === 'activate';
                    $status = $activating ? 1 : 0;

                    $service->forceFill([
                        'status' => $status,
                        'is_auto_update' => $status,
                        'updated_at' => now(),
                    ])->save();

                    ServiceLog::create([
                        'service_id' => (string) $service->id,
                        'name' => (string) $service->name,
                        'type' => $activating ? 'LAYANAN AKTIF' : 'MAINTENANCE',
                        'note' => $activating ? 'Layanan bisa digunakan kembali' : 'Layanan tidak bisa digunakan',
                        'update_type' => $activating ? 'ACTIVATED' : 'DISABLED',
                        'updated_at' => now(),
                    ]);
                } else {
                    // CI delete(): tulis log DIHAPUS lalu hapus layanan.
                    ServiceLog::create([
                        'service_id' => (string) $service->id,
                        'name' => (string) $service->name,
                        'type' => 'DIHAPUS',
                        'note' => 'Layanan dihapus',
                        'update_type' => 'DELETED',
                        'updated_at' => now(),
                    ]);

                    $service->delete();
                }
            }

            return $services->count();
        });

        if ($affected === 0) {
            $message = 'Layanan terpilih tidak ditemukan.';

            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $message], 404);
            }

            return redirect()->back(fallback: self::INDEX_URL)
                ->with('responseError', $message);
        }

        $message = match ($action) {
            'disable' => "{$affected} layanan berhasil dinonaktifkan.",
            'activate' => "{$affected} layanan berhasil diaktifkan.",
            default => "{$affected} layanan berhasil dihapus.",
        };

        if ($request->wantsJson()) {
            return response()->json(['status' => 'success', 'message' => $message]);
        }

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', $message);
    }

    /**
     * Query layanan dengan nama kategori & provider (id+name saja).
     */
    private function serviceQuery(bool $withDescription = true)
    {
        $columns = [
            'service.id',
            'service.service_category_id',
            'service.api_id',
            'service.api_service_id',
            'service.name',
            'service.price',
            'service.profit',
            'service.custom_profit',
            'service.min',
            'service.max',
            'service.status',
            'service.api',
            'service.is_refill',
            'service.is_cancel',
            'service.is_auto_update',
            'service.type',
            'service.time',
            'service.updated_at',
        ];

        if ($withDescription) {
            $columns[] = 'service.description';
        }

        return Service::query()
            ->leftJoin('service_category as sc', 'sc.id', '=', 'service.service_category_id')
            ->leftJoin('api as a', 'a.id', '=', 'service.api_id')
            ->select([...$columns, 'sc.name as service_category_name', 'a.name as api_name']);
    }

    private function normalizeCategoryInput(Request $request): void
    {
        if (! $request->filled('service_category_id') && $request->filled('category_id')) {
            $request->merge(['service_category_id' => $request->input('category_id')]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateService(Request $request, ?Service $service = null): array
    {
        $validated = $request->validate([
            'service_category_id' => ['required', 'integer', Rule::exists('service_category', 'id')],
            'api_id' => ['required', 'integer', Rule::exists('api', 'id')],
            'api_service_id' => [
                'required', 'integer', 'min:1',
                Rule::unique('service', 'api_service_id')
                    ->where(fn ($query) => $query->where('api_id', (int) $request->input('api_id')))
                    ->ignore($service?->id),
            ],
            'name' => ['required', 'string', 'min:1', 'max:230'],
            'description' => ['required', 'string'],
            // `price` dari form = harga dasar; disimpan sebagai price + profit (CI).
            'price' => ['required', 'numeric', 'min:0'],
            'profit' => ['required', 'numeric', 'min:0'],
            'custom_profit' => ['nullable', 'integer', 'min:0'],
            'min' => ['required', 'integer', 'min:1'],
            'max' => ['required', 'integer', 'gte:min'],
            'type' => ['nullable', 'string', 'max:250'],
            'time' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in([0, 1, '0', '1'])],
            'api' => ['nullable', 'boolean'],
            'is_refill' => ['nullable', 'boolean'],
            'is_cancel' => ['nullable', 'boolean'],
            'is_auto_update' => ['nullable', 'boolean'],
        ], [
            'api_service_id.unique' => 'API ID Layanan sudah ada di database.',
            'service_category_id.exists' => 'Kategori tidak ditemukan.',
            'api_id.exists' => 'API tidak ditemukan.',
        ]);

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function buildPayload(array $validated, Request $request, ?Service $service): array
    {
        $isUpdate = $service !== null;

        $flag = function (string $key, int $default) use ($request, $isUpdate, $service): int {
            if ($request->has($key)) {
                return $request->boolean($key) ? 1 : 0;
            }

            return $isUpdate ? (int) $service->{$key} : $default;
        };

        $status = isset($validated['status'])
            ? (int) $validated['status']
            : ($isUpdate ? (int) $service->status : 1);

        $type = ! empty($validated['type'])
            ? trim($validated['type'])
            : ($isUpdate ? (string) $service->type : 'Default');

        $time = ! empty($validated['time'])
            ? trim($validated['time'])
            : ($isUpdate ? (string) $service->time : 'New Service');

        return [
            'service_category_id' => (int) $validated['service_category_id'],
            'api_id' => (int) $validated['api_id'],
            'api_service_id' => (int) $validated['api_service_id'],
            'name' => trim($validated['name']),
            'description' => trim($validated['description']),
            // CI: price tersimpan = harga dasar form + profit.
            'price' => (float) $validated['price'] + (float) $validated['profit'],
            'profit' => (float) $validated['profit'],
            'custom_profit' => (int) ($validated['custom_profit'] ?? ($isUpdate ? $service->custom_profit : 0)),
            'min' => (int) $validated['min'],
            'max' => (int) $validated['max'],
            'api' => $flag('api', 0),
            'is_refill' => $flag('is_refill', 0),
            'is_cancel' => $flag('is_cancel', 0),
            'is_auto_update' => $flag('is_auto_update', 1),
            'status' => $status,
            'type' => $type,
            'time' => $time,
            // Tabel service hanya punya updated_at (NOT NULL).
            'updated_at' => now(),
        ];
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
}
