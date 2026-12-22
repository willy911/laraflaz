<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\InfoController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\SafeHtml;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Uji sanitasi HTML stored-XSS (T13): SafeHtml allowlist, sanitasi
 * InfoController sebelum simpan, dan sanitasi shared props Inertia
 * (websiteConfig HTML + websiteNews + info_popup).
 *
 * Test DB hanya berjalan pada DB_DATABASE=fp_test_dev. Data website_config
 * yang disentuh di-snapshot lalu dipulihkan persis; baris info disposable
 * memakai penanda unik dan dihapus di finally.
 */
class StoredXssHtmlSanitizationTest extends TestCase
{
    private const DRY_TEST_CONTENT = '<p>Pengumuman <strong>penting</strong></p><script>alert(1)</script><img src=x onerror=alert(1)>';

    public function test_sanitize_removes_script_and_preserves_safe_markup(): void
    {
        $input = '<p>Halo <strong>dunia</strong> <em>miring</em> '
            .'<a href="https://example.com/page?a=1" title="Contoh">link</a></p>'
            .'<script>alert(1)</script>';

        $output = SafeHtml::sanitize($input);
        $lower = strtolower($output);

        $this->assertStringNotContainsString('<script', $lower);
        $this->assertStringNotContainsString('alert(1)', $output);
        $this->assertStringContainsString('<p>Halo <strong>dunia</strong> <em>miring</em>', $output);
        $this->assertStringContainsString('href="https://example.com/page?a=1"', $output);
        $this->assertStringContainsString('title="Contoh"', $output);
        $this->assertStringNotContainsString('onclick', $lower);
    }

    public function test_sanitize_strips_event_handlers_and_dangerous_attributes(): void
    {
        $input = '<img src=x onerror=alert(1)>'
            .'<p onclick="alert(2)" style="color:red" class="x" id="y">aman</p>';

        $output = SafeHtml::sanitize($input);

        $this->assertSame('<p>aman</p>', $output);
        $this->assertStringNotContainsString('onerror', $output);
        $this->assertStringNotContainsString('onclick', $output);
        $this->assertStringNotContainsString('style=', $output);
        $this->assertStringNotContainsString('class=', $output);
    }

    public function test_sanitize_rejects_unsafe_href_and_keeps_allowed_href(): void
    {
        $input = '<a href="javascript:alert(1)">js</a>'
            .'<a href="  JaVa&#x09;ScRiPt:alert(2)">obf</a>'
            .'<a href="data:text/html,<script>alert(3)</script>">data</a>'
            .'<a href="vbscript:msgbox(1)">vb</a>'
            .'<a href="//evil.example/x">proto</a>'
            .'<a href="/relative/path">rel</a>'
            .'<a href="#anchor">anchor</a>'
            .'<a href="mailto:cs@example.com">mail</a>'
            .'<a href="tel:+62812">tel</a>'
            .'<a href="https://example.com/safe">ok</a>';

        $output = SafeHtml::sanitize($input);

        $this->assertStringNotContainsStringIgnoringCase('javascript:', $output);
        $this->assertStringNotContainsStringIgnoringCase('data:', $output);
        $this->assertStringNotContainsStringIgnoringCase('vbscript:', $output);
        $this->assertStringNotContainsString('//evil.example', $output);

        $this->assertStringContainsString('href="/relative/path"', $output);
        $this->assertStringContainsString('href="#anchor"', $output);
        $this->assertStringContainsString('href="mailto:cs@example.com"', $output);
        $this->assertStringContainsString('href="tel:+62812"', $output);
        $this->assertStringContainsString('href="https://example.com/safe"', $output);

        $this->assertNull(SafeHtml::sanitizeHref('javascript:alert(1)'));
        $this->assertNull(SafeHtml::sanitizeHref("java\tscript:alert(1)"));
        $this->assertNull(SafeHtml::sanitizeHref('data:text/html,<b>x</b>'));
        $this->assertNull(SafeHtml::sanitizeHref('//evil.example'));
        $this->assertSame('/ok', SafeHtml::sanitizeHref('/ok'));
    }

