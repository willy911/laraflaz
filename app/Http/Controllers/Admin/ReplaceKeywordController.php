<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\ReplaceKeyword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin replace keyword — port CI admin/Replace_keyword (index,
 * form/store, form/update, delete). Tabel nyata replace_keyword hanya
 * memiliki name dan target (tanpa timestamp); keduanya varchar(255),
 * sehingga batas validasi mengikuti kolom (CI memakai max_length[150]
 * untuk name).
 */
class ReplaceKeywordController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_PATH = '/admin/replace-keyword';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));

        $query = ReplaceKeyword::query()
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'));

        $replaceKeywords = $this->applyTableSort($query, $request, 'id', 'desc', 'replace_keyword')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (ReplaceKeyword $keyword): array => $this->safeKeyword($keyword));

        return Inertia::render('admin/replace-keywords/Index', [
            'replaceKeywords' => $replaceKeywords,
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

        return Inertia::render('admin/replace-keywords/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $this->validateKeyword($request);

        $keyword = ReplaceKeyword::query()->create([
            'name' => trim($validated['name']),
            'target' => $validated['target'],
        ]);

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$keyword->id} berhasil ditambahkan.");
    }

    public function edit($id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $keyword = ReplaceKeyword::query()->findOrFail($id);

        return Inertia::render('admin/replace-keywords/Edit', [
            'replaceKeyword' => $this->safeKeyword($keyword),
        ]);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $keyword = ReplaceKeyword::query()->findOrFail($id);

        $validated = $this->validateKeyword($request, (int) $keyword->id);

        $keyword->forceFill([
            'name' => trim($validated['name']),
            'target' => $validated['target'],
        ])->save();

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$keyword->id} berhasil diperbaharui.");
    }

    public function destroy($id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $keyword = ReplaceKeyword::query()->findOrFail($id);

        $keyword->delete();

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

        $deleted = ReplaceKeyword::query()->whereIn('id', $ids)->delete();

        $message = "{$deleted} data replace keyword berhasil dihapus.";

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => $message]);
        }

        return redirect()->back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', $message);
    }

    /** @return array<string, mixed> */
    private function validateKeyword(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('replace_keyword', 'name')->ignore($ignoreId),
            ],
            'target' => ['required', 'string', 'max:255'],
        ], [
            'name.unique' => 'Nama sudah ada didatabase.',
        ]);
    }

    /** @return array<string, mixed> */
    private function safeKeyword(ReplaceKeyword $keyword): array
    {
        return [
            'id' => (int) $keyword->id,
            'name' => $keyword->name,
            'target' => $keyword->target,
        ];
    }
}
