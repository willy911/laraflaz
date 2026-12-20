<?php

namespace Tests\Feature;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Uji hardening Host header / proxy (T3):
 *  - X-Forwarded-For/Host tidak dipercaya selama TRUSTED_PROXIES kosong.
 *  - URL generation (route/url) terkunci ke APP_URL sehingga Host atau
 *    X-Forwarded-Host berbahaya tidak bisa membelokkan link reset password.
 *
 * Tidak membutuhkan DB maupun jaringan.
 */
class HostHeaderProxySecurityTest extends TestCase
{
    public function test_forwarded_for_and_host_headers_are_not_trusted(): void
    {
        $request = Request::create('http://app.test/anything', 'GET', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_HOST' => 'app.test',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
            'HTTP_X_FORWARDED_HOST' => 'evil.tld',
        ]);

        /** @var TrustProxies $middleware */
        $middleware = app(TrustProxies::class);

        $response = $middleware->handle($request, function (Request $request) {
            return response()->json([
                'ip' => $request->ip(),
                'host' => $request->getHost(),
            ]);
        });

        $payload = $response->getData(true);

        $this->assertSame('203.0.113.10', $payload['ip'], 'X-Forwarded-For must be ignored.');
        $this->assertNotSame('198.51.100.7', $payload['ip']);
        $this->assertSame('app.test', $payload['host'], 'X-Forwarded-Host must be ignored.');
    }

    public function test_url_generation_ignores_request_host_and_forwarded_host(): void
    {
        $evil = Request::create('http://evil.tld/reset-password', 'GET', [], [], [], [
            'HTTP_HOST' => 'evil.tld',
            'HTTP_X_FORWARDED_HOST' => 'evil.tld',
            'REMOTE_ADDR' => '203.0.113.10',
        ]);

        $this->app->instance('request', $evil);

        $base = rtrim((string) config('app.url'), '/');

        $resetUrl = route('password.reset', [
            'token' => 'abc',
            'email' => 'a@b.test',
        ]);
        $plainUrl = url('/reset-password');

        $this->assertStringStartsWith($base, $resetUrl);
        $this->assertStringNotContainsString('evil.tld', $resetUrl);
        $this->assertStringContainsString('token=abc', $resetUrl);
        $this->assertStringContainsString('email=a%40b.test', $resetUrl);

        $this->assertStringStartsWith($base, $plainUrl);
        $this->assertStringNotContainsString('evil.tld', $plainUrl);
    }
}
