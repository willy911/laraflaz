<?php

namespace Tests\Feature;

use App\Support\WebsiteTags;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Uji rendering server-side tag tambahan owner (tags_header/tags_body)
 * dari website_config ke root Blade.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Nilai lama tags_header/tags_body
 * di-snapshot di setUp dan dikembalikan persis di tearDown (termasuk
 * bila baris awalnya tidak ada).
 */
class WebsiteTagsTest extends TestCase
{
    private const HEADER_SENTINEL = '<meta name="zz-website-tags-header" content="zz-header-sentinel">';

    private const BODY_SENTINEL = '<div id="zz-website-tags-body">zz-body-sentinel</div>';

    /** @var array<string, array<string, mixed>|null> */
    private array $snapshot = [];

    private bool $snapshotReady = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('WebsiteTagsTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->snapshot = [];

        foreach (['tags_header', 'tags_body'] as $name) {
            $row = DB::table('website_config')->where('name', $name)->first();
            $this->snapshot[$name] = $row === null ? null : (array) $row;
        }

        $this->snapshotReady = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->snapshotReady) {
                $this->restoreSnapshot();
            }
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil assertion test.
        } finally {
            parent::tearDown();
        }
    }

    public function test_guest_page_renders_tags_raw_in_head_and_body_positions(): void
    {
        $this->setTags(self::HEADER_SENTINEL, self::BODY_SENTINEL);

        $response = $this->get('/');
        $response->assertOk();

        $content = (string) $response->getContent();

        // Sentinel muncul RAW, bukan ter-escape.
        $this->assertStringContainsString(self::HEADER_SENTINEL, $content);
        $this->assertStringContainsString(self::BODY_SENTINEL, $content);
        $this->assertStringNotContainsString(e(self::HEADER_SENTINEL), $content);
        $this->assertStringNotContainsString(e(self::BODY_SENTINEL), $content);

        // tags_header tepat sebelum </head>.
        $headClose = strpos($content, '</head>');
        $headerPos = strpos($content, self::HEADER_SENTINEL);
        $this->assertNotFalse($headClose);
        $this->assertNotFalse($headerPos);
        $this->assertLessThan($headClose, $headerPos, 'tags_header harus muncul sebelum </head>.');

        // tags_body setelah <body> dan sebelum </body>.
        $bodyOpen = strpos($content, '<body');
        $bodyClose = strpos($content, '</body>');
        $bodyPos = strpos($content, self::BODY_SENTINEL);
        $this->assertNotFalse($bodyOpen);
        $this->assertNotFalse($bodyClose);
        $this->assertNotFalse($bodyPos);
        $this->assertGreaterThan($bodyOpen, $bodyPos, 'tags_body harus muncul setelah tag <body>.');
        $this->assertLessThan($bodyClose, $bodyPos, 'tags_body harus muncul sebelum </body>.');
    }

    public function test_tags_do_not_leak_into_shared_inertia_props(): void
    {
        $this->setTags(self::HEADER_SENTINEL, self::BODY_SENTINEL);

        $response = $this->get('/');
        $response->assertOk();

        $page = $this->normalize($response->viewData('page'));
        $this->assertIsArray($page);

        $props = $page['props'] ?? [];
        $this->assertIsArray($props);

        $websiteConfig = $this->normalize($props['websiteConfig'] ?? []);
        $this->assertIsArray($websiteConfig);
        $this->assertArrayNotHasKey('tags_header', $websiteConfig);
        $this->assertArrayNotHasKey('tags_body', $websiteConfig);

        $configsWebsite = $this->normalize($props['configs']['website'] ?? []);
        $this->assertIsArray($configsWebsite);
        $this->assertArrayNotHasKey('tags_header', $configsWebsite);
        $this->assertArrayNotHasKey('tags_body', $configsWebsite);

        $serializedProps = (string) json_encode($props);
        $this->assertStringNotContainsString('zz-header-sentinel', $serializedProps);
        $this->assertStringNotContainsString('zz-body-sentinel', $serializedProps);
    }

    public function test_for_component_excludes_admin_and_returns_db_tags_for_non_admin(): void
    {
        $this->setTags(self::HEADER_SENTINEL, self::BODY_SENTINEL);

        foreach (['admin', 'admin/Dashboard', '/admin/Dashboard', 'Admin/Dashboard', '/ADMIN/Settings'] as $component) {
            $tags = WebsiteTags::forComponent($component);
            $this->assertSame('', $tags['header'], "tags_header harus kosong untuk {$component}.");
            $this->assertSame('', $tags['body'], "tags_body harus kosong untuk {$component}.");
        }

        foreach (['guest/Landing', 'user/dashboard', 'auth/Login', '/guest/Landing', null] as $component) {
            $tags = WebsiteTags::forComponent($component);
            $this->assertSame(self::HEADER_SENTINEL, $tags['header']);
            $this->assertSame(self::BODY_SENTINEL, $tags['body']);
        }
    }

    private function setTags(string $header, string $body): void
    {
        DB::table('website_config')->updateOrInsert(['name' => 'tags_header'], ['value' => $header]);
        DB::table('website_config')->updateOrInsert(['name' => 'tags_body'], ['value' => $body]);
    }

    private function restoreSnapshot(): void
    {
        foreach ($this->snapshot as $name => $row) {
            if ($row === null) {
                DB::table('website_config')->where('name', $name)->delete();

                continue;
            }

            $exists = DB::table('website_config')->where('name', $name)->exists();

            if ($exists) {
                $update = $row;
                unset($update['id'], $update['name']);
                DB::table('website_config')->where('name', $name)->update($update);
            } else {
                DB::table('website_config')->insert($row);
            }
        }
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof \Illuminate\Support\Collection) {
            $value = $value->all();
        }

        if (is_object($value)) {
            $value = json_decode((string) json_encode($value), true) ?? (array) $value;
        }

        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalize($item);
            }

            return $normalized;
        }

        return $value;
    }
}
