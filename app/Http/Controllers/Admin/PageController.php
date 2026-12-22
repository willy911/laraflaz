<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\Page;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin halaman statis — port CI admin/Page (index, form/store,
 * form/update, delete). Mengelola tabel `page` yang sama yang dibaca
 * Guest PageController@site berdasarkan slug.
 *
 * Slug selalu diturunkan dari title (Str::slug), sama seperti CI
 * url_title(title). Title dan slug harus unik: title mengikuti cek
 * duplikat CI, slug dijaga unik karena lookup publik memakai slug.
 * Aturan CI title alpha_numeric_spaces|max:100 tidak diporting persis —
 * validasi memakai batas kolom nyata varchar(255) agar judul bertanda
 * baca tetap bisa disimpan (slug tetap bersih).
 */
class PageController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_PATH = '/admin/page';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));

        $query = Page::query()
            ->when($search !== '', fn ($query) => $query->where('title', 'like', '%'.$search.'%'));

        $pages = $this->applyTableSort($query, $request, 'id', 'desc', 'page')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Page $page): array => $this->safePage($page));

        return Inertia::render('admin/pages/Index', [
            'pages' => $pages,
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

        return Inertia::render('admin/pages/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
        ]);

        $title = trim($validated['title']);
        $slug = $this->slugFor($title);

        if ($this->titleOrSlugTaken($title, $slug)) {
            return redirect()->back(fallback: self::INDEX_PATH)
                ->withErrors(['title' => 'Judul sudah ada di database.'])
                ->withInput();
        }

        $page = Page::query()->create([
            'title' => $title,
            'slug' => $slug,
            'content' => $validated['content'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$page->id} berhasil ditambahkan.");
    }

    public function edit($id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $page = Page::query()->findOrFail($id);

        return Inertia::render('admin/pages/Edit', [
            'page' => $this->safePage($page),
        ]);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $page = Page::query()->findOrFail($id);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
        ]);

        $title = trim($validated['title']);
        $slug = $this->slugFor($title);

        if ($this->titleOrSlugTaken($title, $slug, (int) $page->id)) {
            return redirect()->back(fallback: self::INDEX_PATH)
                ->withErrors(['title' => 'Judul sudah ada di database.'])
                ->withInput();
        }

        $page->forceFill([
            'title' => $title,
            'slug' => $slug,
            'content' => $validated['content'],
            'updated_at' => now(),
        ])->save();

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$page->id} berhasil diperbaharui.");
    }

    public function destroy($id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $page = Page::query()->findOrFail($id);

        $page->delete();

        return redirect()->back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    private function slugFor(string $title): string
    {
        $slug = Str::slug($title);

        return $slug !== '' ? $slug : 'halaman';
    }

    private function titleOrSlugTaken(string $title, string $slug, ?int $ignoreId = null): bool
    {
        return Page::query()
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->where(fn ($query) => $query->where('title', $title)->orWhere('slug', $slug))
            ->exists();
    }

    /** @return array<string, mixed> */
    private function safePage(Page $page): array
    {
        return [
            'id' => (int) $page->id,
            'title' => $page->title,
            'slug' => $page->slug,
            'content' => $page->content,
            'created_at' => $page->created_at,
            'updated_at' => $page->updated_at,
        ];
    }
}
