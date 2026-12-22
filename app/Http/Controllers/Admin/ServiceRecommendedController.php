<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceRecommended;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin layanan rekomendasi — port CI admin/Service_recommended
 * (index, form/store, form/update, delete, service_list). Tabel nyata
 * service_recommended menyimpan service_id + created_at (tanpa
 * updated_at); satu layanan hanya boleh direkomendasikan sekali
 * (pemeriksaan duplikat CI dipertahankan sebagai unique rule).
 *
 * serviceList() adalah padanan CI service_list($categoryId): JSON
 * {data: [{id, name}]} berisi layanan AKTIF (status = 1), terfilter
 * opsional berdasarkan service_category_id dan kata kunci pencarian.
 * CI mengembalikan potongan HTML <option>; di sini dikembalikan data
 * JSON murni mengikuti pola getData ServiceCategoryController.
 * Form create/edit tetap menerima daftar kategori + layanan aktif
 * sebagai props agar pilihan awal saat edit selalu tersedia.
 */
class ServiceRecommendedController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_PATH = '/admin/service-recommended';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));

        $query = ServiceRecommended::query()
            ->select([
                'service_recommended.id',
                'service_recommended.service_id',
                'service_recommended.created_at',
                'service.name as service_name',
            ])
            ->leftJoin('service', 'service.id', '=', 'service_recommended.service_id')
            ->when($search !== '', fn ($query) => $query->where('service.name', 'like', '%'.$search.'%'));

        $recommendations = $this->applyTableSort($query, $request, 'id', 'desc', 'service_recommended', [
            'service_name' => 'service.name',
        ])
            ->paginate(15)
            ->withQueryString()
            ->through(fn ($row): array => [
                'id' => (int) $row->id,
                'service_id' => (int) $row->service_id,
                'service_name' => $row->service_name,
                'created_at' => $row->created_at,
            ]);

        return Inertia::render('admin/service-recommended/Index', [
            'recommendations' => $recommendations,
            'filters' => [
                'search' => $search,
            ],
        ]);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/service-recommended/Create', [
            'serviceCategories' => $this->serviceCategories(),
            'services' => $this->activeServices(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $this->validateRecommendation($request);

        $recommendation = ServiceRecommended::query()->create([
            'service_id' => (int) $validated['service_id'],
            'created_at' => now(),
        ]);

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$recommendation->id} berhasil ditambahkan.");
    }

    public function edit($id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $recommendation = ServiceRecommended::query()->findOrFail($id);

        return Inertia::render('admin/service-recommended/Edit', [
            'recommendation' => $this->safeRecommendation($recommendation),
            'serviceCategories' => $this->serviceCategories(),
            'services' => $this->activeServices(),
        ]);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $recommendation = ServiceRecommended::query()->findOrFail($id);

        $validated = $this->validateRecommendation($request, (int) $recommendation->id);

        $recommendation->forceFill([
            'service_id' => (int) $validated['service_id'],
        ])->save();

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$recommendation->id} berhasil diperbaharui.");
    }

    public function destroy($id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $recommendation = ServiceRecommended::query()->findOrFail($id);

        $recommendation->delete();

        return redirect()->back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    public function bulkDestroy(Request $request): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $ids = array_values(array_map(static fn ($id): int => (int) $id, $validated['ids']));

        $deleted = ServiceRecommended::query()->whereIn('id', $ids)->delete();

        $message = "{$deleted} layanan rekomendasi berhasil dihapus.";

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => $message]);
        }

        return redirect()->back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', $message);
    }

    /**
     * Daftar layanan aktif untuk dropdown: JSON {data: [{id, name}]}.
     * Mendukung filter opsional ?service_category_id= dan ?search=.
     */
    public function serviceList(Request $request): JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $categoryId = $request->input('service_category_id')
            ?? $request->input('category_id')
            ?? $request->input('category');
        $search = trim((string) $request->input('search', ''));

        $data = Service::query()
            ->select(['id', 'name'])
            ->where('status', 1)
            ->when(is_numeric($categoryId), fn ($query) => $query->where('service_category_id', (int) $categoryId))
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->get()
            ->map(fn (Service $service): array => [
                'id' => (int) $service->id,
                'name' => (string) $service->name,
            ])
            ->all();

        return response()->json(['data' => $data]);
    }

    /** @return array<string, mixed> */
    private function validateRecommendation(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'service_id' => [
                'required', 'integer', 'exists:service,id',
                Rule::unique('service_recommended', 'service_id')->ignore($ignoreId),
            ],
        ], [
            'service_id.exists' => 'Layanan tidak ditemukan.',
            'service_id.unique' => 'Layanan ini sudah ada di Database.',
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function serviceCategories(): array
    {
        return ServiceCategory::query()
            ->select(['id', 'name'])
            ->orderBy('name')
            ->get()
            ->map(fn (ServiceCategory $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> Layanan aktif untuk dropdown form. */
    private function activeServices(): array
    {
        return Service::query()
            ->select(['id', 'name', 'service_category_id'])
            ->where('status', 1)
            ->orderBy('name')
            ->get()
            ->map(fn (Service $service): array => [
                'id' => (int) $service->id,
                'name' => (string) $service->name,
                'service_category_id' => (int) $service->service_category_id,
            ])
            ->all();
    }

    /** @return array<string, mixed> */
    private function safeRecommendation(ServiceRecommended $recommendation): array
    {
        $serviceName = Service::query()
            ->where('id', $recommendation->service_id)
            ->value('name');

        return [
            'id' => (int) $recommendation->id,
            'service_id' => (int) $recommendation->service_id,
            'service_name' => $serviceName,
            'created_at' => $recommendation->created_at,
        ];
    }
}
