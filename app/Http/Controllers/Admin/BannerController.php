<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\Banner;
use App\Services\Media\ImageUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin banner — port CI admin/Banner (index, form/store, form/update,
 * delete). Field mengikuti skema nyata tabel banner (image, url,
 * created_at): tidak ada updated_at di tabel ini.
 *
 * Unggahan gambar mengikuti pola DepositMethodController tetapi ke
 * folder public/images/uploads/banner di disk public (Storage::store
 * mengembalikan path relatif yang disimpan ke kolom image, sama seperti
 * CI menyimpan 'assets/upload/<file>'). Pada store gambar wajib (sesuai
 * atribut required di view CI); pada update gambar baru bersifat
 * opsional dan gambar lama dipertahankan bila tidak ada berkas baru.
 * created_at hanya diisi saat store — CI mengisinya ulang saat edit,
 * yang diperlakukan sebagai bug copy-paste dan tidak diporting.
 */
class BannerController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_PATH = '/admin/banner';

    private const UPLOAD_PATH = 'images/uploads/banner';

    public function __construct(private readonly ImageUploadService $imageUpload) {}

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));

        $query = Banner::query()
            ->when($search !== '', fn ($query) => $query->where('url', 'like', '%'.$search.'%'));

        $banners = $this->applyTableSort($query, $request, 'id', 'desc', 'banner')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Banner $banner): array => $this->safeBanner($banner));

        return Inertia::render('admin/banners/Index', [
            'banners' => $banners,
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

        return Inertia::render('admin/banners/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'url' => ['required', 'string'],
            'image' => ['required', 'image', 'mimes:jpeg,jpg,png,gif,svg,webp', 'max:10240'],
        ]);

        $path = $this->storeImage($request->file('image'));

        $banner = Banner::query()->create([
            'image' => $path,
            'url' => trim($validated['url']),
            'created_at' => now(),
        ]);

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$banner->id} berhasil ditambahkan.");
    }

    public function edit($id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $banner = Banner::query()->findOrFail($id);

        return Inertia::render('admin/banners/Edit', [
            'banner' => $this->safeBanner($banner),
        ]);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $banner = Banner::query()->findOrFail($id);

        $validated = $request->validate([
            'url' => ['required', 'string'],
            'image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,gif,svg,webp', 'max:10240'],
        ]);

        $attributes = [
            'url' => trim($validated['url']),
        ];

        if ($request->hasFile('image')) {
            $attributes['image'] = $this->storeImage($request->file('image'));
        }

        $banner->forceFill($attributes)->save();

        return redirect(self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$banner->id} berhasil diperbaharui.");
    }

    public function destroy($id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $banner = Banner::query()->findOrFail($id);

        $banner->delete();

        return redirect()->back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    /** Coba CDN dulu; fallback ke disk public dengan pola path existing. */
    private function storeImage(UploadedFile $file): string
    {
        $cdnUrl = $this->imageUpload->upload($file, self::UPLOAD_PATH);

        if ($cdnUrl !== null) {
            return $cdnUrl;
        }

        return (string) $file->store(self::UPLOAD_PATH, 'public');
    }

    /** @return array<string, mixed> */
    private function safeBanner(Banner $banner): array
    {
        return [
            'id' => (int) $banner->id,
            'image' => $banner->image,
            'url' => $banner->url,
            'created_at' => $banner->created_at,
        ];
    }
}
