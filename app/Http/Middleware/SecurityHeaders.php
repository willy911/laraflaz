<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan global (T13): Content-Security-Policy + pertahanan dasar
 * (anti MIME sniffing, referrer policy, clickjacking, HSTS).
 *
 * CSP disesuaikan dengan aset app saat ini:
 *  - inline <style> dan script Inertia/Vite (@routes, @viteReactRefresh, @vite)
 *    membutuhkan 'unsafe-inline' pada style-src/script-src.
 *  - font brand dimuat dari https://fonts.bunny.net.
 *  - TinyMCE beserta skin/plugin-nya dimuat dari CDN jsDelivr
 *    (https://cdn.jsdelivr.net), sehingga origin tersebut diizinkan pada
 *    script-src dan style-src.
 *  - Cloudflare Web Analytics menyuntikkan beacon otomatis lewat proxy
 *    Cloudflare (https://static.cloudflareinsights.com/beacon.min.js/...),
 *    sehingga origin tersebut diizinkan pada script-src saja.
 *  - Tag tambahan dari website_config (tags_header/tags_body) memuat Google Tag
 *    Manager/gtag (https://www.googletagmanager.com) pada script-src saja,
 *    serta widget WhatsApp (https://s.widgetwhats.com) pada script-src dan
 *    style-src: wwwa.js menyuntikkan <link rel="stylesheet"> dari origin yang
 *    sama (https://s.widgetwhats.com/wwwa/....css) sehingga style-src wajib
 *    mengizinkannya. Iframe/transport sudah tercakup frame-src/connect-src.
 *  - Cloudflare Turnstile (CaptchaWidget, captcha-widget.jsx) memuat script
 *    https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit,
 *    sehingga origin https://challenges.cloudflare.com diizinkan pada
 *    script-src saja (iframe/transport sudah tercakup frame-src/connect-src https:).
 * HSTS dikirim untuk request secure atau environment production.
 * Header yang sudah ada pada response tidak ditimpa.
 */
class SecurityHeaders
{
    public const CSP = "default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://static.cloudflareinsights.com https://www.googletagmanager.com https://s.widgetwhats.com https://challenges.cloudflare.com; style-src 'self' 'unsafe-inline' https://fonts.bunny.net https://cdn.jsdelivr.net https://s.widgetwhats.com; font-src 'self' data: https://fonts.bunny.net; img-src 'self' data: blob: https:; connect-src 'self' https:; frame-src 'self' https:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";

    public const HSTS = 'max-age=31536000; includeSubDomains';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
        ];

        if ($request->secure() || app()->environment('production')) {
            $headers['Strict-Transport-Security'] = self::HSTS;
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