    public function test_sanitize_drops_dangerous_containers_and_unwraps_unknown_tags(): void
    {
        $input = '<iframe src="https://evil.example">rahasia</iframe>'
            .'<object data="x">obj</object>'
            .'<embed src="x">'
            .'<svg onload=alert(1)><circle/></svg>'
            .'<math><mtext>mt</mtext></math>'
            .'<template><b>tpl</b></template>'
            .'<noscript><p>ns</p></noscript>'
            .'<style>body{display:none}</style>'
            .'<form><input value="x"><button>go</button></form>'
            .'<custom-tag><p>isi <em>tetap</em></p></custom-tag>';

        $output = SafeHtml::sanitize($input);

        foreach (['<iframe', '<object', '<embed', '<svg', '<math', '<template', '<noscript', '<style', '<form', '<input', '<button'] as $needle) {
            $this->assertStringNotContainsString($needle, strtolower($output));
        }

        $this->assertStringNotContainsString('rahasia', $output);
        $this->assertStringNotContainsString('obj', $output);
        $this->assertStringNotContainsString('tpl', $output);
        $this->assertStringContainsString('<p>isi <em>tetap</em></p>', $output);
    }

    public function test_sanitize_handles_null_empty_and_utf8(): void
    {
        $this->assertSame('', SafeHtml::sanitize(null));
        $this->assertSame('', SafeHtml::sanitize(''));
        $this->assertSame('', SafeHtml::sanitize('   '));

        $output = SafeHtml::sanitize('<p>Harga 🔥 Rp10.000 — café &amp; kopi</p>');
        $this->assertSame('<p>Harga 🔥 Rp10.000 — café &amp; kopi</p>', $output);
    }

    public function test_info_controller_validates_and_sanitizes_content(): void
    {
        $controller = new InfoController;

        $request = Request::create('/admin/info', 'POST', [
            'category' => 'info',
            'content' => self::DRY_TEST_CONTENT,
            'is_popup' => '1',
        ]);

        $method = new ReflectionMethod(InfoController::class, 'validateInfo');
        $method->setAccessible(true);

        /** @var array<string, mixed> $validated */
        $validated = $method->invoke($controller, $request);

        $this->assertSame(1, $validated['is_popup']);
        $this->assertStringNotContainsString('<script', strtolower((string) $validated['content']));
        $this->assertStringNotContainsString('onerror', (string) $validated['content']);
        $this->assertStringContainsString('<p>Pengumuman <strong>penting</strong></p>', (string) $validated['content']);
    }

    public function test_shared_website_config_html_is_sanitized(): void
    {
        $this->requireTestDb(['website_config']);

        $keys = ['order_info', 'deposit_info', 'register_tos'];
        $snapshot = [];

        foreach ($keys as $key) {
            $row = DB::table('website_config')->where('name', $key)->orderBy('id')->first(['id', 'value']);
            $snapshot[$key] = $row === null
                ? null
                : ['id' => (int) $row->id, 'value' => $row->value === null ? null : (string) $row->value];
        }

        try {
            $this->putWebsiteConfig('order_info', '<p>Info <strong>aman</strong></p><script>alert(1)</script><img src=x onerror=alert(2)>');
            $this->putWebsiteConfig('deposit_info', '<p>Deposit</p><iframe src="https://evil.example"></iframe>');
            $this->putWebsiteConfig('register_tos', '<p>ToS <a href="javascript:alert(1)">klik</a></p>');

            $request = Request::create('/login', 'GET');
            $request->setLaravelSession(app('session')->driver());
            $request->setUserResolver(static fn () => null);

            $shared = (new HandleInertiaRequests)->share($request);
            $config = $shared['websiteConfig'] ?? [];

            $this->assertStringContainsString('<p>Info <strong>aman</strong></p>', (string) ($config['order_info'] ?? ''));
            $this->assertStringNotContainsString('<script', strtolower((string) ($config['order_info'] ?? '')));
            $this->assertStringNotContainsString('onerror', (string) ($config['order_info'] ?? ''));

            $this->assertStringContainsString('<p>Deposit</p>', (string) ($config['deposit_info'] ?? ''));
            $this->assertStringNotContainsString('<iframe', strtolower((string) ($config['deposit_info'] ?? '')));

            $this->assertStringContainsString('<p>ToS <a>klik</a></p>', (string) ($config['register_tos'] ?? ''));
            $this->assertStringNotContainsStringIgnoringCase('javascript:', (string) ($config['register_tos'] ?? ''));

            $this->assertSame($config, $shared['configs']['website'] ?? []);
        } finally {
            foreach ($keys as $key) {
                $saved = $snapshot[$key] ?? null;

                if ($saved === null) {
                    DB::table('website_config')->where('name', $key)->delete();

                    continue;
                }

                $updated = DB::table('website_config')->where('name', $key)->update(['value' => $saved['value']]);

                if ($updated === 0 && ! DB::table('website_config')->where('name', $key)->exists()) {
                    DB::table('website_config')->insert([
                        'id' => $saved['id'],
                        'name' => $key,
                        'value' => $saved['value'],
                    ]);
                }
            }
        }
    }

