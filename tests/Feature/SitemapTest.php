<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Uji sitemap XML publik `GET /sitemap.xml`.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — test membuat halaman
 * disposable berprefix `zz-sitemap-test-` di tabel `page` dan selalu
 * membersihkannya di setUp/tearDown, termasuk bila test gagal.
 */
class SitemapTest extends TestCase
{
    private const SITEMAP_NAMESPACE = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private const SLUG_PREFIX = 'zz-sitemap-test-';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Sitemap tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupTestPages();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestPages();
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_sitemap_xml_lists_only_public_urls(): void
    {
        $slug = self::SLUG_PREFIX.'basic';
        $updatedAt = '2026-01-02 03:04:05';

        $this->insertPage($slug, $updatedAt);

        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $contentType = (string) $response->headers->get('Content-Type');
        $this->assertStringStartsWith('application/xml', $contentType);

        $body = (string) $response->getContent();
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $body);

        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml, 'Sitemap harus XML valid.');
        $this->assertSame('urlset', $xml->getName());

        $namespaces = $xml->getDocNamespaces();
        $this->assertSame(self::SITEMAP_NAMESPACE, $namespaces[''] ?? null);

        $nodes = $this->parseUrlNodes($xml);

        $landing = route('guest.landing');
        $priceList = route('guest.price-list');
        $documentation = route('api.documentation');
        $pageUrl = route('guest.page', ['slug' => $slug]);

        foreach ([$landing, $priceList, $documentation, $pageUrl] as $expectedLoc) {
            $this->assertArrayHasKey($expectedLoc, $nodes, 'Sitemap harus memuat '.$expectedLoc);
        }

        $this->assertSame('daily', $nodes[$landing]['changefreq']);
        $this->assertSame('1.0', $nodes[$landing]['priority']);
        $this->assertSame('daily', $nodes[$priceList]['changefreq']);
        $this->assertSame('0.9', $nodes[$priceList]['priority']);
        $this->assertSame('weekly', $nodes[$documentation]['changefreq']);
        $this->assertSame('0.5', $nodes[$documentation]['priority']);

        $expectedLastmod = Carbon::parse($updatedAt)->toAtomString();
        $this->assertSame($expectedLastmod, $nodes[$pageUrl]['lastmod']);

        foreach (array_keys($nodes) as $loc) {
            $this->assertStringNotContainsString('/admin', $loc, 'URL admin tidak boleh ada di sitemap.');
            $this->assertStringNotContainsString('/login', $loc, 'URL login tidak boleh ada di sitemap.');
        }
    }

    public function test_invalid_slug_is_excluded_from_sitemap(): void
    {
        $invalidSlug = self::SLUG_PREFIX.'bad slug';

        $this->insertPage($invalidSlug, '2026-01-03 00:00:00');

        $response = $this->get('/sitemap.xml');

        $response->assertOk();

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString($invalidSlug, $body);
        $this->assertStringNotContainsString(rawurlencode($invalidSlug), $body);

        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml, 'Sitemap harus XML valid.');

        $nodes = $this->parseUrlNodes($xml);

        foreach (array_keys($nodes) as $loc) {
            $this->assertStringNotContainsString(self::SLUG_PREFIX, $loc, 'Slug tidak valid tidak boleh muncul di sitemap.');
        }
    }

    /**
     * @return array<string, array{lastmod: string|null, changefreq: string|null, priority: string|null}>
     */
    private function parseUrlNodes(\SimpleXMLElement $xml): array
    {
        $xml->registerXPathNamespace('sm', self::SITEMAP_NAMESPACE);

        $nodes = [];

        foreach ($xml->xpath('/sm:urlset/sm:url') ?: [] as $node) {
            $node->registerXPathNamespace('sm', self::SITEMAP_NAMESPACE);

            $loc = $node->xpath('sm:loc');
            $lastmod = $node->xpath('sm:lastmod');
            $changefreq = $node->xpath('sm:changefreq');
            $priority = $node->xpath('sm:priority');

            $nodes[(string) ($loc[0] ?? '')] = [
                'lastmod' => isset($lastmod[0]) ? (string) $lastmod[0] : null,
                'changefreq' => isset($changefreq[0]) ? (string) $changefreq[0] : null,
                'priority' => isset($priority[0]) ? (string) $priority[0] : null,
            ];
        }

        return $nodes;
    }

    private function insertPage(string $slug, string $updatedAt): void
    {
        DB::table('page')->insert([
            'title' => 'Sitemap Test '.$slug,
            'slug' => $slug,
            'content' => 'Disposable page for sitemap test.',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => $updatedAt,
        ]);
    }

    private function cleanupTestPages(): void
    {
        DB::table('page')
            ->where('slug', 'like', self::SLUG_PREFIX.'%')
            ->delete();
    }
}
