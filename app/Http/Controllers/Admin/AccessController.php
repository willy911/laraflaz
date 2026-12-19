<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Hak akses admin (padanan CI admin/Access: index, form, delete).
 *
 * Status porting: STUB (sengaja tidak diimplementasikan) karena
 * penyimpanan CI tidak tersedia di skema nyata fp_test_dev:
 *  - Tidak ada tabel `access` (SHOW TABLES hanya memuat
 *    bank_account/custom_price/log_sms untuk modul unit ini).
 *  - CI Access@index memperbarui kolom `access` + `sub_access` pada
 *    tabel `admin` untuk username tetap 'adminaccess'; DESCRIBE admin
 *    membuktikan kolom `sub_access` tidak ada dan baris 'adminaccess'
 *    berjumlah 0, jadi semantik CI tidak dapat direproduksi tanpa
 *    perubahan skema (di luar kewenangan unit ini) atau mengarang
 *    akun target.
 *  - CI Access@form adalah CRUD akun admin generik yang tumpang tindih
 *    dengan AdminUserController yang sudah ada.
 *
 * Seluruh method kontrak mengembalikan redirect + flash
 * responseError 'Modul belum tersedia' sesuai brief. Aktifkan modul
 * ini hanya setelah keputusan skema (kolom sub_access atau tabel
 * access) dan akun target dibuat oleh mandor.
 */
class AccessController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_URL = '/admin/access';

    public function index(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        return $this->unavailable();
    }

    public function create(): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return $this->unavailable();
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        return $this->unavailable();
    }

    public function edit(int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return $this->unavailable();
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        return $this->unavailable();
    }

    public function destroy(int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return $this->unavailable();
    }

    private function unavailable(): RedirectResponse
    {
        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseError', 'Modul belum tersedia');
    }
}
