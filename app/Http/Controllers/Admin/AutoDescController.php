<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\AutoDesc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin auto desc — port CI admin/Auto_desc (index, form/store,
 * form/update, delete). Tabel nyata auto_desc hanya memiliki name dan
 * description (tanpa timestamp).
 *
 * Nama harus unik pada store dan update; CI hanya memeriksa duplikat
 * saat store (edit CI tidak memeriksa) — pemeriksaan saat update
 * (mengabaikan baris sendiri) adalah penguatan, bukan perubahan
 * semantik yang terlihat pengguna. Batas name mengikuti kolom nyata
 * varchar(120), bukan max_length[150] pada validasi CI.
 */
class AutoDescController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_PATH = '/admin/auto-desc';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));

        $query = AutoDesc::query()
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'));

        $autoDescs = $this->applyTableSort($query, $request, 'id', 'desc', 'auto_desc')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (AutoDesc $autoDesc): array => $this->safeAutoDesc($autoDesc));

        return Inertia::render('admin/auto-descs/Index', [
            'autoDescs' => $autoDescs,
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

        return Inertia::render('admin/auto-descs/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $this->validateAutoDesc($request);

        $autoDesc = AutoDesc::query()->create([
            'name' => trim($validated['name']),
            'description' => $validated['description'],
        ]);

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$autoDesc->id} berhasil ditambahkan.");
    }

    public function edit($id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $autoDesc = AutoDesc::query()->findOrFail($id);

        return Inertia::render('admin/auto-descs/Edit', [
            'autoDesc' => $this->safeAutoDesc($autoDesc),
        ]);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $autoDesc = AutoDesc::query()->findOrFail($id);

        $validated = $this->validateAutoDesc($request, (int) $autoDesc->id);

        $autoDesc->forceFill([
            'name' => trim($validated['name']),
            'description' => $validated['description'],
        ])->save();

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$autoDesc->id} berhasil diperbaharui.");
    }

    public function destroy($id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $autoDesc = AutoDesc::query()->findOrFail($id);

        $autoDesc->delete();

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

        $deleted = AutoDesc::query()->whereIn('id', $ids)->delete();

        $message = "{$deleted} data auto desc berhasil dihapus.";

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => $message]);
        }

        return redirect()->back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', $message);
    }

    /** @return array<string, mixed> */
    private function validateAutoDesc(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('auto_desc', 'name')->ignore($ignoreId),
            ],
            'description' => ['required', 'string'],
        ], [
            'name.unique' => 'Nama sudah ada didatabase.',
        ]);
    }

    /** @return array<string, mixed> */
    private function safeAutoDesc(AutoDesc $autoDesc): array
    {
        return [
            'id' => (int) $autoDesc->id,
            'name' => $autoDesc->name,
            'description' => $autoDesc->description,
        ];
    }
}
