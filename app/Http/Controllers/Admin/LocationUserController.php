<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Lokasi pengguna (read-only). Padanan CI admin/Location_user::index.
 *
 * Verifikasi skema (fp_test_dev, SHOW TABLES 2026-12-16): tabel
 * `location` (model CI Location_model) TIDAK ADA. Mengikuti brief,
 * tabel tidak dibuat/di-migrate oleh unit ini. Controller bersifat
 * dinamis:
 *  - Tabel tidak ada -> redirect back + flash responseError
 *    'Modul belum tersedia'. Perilaku ini yang aktif pada database
 *    saat ini dan di-assert oleh test.
 *  - Tabel ada -> index read-only: location.* bergabung dengan
 *    user.username (CI inner join user.id = location.id_user),
 *    filter sederhana `search` pada username, 30 baris per halaman,
 *    urut id DESC. Kolom tanggal CI bernama 'tangga' dan koordinat
 *    dieja 'langtitude'/'longtitude' di CI; controller memilih
 *    location.* apa adanya sehingga ejaan kolom nyata yang dipakai.
 *
 * Otorisasi route (auth:admin + level owner) diwiring mandor.
 * URL diasumsikan mengikuti route-map: /admin/location-users.
 */
class LocationUserController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_URL = '/admin/location-users';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        if (! Schema::hasTable('location')) {
            return redirect()->back(fallback: self::INDEX_URL)
                ->with('responseError', 'Modul belum tersedia');
        }

        $search = trim((string) $request->input('search', ''));

        $query = DB::table('location')
            ->join('user', 'user.id', '=', 'location.id_user')
            ->select(['location.*', 'user.username as username'])
            ->when($search !== '', fn ($query) => $query->where('user.username', 'like', '%'.$search.'%'));

        $locations = $this->applyTableSort($query, $request, 'id', 'desc', 'location', [
            'username' => 'user.username',
        ])->paginate(30)->withQueryString();

        return Inertia::render('admin/locations/Index', [
            'locations' => $locations,
            'filters' => ['search' => $search],
        ]);
    }
}
