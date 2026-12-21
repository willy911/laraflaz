<?php

namespace Tests\Unit;

use App\Services\Fetch\ProviderDescriptionFetcher;
use PHPUnit\Framework\TestCase;

/**
 * Uji murni ProviderDescriptionFetcher tanpa DB/HTTP/boot Laravel:
 * template URL Perfect Panel, supportsDescriptionFetch,
 * isPerfectPanelDescriptionPayload, dan normalizeDescription.
 */
class ProviderDescriptionFetcherTest extends TestCase
{
    public function test_constants_match_documented_limits(): void
    {
        $this->assertSame(300, ProviderDescriptionFetcher::MAX_REQUESTS);
        $this->assertSame(20, ProviderDescriptionFetcher::CONCURRENCY);
        $this->assertSame(5, ProviderDescriptionFetcher::TIMEOUT);
        $this->assertSame(15, ProviderDescriptionFetcher::MAX_TOTAL_SECONDS);
        $this->assertSame(20, ProviderDescriptionFetcher::SCRAPE_TIMEOUT);
        $this->assertSame(12000000, ProviderDescriptionFetcher::MAX_SCRAPE_BYTES);
    }

    public function test_build_services_page_url_https_keeps_scheme_and_host(): void
    {
        $this->assertSame(
            'https://godofpanel.com/services',
            ProviderDescriptionFetcher::buildServicesPageUrl('https://godofpanel.com/api/v2')
        );
        $this->assertSame(
            'https://godofpanel.com/services',
            ProviderDescriptionFetcher::buildServicesPageUrl('https://godofpanel.com/api/v2?x=1#frag')
        );
    }

    public function test_build_services_page_url_http_keeps_port(): void
    {
        $this->assertSame(
            'http://example.com:8080/services',
            ProviderDescriptionFetcher::buildServicesPageUrl('http://example.com:8080/api/v2?x=1#frag')
        );
        $this->assertSame(
            'https://example.com:8443/services',
            ProviderDescriptionFetcher::buildServicesPageUrl('example.com:8443/api/v2')
        );
    }

    public function test_build_services_page_url_returns_null_for_invalid_endpoint(): void
    {
        $this->assertNull(ProviderDescriptionFetcher::buildServicesPageUrl(null));
        $this->assertNull(ProviderDescriptionFetcher::buildServicesPageUrl(''));
        $this->assertNull(ProviderDescriptionFetcher::buildServicesPageUrl('   '));
        $this->assertNull(ProviderDescriptionFetcher::buildServicesPageUrl('/api/v2'));
        $this->assertNull(ProviderDescriptionFetcher::buildServicesPageUrl('ftp://example.com/api/v2'));
        $this->assertNull(ProviderDescriptionFetcher::buildServicesPageUrl('not a url'));
    }

    public function test_build_template_https_discards_path_and_adds_services_suffix(): void
    {
        $this->assertSame(
            'https://godofpanel.com/services/get-service-description/{id}',
            ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('https://godofpanel.com/api/v2')
        );
    }

    public function test_build_template_http_keeps_port_and_discards_query_fragment(): void
    {
        $this->assertSame(
            'http://example.com:8080/services/get-service-description/{id}',
            ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('http://example.com:8080/api/v2?x=1#frag')
        );
    }

    public function test_build_template_without_scheme_defaults_to_https(): void
    {
        $this->assertSame(
            'https://godofpanel.com/services/get-service-description/{id}',
            ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('godofpanel.com/api/v2')
        );
        $this->assertSame(
            'https://example.com:8443/services/get-service-description/{id}',
            ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('example.com:8443/api/v2')
        );
    }

    public function test_build_template_trims_surrounding_whitespace_and_discards_userinfo(): void
    {
        $this->assertSame(
            'https://godofpanel.com/services/get-service-description/{id}',
            ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('  https://godofpanel.com/api/v2  ')
        );
        $this->assertSame(
            'https://godofpanel.com/services/get-service-description/{id}',
            ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('https://user:pass@godofpanel.com/api/v2')
        );
    }

