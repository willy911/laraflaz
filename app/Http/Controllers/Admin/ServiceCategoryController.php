<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Support\LegacyText;
use App\Support\ServiceCategoryOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin kategori layanan: index/create/edit/delete + getData dropdown.
 * Padanan CI admin/Service_category (index, get_data, form, delete).
 *
 * Semantik delete mengikuti CI delete(): kategori dihapus beserta
 * SEMUA layanan di dalamnya (service_category_id = id), dalam satu
 * transaksi. bulkDestroy() memakai semantik yang sama untuk id terpilih.
 * CI empty() me-truncate SELURUH tabel kategori — sengaja TIDAK
 * diimplementasikan karena truncate massal dinilai terlalu berbahaya
 * untuk permukaan admin ini.
 */
class ServiceCategoryController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_URL = '/admin/service-category';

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

        // Tabel admin selalu memakai urutan manual tersimpan; parameter
        // sort/direction dari request diabaikan sepenuhnya.
        $sort = 'manual';
        $direction = 'asc';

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

        $query = ServiceCategory::query()
            ->select([
                'id',
                'slug',
                'name',
                DB::raw('(SELECT COUNT(*) FROM service WHERE service.service_category_id = service_category.id) AS services_count'),
            ])
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'));

        if (! ServiceCategoryOrder::applyToQuery($query, 'service_category.id')) {
            $query->orderBy('service_category.id', 'asc');
        }

        $categories = $query
            ->paginate($perPage)
            ->appends($request->except(['page', 'sort', 'direction', 'edit']));

        $editParam = filter_var($request->input('edit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return Inertia::render('admin/service-categories/Index', [
            'categories' => $categories,
            'queries' => [
                'total' => ServiceCategory::query()->count(),
                'services' => Service::query()->whereIn('service_category_id', ServiceCategory::query()->select('id'))->count(),
                'with_services' => DB::table('service')->distinct()->count('service_category_id'),
            ],
            'rowsOptions' => self::ROWS_OPTIONS,
            'filters' => [
                'search' => $search,
                'sort' => $sort,
                'direction' => $direction,
                'rows' => (string) $perPage,
            ],
            'openEditId' => $editParam === false ? null : $editParam,
        ]);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/service-categories/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        $name = (string) LegacyText::repairName(trim($validated['name']));
        $slug = $this->slugFor($name);

        if (ServiceCategory::query()->where('slug', $slug)->exists()) {
            return redirect()->back(fallback: self::INDEX_URL)
                ->withErrors(['name' => 'Nama sudah ada didatabase.'])
                ->withInput();
        }

        $category = ServiceCategory::create([
            'slug' => $slug,
            'name' => $name,
        ]);

        return $this->redirectToIndex($request)
            ->with('responseSuccess', "Data #{$category->id} berhasil ditambahkan.");
    }

    public function edit(Request $request, int $id): JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $category = ServiceCategory::query()->select(['id', 'slug', 'name'])->findOrFail($id);

        if ($request->wantsJson()) {
            return response()->json(['category' => $category]);
        }

        return redirect()->to(self::INDEX_URL.'?edit='.$id);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $category = ServiceCategory::query()->findOrFail($id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        $name = (string) LegacyText::repairName(trim($validated['name']));
        $slug = $this->slugFor($name);

        if ($slug !== $category->slug
            && ServiceCategory::query()->where('slug', $slug)->exists()) {
            return redirect()->back(fallback: self::INDEX_URL)
                ->withErrors(['name' => 'Nama sudah ada didatabase.'])
                ->withInput();
        }

        $category->forceFill([
            'slug' => $slug,
            'name' => $name,
        ])->save();

        return $this->redirectToIndex($request)
            ->with('responseSuccess', "Data #{$category->id} berhasil diperbarui.");
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $category = ServiceCategory::query()->findOrFail($id);

        // Semantik CI delete(): layanan di kategori ini ikut terhapus.
        DB::transaction(function () use ($category): void {
            Service::query()->where('service_category_id', $category->id)->delete();
            $category->delete();
        });

        return $this->redirectToIndex($request)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    /**
     * Hapus massal kategori terpilih dengan semantik yang sama seperti
     * destroy(): layanan di dalam kategori ikut terhapus dalam satu transaksi.
     */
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

        [$deletedCategories, $deletedServices] = DB::transaction(function () use ($ids): array {
            $existingIds = ServiceCategory::query()
                ->whereIn('id', $ids)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if ($existingIds === []) {
                return [0, 0];
            }

            $deletedServices = Service::query()->whereIn('service_category_id', $existingIds)->delete();
            $deletedCategories = ServiceCategory::query()->whereIn('id', $existingIds)->delete();

            return [$deletedCategories, $deletedServices];
        });

        $message = "{$deletedCategories} kategori berhasil dihapus beserta {$deletedServices} layanan terkait.";

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => $message]);
        }

        return $this->redirectToIndex($request)
            ->with('responseSuccess', $message);
    }

    /**
     * Redirect ke halaman index sambil mempertahankan query list yang valid
     * (`search` non-empty dan `rows` dalam whitelist) agar preferensi baris
     * per halaman tidak kembali ke default setelah aksi mutasi.
     */
    private function redirectToIndex(Request $request): RedirectResponse
    {
        $params = [];

        $search = trim((string) $request->input('search', ''));

        if ($search !== '') {
            $params['search'] = $search;
        }

        $rowsInput = $request->input('rows');
        $rowsInput = is_int($rowsInput)
            ? (string) $rowsInput
            : (is_string($rowsInput) ? trim($rowsInput) : '');

        if (preg_match('/^[0-9]+$/', $rowsInput) === 1) {
            $rowsCandidate = (int) $rowsInput;

            if (in_array($rowsCandidate, self::ROWS_OPTIONS, true)) {
                $params['rows'] = (string) $rowsCandidate;
            }
        }

        $queryString = http_build_query($params);

        return redirect(self::INDEX_URL.($queryString !== '' ? '?'.$queryString : ''));
    }

    /**
     * Simpan urutan kustom kategori layanan ke website_config.
     */
    public function reorder(Request $request): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $ids = array_values(array_map(static fn ($id): int => (int) $id, $validated['ids']));
        $order = ServiceCategoryOrder::saveOrder($ids);

        if ($order === []) {
            throw ValidationException::withMessages(['ids' => 'Kategori tidak ditemukan.']);
        }

        $message = 'Urutan kategori berhasil disimpan.';

        if ($request->wantsJson()) {
            return response()->json([
                'status' => true,
                'message' => $message,
                'order' => $order,
            ]);
        }

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', $message);
    }

    /**
     * Daftar kategori untuk dropdown AJAX admin: JSON {data: [{id, name}]}.
     * Mendukung filter opsional ?search=.
     */
    public function getData(Request $request): JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->input('search', ''));

        $data = ServiceCategory::query()
            ->select(['id', 'name'])
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->get()
            ->map(fn (ServiceCategory $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ])
            ->all();

        return response()->json(['data' => $data]);
    }

    private function slugFor(string $name): string
    {
        $slug = Str::slug((string) LegacyText::repairName(trim($name)));

        return $slug !== '' ? $slug : 'kategori';
    }
}
