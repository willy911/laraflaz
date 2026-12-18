<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class AuthController extends Controller
{
    public function showLogin(): RedirectResponse|InertiaResponse
    {
        if (Auth::guard('admin')->check()) {
            return redirect('/admin');
        }

        return Inertia::render('admin/auth/login');
    }

    public function login(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $admin = Admin::where('username', trim($validated['username']))->first();

        if (! $admin || ! $admin->password || ! Hash::check($validated['password'], $admin->password)) {
            return back()
                ->withErrors(['username' => 'Username atau Password salah.'])
                ->with('responseError', 'Username atau Password salah.')
                ->withInput($request->except('password'));
        }

        Auth::guard('admin')->login($admin, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect('/admin')->with('responseSuccess', 'Berhasil masuk!');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('admin')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/admin')->with('responseSuccess', 'Berhasil keluar! Sampai jumpa lagi...');
    }
}