    public function test_build_template_rejects_null_empty_and_whitespace_only(): void
    {
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate(null));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate(''));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('   '));
    }

    public function test_build_template_rejects_relative_paths(): void
    {
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('/api/v2'));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('//example.com/api/v2'));
    }

    public function test_build_template_rejects_schemes_other_than_http_and_https(): void
    {
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('ftp://example.com/api/v2'));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('file:///etc/passwd'));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('https:example.com/api'));
    }

    public function test_build_template_rejects_internal_whitespace(): void
    {
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('https://exa mple.com/api'));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate("https://example.com/api\r\nX: 1"));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('not a url'));
    }

    public function test_build_template_rejects_empty_host_and_invalid_quad(): void
    {
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('https:///api/v2'));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('http://999.1.1.1/api'));
        $this->assertNull(ProviderDescriptionFetcher::buildPerfectPanelDescriptionUrlTemplate('http://example.com:70000/api'));
    }

    public function test_supports_description_fetch_true_only_when_template_buildable(): void
    {
        $this->assertTrue(ProviderDescriptionFetcher::supportsDescriptionFetch('https://reliablesmm.com/api/v2'));
        $this->assertTrue(ProviderDescriptionFetcher::supportsDescriptionFetch('godofpanel.com/api/v2'));
        $this->assertTrue(ProviderDescriptionFetcher::supportsDescriptionFetch('https://reliablesmm.com/api/v2?x=1#frag'));

        $this->assertFalse(ProviderDescriptionFetcher::supportsDescriptionFetch(null));
        $this->assertFalse(ProviderDescriptionFetcher::supportsDescriptionFetch(''));
        $this->assertFalse(ProviderDescriptionFetcher::supportsDescriptionFetch('   '));
        $this->assertFalse(ProviderDescriptionFetcher::supportsDescriptionFetch('/api/v2'));
        $this->assertFalse(ProviderDescriptionFetcher::supportsDescriptionFetch('ftp://example.com/api/v2'));
        $this->assertFalse(ProviderDescriptionFetcher::supportsDescriptionFetch('not a url'));
    }

    public function test_payload_with_string_or_null_description_is_valid(): void
    {
        $this->assertTrue(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload(['description' => 'Isi']));
        $this->assertTrue(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload(['description' => '']));
        $this->assertTrue(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload(['description' => null]));
    }

    public function test_payload_without_valid_description_key_is_invalid(): void
    {
        $this->assertFalse(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload([]));
        $this->assertFalse(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload(['desc' => 'x']));
        $this->assertFalse(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload(['description' => ['x']]));
        $this->assertFalse(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload(['description' => 123]));
        $this->assertFalse(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload('{"description":"x"}'));
        $this->assertFalse(ProviderDescriptionFetcher::isPerfectPanelDescriptionPayload(null));
    }

    public function test_normalize_description_converts_br_variants_to_newlines(): void
    {
        $fetcher = new ProviderDescriptionFetcher;

        $this->assertSame("Baris 1\nBaris 2", $fetcher->normalizeDescription('Baris 1<br>Baris 2'));
        $this->assertSame("Baris 1\nBaris 2", $fetcher->normalizeDescription('Baris 1<br />Baris 2'));
        $this->assertSame("Baris 1\nBaris 2", $fetcher->normalizeDescription('Baris 1<BR/>Baris 2'));
        $this->assertSame("Baris 1\nBaris 2", $fetcher->normalizeDescription("Baris 1<br />\nBaris 2"));
    }

    public function test_normalize_description_converts_paragraphs_to_newlines(): void
    {
        $fetcher = new ProviderDescriptionFetcher;

        $this->assertSame(
            "Paragraf satu\n\nParagraf dua",
            $fetcher->normalizeDescription('<p>Paragraf satu</p><p>Paragraf dua</p>')
        );
        $this->assertSame(
            'Hanya satu paragraf',
            $fetcher->normalizeDescription('<p class="desc">Hanya satu paragraf</p>')
        );
    }

    public function test_normalize_description_decodes_safe_entities_and_strips_tags(): void
    {
        $fetcher = new ProviderDescriptionFetcher;

        $this->assertSame('A & B tebal', $fetcher->normalizeDescription('A &amp; B &lt;b&gt;tebal&lt;/b&gt;'));
        $this->assertSame('alert(1)Halo', $fetcher->normalizeDescription('&lt;script&gt;alert(1)&lt;/script&gt;Halo'));
        $this->assertSame('Quote "x"', $fetcher->normalizeDescription('Quote &quot;x&quot;'));
    }

    public function test_normalize_description_collapses_multiple_blank_lines_to_one(): void
    {
        $fetcher = new ProviderDescriptionFetcher;

        $this->assertSame("A\n\nB", $fetcher->normalizeDescription('A<br><br><br>B'));
        $this->assertSame("A\n\nB", $fetcher->normalizeDescription("A\r\n\r\n\r\n\r\nB"));
        $this->assertSame("A\nB", $fetcher->normalizeDescription("  A  \n  B  "));
    }

    public function test_normalize_description_returns_null_for_empty_results(): void
    {
        $fetcher = new ProviderDescriptionFetcher;

        $this->assertNull($fetcher->normalizeDescription(null));
        $this->assertNull($fetcher->normalizeDescription(''));
        $this->assertNull($fetcher->normalizeDescription('   '));
        $this->assertNull($fetcher->normalizeDescription('<br>'));
        $this->assertNull($fetcher->normalizeDescription('<p></p>'));
        $this->assertNull($fetcher->normalizeDescription('  <br />  '));
    }

    public function test_normalize_description_keeps_dash_as_is(): void
    {
        $fetcher = new ProviderDescriptionFetcher;

        $this->assertSame('-', $fetcher->normalizeDescription('-'));
    }
}
