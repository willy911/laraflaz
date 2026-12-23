<?php

namespace Tests\Feature;

use App\Support\SafeOutboundUrl;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Uji kontrak SafeOutboundUrl::assertSafeResolved(): URL + IP tervalidasi +
 * opsi Guzzle (CURLOPT_RESOLVE untuk hostname ber-IP, allow_redirects false).
 *
 * Tanpa query DB dan tanpa DNS internet: hanya literal IP publik dan fixture
 * .test/.example pada environment testing.
 */
class SafeOutboundUrlPinnedOptionsTest extends TestCase
{
    public function test_literal_ipv4_returns_resolved_contract_without_resolve_entry(): void
    {
        $result = SafeOutboundUrl::assertSafeResolved('https://8.8.8.8/dns');

        $this->assertSame('https://8.8.8.8/dns', $result['url']);
        $this->assertSame('8.8.8.8', $result['host']);
        $this->assertSame(443, $result['port']);
        $this->assertSame(['8.8.8.8'], $result['ips']);
        $this->assertFalse($result['options']['allow_redirects']);
        $this->assertArrayNotHasKey('curl', $result['options']);
    }

    public function test_test_fixture_host_returns_empty_ips_without_resolve_entry(): void
    {
        $result = SafeOutboundUrl::assertSafeResolved('http://example.test/api');

        $this->assertSame('http://example.test/api', $result['url']);
        $this->assertSame('example.test', $result['host']);
        $this->assertSame(80, $result['port']);
        $this->assertSame([], $result['ips']);
        $this->assertFalse($result['options']['allow_redirects']);
        $this->assertArrayNotHasKey('curl', $result['options']);
    }

    public function test_explicit_port_is_preserved(): void
    {
        $result = SafeOutboundUrl::assertSafeResolved('https://example.test:8443/x');

        $this->assertSame('https://example.test:8443/x', $result['url']);
        $this->assertSame('example.test', $result['host']);
        $this->assertSame(8443, $result['port']);
        $this->assertSame([], $result['ips']);
        $this->assertFalse($result['options']['allow_redirects']);
        $this->assertArrayNotHasKey('curl', $result['options']);
    }

    public function test_ipv6_literal_host_is_unbracketed_and_public(): void
    {
        $result = SafeOutboundUrl::assertSafeResolved('https://[2606:4700:4700::1111]/');

        $this->assertSame('https://[2606:4700:4700::1111]/', $result['url']);
        $this->assertSame('2606:4700:4700::1111', $result['host']);
        $this->assertSame(443, $result['port']);
        $this->assertSame(['2606:4700:4700::1111'], $result['ips']);
        $this->assertFalse($result['options']['allow_redirects']);
        $this->assertArrayNotHasKey('curl', $result['options']);
    }

    public function test_legacy_assert_safe_returns_same_trimmed_url(): void
    {
        $url = "  https://example.test/api \n";

        $this->assertSame('https://example.test/api', SafeOutboundUrl::assertSafe($url));
        $this->assertSame(
            SafeOutboundUrl::assertSafe($url),
            SafeOutboundUrl::assertSafeResolved($url)['url']
        );
        $this->assertTrue(SafeOutboundUrl::isSafe($url));
    }

    public function test_trailing_dot_host_is_normalized_in_returned_url(): void
    {
        $result = SafeOutboundUrl::assertSafeResolved('https://Example.Test.:8443/api?x=1#frag');

        $this->assertSame('https://example.test:8443/api?x=1#frag', $result['url']);
        $this->assertSame('example.test', $result['host']);
        $this->assertSame(8443, $result['port']);
        $this->assertSame([], $result['ips']);
        $this->assertFalse($result['options']['allow_redirects']);
        $this->assertArrayNotHasKey('curl', $result['options']);

        $this->assertSame(
            'https://example.test/api',
            SafeOutboundUrl::assertSafe('https://example.test./api')
        );
    }

    public function test_resolved_contract_rejects_private_targets(): void
    {
        foreach ([
            'http://127.0.0.1/',
            'http://169.254.169.254/latest/meta-data/',
            'http://[::1]/',
            'http://localhost/',
        ] as $url) {
            $threw = false;

            try {
                SafeOutboundUrl::assertSafeResolved($url);
            } catch (InvalidArgumentException) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Harus ditolak: '.$url);
        }
    }
}
