<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin pengelola akun admin: index/create/edit/delete.
 * Padanan CI admin/Admin (index, form, delete).
 *
 * Keamanan props: hanya id, username, full_name, level yang dipilih
 * eksplisit. password dan remember_token tidak pernah dikirim ke
 * browser (CI lama memakai select * pada index — tidak dipertahankan).
 *
 * Deviasi sadar dari CI (diminta brief): akun admin yang sedang login
 * tidak boleh menghapus dirinya sendiri.
 */
class AdminUserController extends Controller
{
    /** @var list<string> */
    private const SAFE_FIELDS = ['id', 'username', 'full_name', 'level'];

    private const LEVELS = ['owner', 'admin'];

    private const INDEX_URL = '/admin/admin';

    private const OWNER_ERROR = 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if (($guard = $this->guardOwner($request)) !== null) {
            return $guard;
        }

        $search = trim((string) $request->input('search', ''));
        $level = $request->input('level');

        $baseQuery = Admin::query()
            ->select(self::SAFE_FIELDS)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('username', 'like', '%'.$search.'%')
                        ->orWhere('full_name', 'like', '%'.$search.'%');
                });
            });

        $queries = [
            'total' => (clone $baseQuery)->count(),
            'owner' => (clone $baseQuery)->where('level', 'owner')->count(),
            'admin' => (clone $baseQuery)->where('level', 'admin')->count(),
        ];

        $adminsQuery = (clone $baseQuery)
            ->when(is_string($level) && in_array($level, self::LEVELS, true), fn ($query) => $query->where('level', $level));

        $admins = $this->applyTableSort($adminsQuery, $request, 'id', 'desc', 'admin')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('admin/admins/Index', [
            'admins' => $admins,
            'queries' => $queries,
            'filters' => [
                'search' => $search,
                'level' => is_string($level) ? $level : '',
            ],
        ]);
    }

    public function create(Request $request): InertiaResponse|RedirectResponse
    {
        if (($guard = $this->guardOwner($request)) !== null) {
            return $guard;
        }

        return Inertia::render('admin/admins/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        if (($guard = $this->guardOwner($request)) !== null) {
            return $guard;
        }

        $validated = $request->validate([
            'username' => [
                'required', 'string', 'min:5', 'max:12',
                'regex:/^[A-Za-z0-9_]+$/',
                Rule::unique('admin', 'username'),
            ],
            'full_name' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'min:5'],
            'level' => ['required', Rule::in(self::LEVELS)],
        ], [
            'username.unique' => 'Username sudah ada didatabase.',
        ]);

        $admin = Admin::create([
            'username' => Str::lower(trim($validated['username'])),
            'password' => Hash::make($validated['password']),
            'full_name' => trim($validated['full_name']),
            'level' => $validated['level'],
        ]);

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$admin->id} berhasil ditambahkan.");
    }

    public function edit(Request $request, int $id): InertiaResponse|RedirectResponse
    {
        if (($guard = $this->guardOwner($request)) !== null) {
            return $guard;
        }

        $admin = Admin::query()->select(self::SAFE_FIELDS)->findOrFail($id);

        return Inertia::render('admin/admins/Edit', [
            'admin' => $admin,
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if (($guard = $this->guardOwner($request)) !== null) {
            return $guard;
        }

        $admin = Admin::query()->findOrFail($id);

        $validated = $request->validate([
            'username' => [
                'required', 'string', 'min:5', 'max:12',
                'regex:/^[A-Za-z0-9_]+$/',
                Rule::unique('admin', 'username')->ignore($admin->id),
            ],
            'full_name' => ['required', 'string', 'max:100'],
            // Password kosong = tidak berubah (semantik CI edit).
            'password' => ['nullable', 'string', 'min:5'],
            'level' => ['required', Rule::in(self::LEVELS)],
        ], [
            'username.unique' => 'Username sudah ada didatabase.',
        ]);

        $data = [
            'username' => Str::lower(trim($validated['username'])),
            'full_name' => trim($validated['full_name']),
            'level' => $validated['level'],
        ];

        if (! empty($validated['password'])) {
            $data['password'] = Hash::make($validated['password']);
        }

        $admin->forceFill($data)->save();

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$admin->id} berhasil diperbaharui.");
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        if (($guard = $this->guardOwner($request)) !== null) {
            return $guard;
        }

        $admin = Admin::query()->findOrFail($id);

        $currentAdmin = $request->user('admin') ?? Auth::guard('admin')->user();

        if ($currentAdmin !== null && (int) $currentAdmin->id === (int) $admin->id) {
            return redirect()->back(fallback: self::INDEX_URL)
                ->withErrors(['admin' => 'Anda tidak dapat menghapus akun admin yang sedang login.'])
                ->with('responseError', 'Anda tidak dapat menghapus akun admin yang sedang login.');
        }

        $admin->delete();

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    /**
     * Defense-in-depth: hanya admin level `owner` yang boleh mengelola akun admin.
     * Non-owner dikembalikan ke /admin dengan flash error ala legacy CI.
     */
    private function guardOwner(Request $request): ?RedirectResponse
    {
        $admin = $request->user('admin') ?? Auth::guard('admin')->user();

        if ($admin !== null && (string) ($admin->level ?? '') === 'owner') {
            return null;
        }

        return redirect('/admin')->with('responseError', self::OWNER_ERROR);
    }
}
