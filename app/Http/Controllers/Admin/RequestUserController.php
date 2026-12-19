<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin request user — port CI admin/Request@user.
 *
 * Isi CI @user persis sebuah stub: hanya bisa diakses AJAX oleh owner dan
 * mengembalikan array statis ['a', 'a']. Tidak ada model, view, query,
 * maupun tabel sumber data "request user" di CI (dan tidak ada tabel
 * semacam itu di skema), jadi fungsinya tidak dapat dipastikan sebagai
 * daftar permintaan upgrade level atau data lain — mengarang sumber data
 * dari tabel user akan menciptakan semantik baru yang tidak ada di CI.
 *
 * Karena itu portingnya read-only sesuai brief: index() me-render halaman
 * kosong yang menjelaskan status stub ini, tanpa aksi tulis apa pun.
 * Method user() dipertahankan sebagai alias nama CI yang mendelegasikan
 * ke index(), agar wiring apa pun (index maupun user) tetap bekerja.
 * Array dummy ['a','a'] sengaja TIDAK direproduksi sebagai data.
 *
 * Otorisasi route (auth:admin + level owner, seperti CI) diwiring mandor.
 */
class RequestUserController extends Controller
{
    use AuthorizesAdminOwner;

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->query('search', ''));

        return Inertia::render('admin/requests/Index', [
            'requests' => [],
            'filters' => [
                'search' => $search,
            ],
            'note' => 'Endpoint CI admin/Request@user adalah stub AJAX yang mengembalikan nilai statis tanpa sumber data; halaman ini read-only dan tidak menampilkan data request user.',
        ]);
    }

    /** Alias nama method CI (@user); delegasi penuh ke index(). */
    public function user(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        return $this->index($request);
    }
}
