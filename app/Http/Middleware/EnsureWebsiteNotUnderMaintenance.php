<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureWebsiteNotUnderMaintenance
{
    /**
     * Path yang tetap boleh diakses saat website dalam pemeliharaan.
     *
     * @var list<string>
     */
    protected array $except = [
        'admin',
        'admin/*',
        'up',
        'callback',
        'callback/*',
        'notif',
        'notif/*',
        'paydisini/callback',
        'passdisini/callback',
        'mani/status',
        'request',
        'request/*',
        'api',
        'api/*',
    ];

    /**
     * Blokir request web non-admin saat is_website_under_maintenance = 'on'.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isUnderMaintenance() || $this->shouldBypass($request)) {
            return $next($request);
        }

        $message = 'Website sedang dalam pemeliharaan.';

        if ($request->expectsJson()) {
            return response()
                ->json(['message' => $message], Response::HTTP_SERVICE_UNAVAILABLE)
                ->header('Cache-Control', 'no-store');
        }

        return response($message, Response::HTTP_SERVICE_UNAVAILABLE, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Baca setting maintenance langsung dari DB per request agar toggle admin
     * langsung berlaku. Error DB dianggap 'off' supaya website tidak crash total.
     */
    protected function isUnderMaintenance(): bool
    {
        try {
            $row = DB::table('website_config')
                ->where('name', 'is_website_under_maintenance')
                ->orderBy('id')
                ->first(['value']);

            return $row !== null && $row->value === 'on';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Area admin dan kontrak eksternal/server-to-server tidak ikut terblokir.
     */
    protected function shouldBypass(Request $request): bool
    {
        return $request->is(...$this->except);
    }
}
