<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\TestCase;

/**
 * Uji middleware header keamanan (T13): CSP + X-Content-Type-Options,
 * Referrer-Policy, X-Frame-Options, HSTS. Tidak membutuhkan DB maupun jaringan.
 */
class SecurityHeadersTest extends TestCase
{
    public function test_sets_security_headers_when_missing(): void
    {
        $middleware = new SecurityHeaders();

        $request = Request::create('http://app.test/', 'GET');

        $response = $middleware->handle($request, function () {
            return new Response('ok', 200);
        });

        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertNotSame('', $csp, 'Content-Security-Policy must be present.');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);

        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
    }

    public function test_csp_allows_jsdelivr_for_tinymce_scripts_and_styles(): void
    {
        $directives = $this->parseCsp(SecurityHeaders::CSP);

        $this->assertArrayHasKey('script-src', $directives);
        $this->assertArrayHasKey('style-src', $directives);
        $this->assertContains('https://cdn.jsdelivr.net', $directives['script-src']);
        $this->assertContains('https://cdn.jsdelivr.net', $directives['style-src']);

        // Origin lama tetap diizinkan.
        $this->assertContains("'self'", $directives['script-src']);
        $this->assertContains("'unsafe-inline'", $directives['script-src']);
        $this->assertContains("'self'", $directives['style-src']);
        $this->assertContains("'unsafe-inline'", $directives['style-src']);
        $this->assertContains('https://fonts.bunny.net', $directives['style-src']);
    }

    public function test_csp_allows_cloudflare_insights_beacon_on_script_src_only(): void
    {
        $directives = $this->parseCsp(SecurityHeaders::CSP);

        $this->assertArrayHasKey('script-src', $directives);
        $this->assertArrayHasKey('style-src', $directives);

        $this->assertContains('https://static.cloudflareinsights.com', $directives['script-src']);
        // Origin lama tetap diizinkan pada script-src.
        $this->assertContains('https://cdn.jsdelivr.net', $directives['script-src']);
        $this->assertContains("'self'", $directives['script-src']);
        $this->assertContains("'unsafe-inline'", $directives['script-src']);

        // Cloudflare Web Analytics hanya untuk script, bukan style.
        $this->assertNotContains('https://static.cloudflareinsights.com', $directives['style-src']);
    }

    public function test_csp_allows_turnstile_script_on_script_src_only(): void
    {
        $directives = $this->parseCsp(SecurityHeaders::CSP);

        $this->assertArrayHasKey('script-src', $directives);
        $this->assertArrayHasKey('style-src', $directives);
        $this->assertArrayHasKey('font-src', $directives);
        $this->assertArrayHasKey('default-src', $directives);
        $this->assertArrayHasKey('img-src', $directives);

        // Cloudflare Turnstile: api.js dimuat oleh CaptchaWidget, hanya script-src.
        $turnstile = 'https://challenges.cloudflare.com';
        $this->assertContains($turnstile, $directives['script-src']);
        $this->assertNotContains($turnstile, $directives['style-src']);
        $this->assertNotContains($turnstile, $directives['font-src']);
        $this->assertNotContains($turnstile, $directives['default-src']);
        $this->assertNotContains($turnstile, $directives['img-src']);

        // Origin lama tetap diizinkan pada script-src.
        $this->assertContains("'self'", $directives['script-src']);
        $this->assertContains("'unsafe-inline'", $directives['script-src']);
        $this->assertContains('https://cdn.jsdelivr.net', $directives['script-src']);
        $this->assertContains('https://static.cloudflareinsights.com', $directives['script-src']);
        $this->assertContains('https://www.googletagmanager.com', $directives['script-src']);
        $this->assertContains('https://s.widgetwhats.com', $directives['script-src']);
    }

    public function test_csp_allows_custom_tag_origins_per_directive(): void
    {
        $directives = $this->parseCsp(SecurityHeaders::CSP);

        $this->assertArrayHasKey('script-src', $directives);
        $this->assertArrayHasKey('style-src', $directives);
        $this->assertArrayHasKey('font-src', $directives);
        $this->assertArrayHasKey('img-src', $directives);

        // Google Tag Manager/gtag: hanya script-src.
        $gtm = 'https://www.googletagmanager.com';
        $this->assertContains($gtm, $directives['script-src']);
        $this->assertNotContains($gtm, $directives['style-src']);
        $this->assertNotContains($gtm, $directives['font-src']);
        $this->assertNotContains($gtm, $directives['default-src']);
        $this->assertNotContains($gtm, $directives['img-src']);

        // Widget WhatsApp: script-src + style-src (wwwa.js menyuntikkan <link
        // rel="stylesheet"> dari origin yang sama).
        $widgetwhats = 'https://s.widgetwhats.com';
        $this->assertContains($widgetwhats, $directives['script-src']);
        $this->assertContains($widgetwhats, $directives['style-src']);
        $this->assertNotContains($widgetwhats, $directives['font-src']);
        $this->assertNotContains($widgetwhats, $directives['default-src']);
        $this->assertNotContains($widgetwhats, $directives['img-src']);

        // Cloudflare Insights tetap hanya script-src.
        $cloudflare = 'https://static.cloudflareinsights.com';
        $this->assertContains($cloudflare, $directives['script-src']);
        $this->assertNotContains($cloudflare, $directives['style-src']);
        $this->assertNotContains($cloudflare, $directives['font-src']);
        $this->assertNotContains($cloudflare, $directives['default-src']);
        $this->assertNotContains($cloudflare, $directives['img-src']);

        // Origin lama tetap diizinkan pada script-src.
        $this->assertContains("'self'", $directives['script-src']);
        $this->assertContains("'unsafe-inline'", $directives['script-src']);
        $this->assertContains('https://cdn.jsdelivr.net', $directives['script-src']);
        $this->assertContains('https://static.cloudflareinsights.com', $directives['script-src']);

        // Directive lain tidak berubah.
        $this->assertSame(["'self'"], $directives['default-src'] ?? null);
        $this->assertSame(["'none'"], $directives['object-src'] ?? null);
        $this->assertSame(["'self'"], $directives['base-uri'] ?? null);
        $this->assertSame(["'self'"], $directives['form-action'] ?? null);
        $this->assertSame(["'self'"], $directives['frame-ancestors'] ?? null);
    }

    public function test_csp_keeps_other_security_directives_locked_down(): void
    {
        $directives = $this->parseCsp(SecurityHeaders::CSP);

        $this->assertSame(["'none'"], $directives['object-src'] ?? null);
        $this->assertSame(["'self'"], $directives['base-uri'] ?? null);
        $this->assertSame(["'self'"], $directives['form-action'] ?? null);
        $this->assertSame(["'self'"], $directives['frame-ancestors'] ?? null);
        $this->assertSame(["'self'"], $directives['default-src'] ?? null);
    }

    public function test_sets_hsts_for_secure_requests(): void
    {
        $middleware = new SecurityHeaders();

        $request = Request::create('https://app.test/', 'GET');

        $response = $middleware->handle($request, function () {
            return new Response('ok', 200);
        });

        $this->assertSame(
            'max-age=31536000; includeSubDomains',
            $response->headers->get('Strict-Transport-Security')
        );
    }

    public function test_sets_hsts_in_production(): void
    {
        $middleware = new SecurityHeaders();

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $request = Request::create('http://app.test/', 'GET');

            $response = $middleware->handle($request, function () {
                return new Response('ok', 200);
            });
        } finally {
            $this->app['env'] = $originalEnv;
        }

        $this->assertSame(SecurityHeaders::HSTS, $response->headers->get('Strict-Transport-Security'));
    }

    public function test_does_not_overwrite_existing_headers(): void
    {
        $middleware = new SecurityHeaders();

        $existingCsp = "default-src 'none'";
        $existingHsts = 'max-age=600';

        $request = Request::create('https://app.test/', 'GET');

        $response = $middleware->handle($request, function () use ($existingCsp, $existingHsts) {
            $response = new Response('ok', 200);
            $response->headers->set('Content-Security-Policy', $existingCsp);
            $response->headers->set('X-Content-Type-Options', 'custom-sniff');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Frame-Options', 'DENY');
            $response->headers->set('Strict-Transport-Security', $existingHsts);

            return $response;
        });

        $this->assertSame($existingCsp, $response->headers->get('Content-Security-Policy'));
        $this->assertSame('custom-sniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame($existingHsts, $response->headers->get('Strict-Transport-Security'));
    }

    /**
     * Pecah string CSP menjadi map directive => daftar source.
     *
     * @return array<string, list<string>>
     */
    private function parseCsp(string $csp): array
    {
        $directives = [];

        foreach (explode(';', $csp) as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            $tokens = preg_split('/\s+/', $part) ?: [];
            $name = array_shift($tokens);
            $directives[$name] = array_values($tokens);
        }

        return $directives;
    }
}