    public function test_shared_website_news_and_info_popup_are_sanitized(): void
    {
        $this->requireTestDb(['info']);

        $marker = 'zz-xss-'.bin2hex(random_bytes(6));
        $malicious = '<p>Info <strong>baru</strong></p><script>alert("'.$marker.'")</script>'
            .'<img src=x onerror=alert(1)><a href="javascript:alert(2)">klik</a>';

        $id = DB::table('info')->insertGetId([
            'category' => 'info',
            'content' => $malicious,
            'is_popup' => 1,
            'created_at' => now()->format('Y-m-d H:i:s'),
            'updated_at' => now()->format('Y-m-d H:i:s'),
        ]);

        $middleware = new class extends HandleInertiaRequests
        {
            /** @return array<int, array<string, mixed>> */
            public function exposeWebsiteNews(): array
            {
                return $this->websiteNews();
            }

            /** @return array<int, array<string, mixed>> */
            public function exposeInfoPopup(Request $request): array
            {
                return $this->infoPopup($request);
            }
        };

        try {
            Cache::forget('website_news');

            $news = $middleware->exposeWebsiteNews();
            $newsRow = $this->findRowById($news, $id);

            $this->assertNotNull($newsRow, 'Disposable info row must appear in websiteNews.');
            $this->assertSafeContent((string) $newsRow['content']);

            $request = Request::create('/dashboard', 'GET');
            $request->setUserResolver(static fn (?string $guard = null) => $guard === 'web'
                ? (object) ['id' => 1]
                : null);

            $popup = $middleware->exposeInfoPopup($request);
            $popupRow = $this->findRowById($popup, $id);

            $this->assertNotNull($popupRow, 'Disposable info row must appear in info_popup.');
            $this->assertSafeContent((string) $popupRow['content']);
            $this->assertSame('info', $popupRow['category']);
        } finally {
            DB::table('info')->where('id', $id)->delete();
            Cache::forget('website_news');
        }
    }

    private function requireTestDb(array $tables): void
    {
        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Stored XSS DB test requires DB_DATABASE=fp_test_dev.');
        }

        try {
            $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        } catch (\Throwable) {
            $this->markTestSkipped('Stored XSS DB test requires a reachable fp_test_dev database.');
        }

        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped("Stored XSS DB test requires the fp_test_dev {$table} table.");
            }
        }
    }

    private function putWebsiteConfig(string $name, string $value): void
    {
        $exists = DB::table('website_config')->where('name', $name)->exists();

        if ($exists) {
            DB::table('website_config')->where('name', $name)->update(['value' => $value]);
        } else {
            DB::table('website_config')->insert(['name' => $name, 'value' => $value]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function findRowById(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                return $row;
            }
        }

        return null;
    }

    private function assertSafeContent(string $content): void
    {
        $this->assertStringContainsString('<p>Info <strong>baru</strong></p>', $content);
        $this->assertStringNotContainsString('<script', strtolower($content));
        $this->assertStringNotContainsString('onerror', $content);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $content);
        $this->assertStringContainsString('<a>klik</a>', $content);
    }
}
