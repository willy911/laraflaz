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
}
