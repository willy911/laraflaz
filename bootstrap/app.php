<?php

use App\Http\Middleware\EnsureAdminOwner;
use App\Http\Middleware\EnsureUserActive;
use App\Http\Middleware\EnsureWebsiteNotUnderMaintenance;
use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyManiStatusAccess;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'admin.owner' => EnsureAdminOwner::class,
            'user.active' => EnsureUserActive::class,
            'mani.access' => VerifyManiStatusAccess::class,
        ]);

        // Header keamanan global (CSP, nosniff, referrer, clickjacking, HSTS).
        $middleware->append(SecurityHeaders::class);
        // Redirect HTTP -> HTTPS (301) saat production (menghormati trusted proxy).
        $middleware->append(ForceHttps::class);

        // Rate limiter bernama "api" untuk seluruh grup route API (legacy + REST v1).
        $middleware->throttleApi('api');

        // Proxy tepercaya hanya dari daftar IP/CIDR eksplisit (TRUSTED_PROXIES).
        // Wildcard '*' / '**' selalu ditolak; bila daftar kosong, trustProxies(at)
        // tidak dipanggil sehingga TrustProxies mereset trusted proxies ke [] dan
        // header X-Forwarded-* dari klien diabaikan.
        //
        // Callback withMiddleware berjalan saat kernel di-resolve, sebelum
        // konfigurasi dimuat, jadi pembacaan config ditunda sampai aplikasi
        // booted (config sudah tersedia).
        $applyTrustedProxies = static function () use ($middleware): void {
            $trustedProxies = config('app.trusted_proxies');
            $trustedProxies = is_string($trustedProxies)
                ? explode(',', $trustedProxies)
                : (is_array($trustedProxies) ? $trustedProxies : []);

            $trustedProxies = array_values(array_filter(
                array_map(
                    static fn ($proxy): string => is_string($proxy) ? trim($proxy) : '',
                    $trustedProxies
                ),
                static fn (string $proxy): bool => $proxy !== '' && $proxy !== '*' && $proxy !== '**'
            ));

            if ($trustedProxies !== []) {
                $middleware->trustProxies(at: $trustedProxies);
            }
        };

        if (app()->bound('config')) {
            $applyTrustedProxies();
        } else {
            app()->booted($applyTrustedProxies);
        }

        // Tolak Host header di luar APP_URL (+ subdomain) saat production.
        $middleware->trustHosts();
        // Tamu area admin diarahkan ke /admin/login (guard admin), bukan /login user.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin', 'admin/*')
            ? route('admin.login')
            : route('login'));
        // Admin yang sudah login membuka /admin/login diarahkan ke dashboard admin.
        $middleware->redirectUsersTo(fn (Request $request) => $request->is('admin', 'admin/*')
            ? '/admin'
            : '/');
        $middleware->validateCsrfTokens(except: [
            '/callback/*',
            '/notif/*',
        ]);
        $middleware->web(append: [
            EnsureWebsiteNotUnderMaintenance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
