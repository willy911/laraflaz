<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Redirect HTTP -> HTTPS (301) di environment production.
 *
 * Nonaktif saat local/testing agar pengembangan dan test suite tetap berjalan
 * di HTTP. Memakai $request->secure() sehingga skema dari trusted proxy
 * (X-Forwarded-Proto) dihormati. Dapat dimatikan lewat config app.force_https
 * (FORCE_HTTPS=false).
 */
class ForceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('production') || ! config('app.force_https', true)) {
            return $next($request);
        }

        if ($request->secure()) {
            return $next($request);
        }

        $target = 'https://'.$request->getHost().$request->getRequestUri();

        return redirect()->away($target, 301);
    }
}
