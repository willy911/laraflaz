<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Child;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin child panel — port CI admin/Childpanel (index, detail, status).
 *
 * CI: index() hanya membaca 20 baris terbaru dan menampilkan dropdown
 * status ['Pending' => warning, 'Activated' => success]; detail() adalah
 * partial AJAX berisi ID + NAMA; status($id, $status) mengubah
 * `child.status` + `updated_at` tetapi HANYA untuk admin level 'owner'
 * (selain owner di-redirect ke /admin dengan flash 'Akses Tidak Sah!').
 *
 * Yang sengaja TIDAK diporting: provisioning domain/nameserver/hosting
 * (tidak ada di CI juga — admin mengerjakannya manual di luar aplikasi),
 * dan view detail CI yang menampilkan kolom `name` yang tidak ada pada
 * tabel `child` (bug view lama). Detail di sini menampilkan kolom nyata
 * `child`. Hash password admin child (`child_pass`) tidak pernah
 * dikirim ke frontend karena termasuk kredensial.
 *
 * Pembuatan childpanel oleh admin tidak ada di CI (hanya user/API yang
 * membuat), jadi tidak ada create/store di sini.
 */
class ChildPanelController extends Controller
{
    /** Status persis CI admin/Childpanel::index()/status(). */
    public const STATUSES = ['Pending', 'Activated'];

    /** Warna badge persis CI (warning/success). */
    public const STATUS_COLORS = [
        'Pending' => 'warning',
        'Activated' => 'success',
    ];

    private const INDEX_PATH = '/admin/childpanel';

    public function index(Request $request): InertiaResponse
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');

        $childpanels = Child::query()
            ->leftJoin('user as u', 'u.id', '=', 'child.user_id')
            ->when(in_array($status, self::STATUSES, true), fn ($query) => $query->where('child.status', $status))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('child.domain', 'like', '%'.$search.'%')
                        ->orWhere('child.child_username', 'like', '%'.$search.'%')
                        ->orWhere('u.username', 'like', '%'.$search.'%');

                    if (ctype_digit($search)) {
                        $query->orWhere('child.id', (int) $search);
                    }
                });
            })
            ->orderByDesc('child.id')
            ->select([
                'child.id', 'child.user_id', 'u.username',
                'child.domain', 'child.child_username', 'child.status',
                'child.created_at', 'child.updated_at',
            ])
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Child $child): array => $this->safeChild($child, false));

        return Inertia::render('admin/childpanels/Index', [
            'childpanels' => $childpanels,
            'statuses' => self::STATUSES,
            'statusColors' => self::STATUS_COLORS,
            'filters' => [
                'status' => $status,
                'search' => $search,
            ],
        ]);
    }

    public function show(Request $request, $id): InertiaResponse|JsonResponse
    {
        $child = Child::query()
            ->leftJoin('user as u', 'u.id', '=', 'child.user_id')
            ->where('child.id', $id)
            ->select([
                'child.id', 'child.user_id', 'u.username', 'u.full_name as user_full_name',
                'child.domain', 'child.child_username', 'child.status',
                'child.created_at', 'child.updated_at',
            ])
            ->first();

        abort_if($child === null, 404);

        $data = [
            'childpanel' => $this->safeChild($child, true),
            'statuses' => self::STATUSES,
            'statusColors' => self::STATUS_COLORS,
        ];

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/childpanels/Show', $data);
    }

    public function updateStatus(Request $request, $id): RedirectResponse
    {
        // CI status(): hanya owner. Level lain di-redirect dengan flash.
        if ($request->user('admin')?->level !== 'owner') {
            return redirect('/admin')
                ->with('responseError', 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.');
        }

        $child = Child::query()->findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(self::STATUSES)],
        ], [
            'status.required' => 'Status wajib diisi.',
            'status.in' => 'Status tidak valid.',
        ]);

        $child->forceFill([
            'status' => $validated['status'],
            'updated_at' => now()->toDateTimeString(),
        ])->save();

        return back(fallback: self::INDEX_PATH)
            ->with('responseSuccess', 'Perubahan status berhasil! Data #'.$child->id.' berhasil diubah.');
    }

    /**
     * @return array<string, mixed> Tanpa child_pass (kredensial).
     */
    private function safeChild(Child $child, bool $detail): array
    {
        $data = [
            'id' => (int) $child->id,
            'user_id' => (int) $child->user_id,
            'username' => $child->getAttribute('username'),
            'domain' => $child->domain,
            'child_username' => $child->child_username,
            'status' => $child->status,
            'status_color' => self::STATUS_COLORS[$child->status] ?? 'warning',
            'created_at' => $child->created_at,
            'updated_at' => $child->updated_at,
        ];

        if ($detail) {
            $data['user_full_name'] = $child->getAttribute('user_full_name');
        }

        return $data;
    }
}
