<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserActive
{
    /**
     * Tolak user yang statusnya nonaktif (status !== 1) dari route yang
     * dilindungi. Guest dibiarkan lewat agar middleware `auth` tetap
     * menangani redirect login seperti biasa.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');

        if ($user === null) {
            return $next($request);
        }

        if ((int) ($user->status ?? 0) === 1) {
            return $next($request);
        }

        $message = 'Akun Anda telah dinonaktifkan. Silakan hubungi admin.';

        auth('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() || $request->is('request/*')) {
            return response()->json([
                'status' => false,
                'type' => 'alert',
                'msg' => $message,
            ], Response::HTTP_UNAUTHORIZED);
        }

        return redirect()->route('login')->with('responseError', $message);
    }
}
