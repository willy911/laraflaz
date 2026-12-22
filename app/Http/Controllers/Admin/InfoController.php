<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\Info;
use App\Support\SafeHtml;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin informasi — port CI admin/Info (index, form/store, form/update,
 * delete). Field mengikuti skema nyata tabel info (category enum
 * info/service/maintenance/update, content, is_popup).
 *
 * Semantik CI yang dipertahankan: bila is_popup aktif, semua user
 * ditandai belum membaca popup (user.is_read_popup = 0) dalam transaksi
 * yang sama. Checkbox form mengirim 1/0; input selain itu dinormalkan
 * lewat rule boolean Laravel.
 */
class InfoController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_PATH = '/admin/info';

    private const CATEGORIES = ['info', 'service', 'maintenance', 'update'];

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));
        $category = (string) $request->query('category', '');

        $query = Info::query()
            ->when($search !== '', fn ($query) => $query->where('content', 'like', '%'.$search.'%'))
            ->when(in_array($category, self::CATEGORIES, true), fn ($query) => $query->where('category', $category));

        $infos = $this->applyTableSort($query, $request, 'id', 'desc', 'info')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Info $info): array => $this->safeInfo($info));

        return Inertia::render('admin/infos/Index', [
            'infos' => $infos,
            'filters' => [
                'search' => $search,
                'category' => $category,
            ],
            'options' => $this->options(),
        ]);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/infos/Create', [
            'options' => $this->options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $this->validateInfo($request);

        $info = DB::transaction(function () use ($validated): Info {
            $info = Info::query()->create([
                'category' => $validated['category'],
                'content' => $validated['content'],
                'is_popup' => $validated['is_popup'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->resetPopupReadFlags($validated['is_popup']);

            return $info;
        });

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$info->id} berhasil ditambahkan.");
    }

    public function edit($id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $info = Info::query()->findOrFail($id);

        return Inertia::render('admin/infos/Edit', [
            'info' => $this->safeInfo($info),
            'options' => $this->options(),
        ]);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $info = Info::query()->findOrFail($id);

        $validated = $this->validateInfo($request);

        DB::transaction(function () use ($info, $validated): void {
            $info->forceFill([
                'category' => $validated['category'],
                'content' => $validated['content'],
                'is_popup' => $validated['is_popup'],
                'updated_at' => now(),
            ])->save();

            $this->resetPopupReadFlags($validated['is_popup']);
        });

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$info->id} berhasil diperbaharui.");
    }

    public function destroy($id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $info = Info::query()->findOrFail($id);

        $info->delete();

        return redirect()->back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validateInfo(Request $request): array
    {
        $validated = $request->validate([
            'category' => ['required', 'string', 'in:'.implode(',', self::CATEGORIES)],
            'content' => ['required', 'string'],
            'is_popup' => ['nullable', 'boolean'],
        ]);

        $validated['is_popup'] = ! empty($validated['is_popup']) ? 1 : 0;
        $validated['content'] = SafeHtml::sanitize((string) $validated['content']);

        return $validated;
    }

    /** Semantik CI: popup baru menandai semua user belum membaca popup. */
    private function resetPopupReadFlags(int $isPopup): void
    {
        if ($isPopup === 1 && Schema::hasColumn('user', 'is_read_popup')) {
            DB::table('user')->update(['is_read_popup' => 0]);
        }
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'categories' => self::CATEGORIES,
        ];
    }

    /** @return array<string, mixed> */
    private function safeInfo(Info $info): array
    {
        return [
            'id' => (int) $info->id,
            'category' => $info->category,
            'content' => SafeHtml::sanitize($info->content !== null ? (string) $info->content : ''),
            'is_popup' => (int) $info->is_popup,
            'created_at' => $info->created_at,
            'updated_at' => $info->updated_at,
        ];
    }
}
