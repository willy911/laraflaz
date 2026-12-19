<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guard route khusus admin level `owner` (padanan CI admin('level') == 'owner').
 *
 * Non-owner: request JSON dibalas 403 {message}; request web di-redirect ke
 * /admin dengan flash responseError seperti perilaku legacy CI.
 */
class EnsureAdminOwner
{
    private const OWNER_ERROR = 'Akses Tidak Sah! Anda tidak memiliki akses ke halaman tersebut.';

    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user('admin') ?? Auth::guard('admin')->user();

        if ($admin !== null && (string) ($admin->level ?? '') === 'owner') {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => self::OWNER_ERROR], 403);
        }

        return redirect('/admin')->with('responseError', self::OWNER_ERROR);
    }
}
