<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Cek defensif admin level `owner` di controller admin.
 *
 * Route middleware `admin.owner` tetap lapisan utama; helper ini adalah
 * defense-in-depth untuk pemanggilan controller langsung (mis. dari
 * controller lain atau test) agar tidak bergantung penuh pada route.
 */
trait AuthorizesAdminOwner
{
    /**
     * Kembalikan null bila admin berlevel `owner`; selain itu redirect ke
     * /admin dengan pesan error yang sama seperti middleware `admin.owner`.
     */
    protected function ownerDenied(?Request $request = null): ?RedirectResponse
    {
        $request ??= request();

        $admin = $request->user('admin') ?? Auth::guard('admin')->user();

        if ($admin !== null && (string) ($admin->level ?? '') === 'owner') {
            return null;
        }

        return redirect('/admin')->with('responseError', 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.');
    }
}
