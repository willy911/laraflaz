<?php

use App\Http\Middleware\EnsureAdminOwner;
use App\Http\Middleware\EnsureWebsiteNotUnderMaintenance;
use App\Http\Middleware\HandleInertiaRequests;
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
        ]);
        $middleware->trustProxies(at: '*');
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
            '/paydisini/callback',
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
