<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji shared props aditif v2 ala wuzzuser di HandleInertiaRequests:
 * configs.website, cdnURL, theme, locales, websiteNews,
 * websiteSitemaps, summary (guest.landing), unreadTicketsCount,
 * unreadTicketsCountAdmin — di samping key lama clone CI
 * (name, auth, flash, websiteConfig, info_popup, unread_ticket,
 * more_pages) yang harus tetap ada dengan tipe yang sama.
 *
 * Test ini READ-ONLY: tidak membuat/mengubah/menghapus baris apa pun.
 * User/admin diambil dari baris yang sudah ada (bila tidak ada, test
 * dilewati), hanya untuk actingAs.
 */
class SharedPropsV2Test extends TestCase
{
    public function test_guest_receives_shared_props_v2(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('guest/Landing')
                // Key lama tetap ada (tidak berubah nilai/tipenya).
                ->whereType('name', 'string')
                ->whereType('auth', 'array')
                ->whereType('flash', 'array')
                ->whereType('websiteConfig', 'array')
                ->whereType('info_popup', 'array')
                ->where('info_popup', [])
                ->whereType('unread_ticket', 'integer')
                ->where('unread_ticket', 0)
                ->whereType('more_pages', 'array')
                // Key tambahan v2 ala wuzzuser.
                ->whereType('configs', 'array')
                ->where('configs', fn ($configs) => $this->assertConfigsStructure($configs))
                ->whereType('cdnURL', 'string')
                ->where('cdnURL', fn ($cdnUrl) => is_string($cdnUrl) && $cdnUrl !== '')
                ->whereType('theme', 'array')
                ->where('theme', fn ($theme) => $this->assertThemeStructure($theme))
                ->whereType('locales', 'array')
                ->where('locales', fn ($locales) => $this->assertRowsStructure($locales))
                ->whereType('websiteNews', 'array')
                ->where('websiteNews', fn ($news) => $this->assertWebsiteNewsStructure($news))
                ->whereType('websiteSitemaps', 'array')
                ->where('websiteSitemaps', fn ($sitemaps) => $this->assertWebsiteSitemapsStructure($sitemaps))
                ->whereType('summary', 'array')
                ->where('summary', fn ($summary) => $this->assertSummaryStructure($summary))
                ->missing('unreadTicketsCount')
                ->missing('unreadTicketsCountAdmin')
                ->missing('responseTime')
                ->etc());
    }

    public function test_logged_in_user_receives_unread_tickets_count(): void
    {
        $user = User::query()->orderBy('id')->first();

        if (! $user) {
            $this->markTestSkipped('Tidak ada baris user di database untuk actingAs read-only.');
        }

        $this->actingAs($user, 'web');

        $this->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('user/dashboard')
                ->whereType('unreadTicketsCount', 'integer')
                ->where('unreadTicketsCount', fn ($count) => is_int($count) && $count >= 0)
                ->missing('unreadTicketsCountAdmin')
                ->missing('summary')
                ->whereType('configs', 'array')
                ->whereType('theme', 'array')
                ->whereType('locales', 'array')
                ->whereType('websiteNews', 'array')
                ->whereType('websiteSitemaps', 'array')
                ->etc());
    }

    public function test_admin_receives_unread_tickets_count_admin(): void
    {
        $admin = Admin::query()->orderBy('id')->first();

        if (! $admin) {
            $this->markTestSkipped('Tidak ada baris admin di database untuk actingAs read-only.');
        }

        $this->actingAs($admin, 'admin');

        $this->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Dashboard')
                ->whereType('unreadTicketsCountAdmin', 'integer')
                ->where('unreadTicketsCountAdmin', fn ($count) => is_int($count) && $count >= 0)
                ->missing('unreadTicketsCount')
                ->missing('summary')
                ->whereType('configs', 'array')
                ->whereType('theme', 'array')
                ->whereType('locales', 'array')
                ->whereType('websiteNews', 'array')
                ->whereType('websiteSitemaps', 'array')
                ->etc());
    }

    /**
     * configs ala wuzzuser, dipetakan ke Flazpedia: seluruh pluck flat
     * website_config di bawah grup 'website'.
     */
    private function assertConfigsStructure(mixed $configs): bool
    {
        $configs = $configs instanceof Collection ? $configs->all() : $configs;

        $this->assertIsArray($configs);
        $this->assertArrayHasKey('website', $configs);

        $website = $configs['website'] instanceof Collection
            ? $configs['website']->all()
            : $configs['website'];
        $this->assertIsArray($website);

        return true;
    }

    /**
     * theme ala wuzzuser dengan primary brand Flazpedia
     * hsl(258 92% 31%) dari #2f0997; sisanya netral sama persis.
     */
    private function assertThemeStructure(mixed $theme): bool
    {
        $theme = $theme instanceof Collection ? $theme->all() : $theme;

        $this->assertIsArray($theme);
        $this->assertArrayHasKey('light', $theme);
        $this->assertArrayHasKey('dark', $theme);

        $this->assertSame('hsl(258 92% 31%)', $theme['light']['primary'] ?? null);
        $this->assertSame('oklch(0.97 0 0)', $theme['light']['accent'] ?? null);
        $this->assertSame('oklch(1 0 0)', $theme['light']['background'] ?? null);
        $this->assertSame('oklch(0.145 0 0)', $theme['light']['foreground'] ?? null);

        $this->assertSame('hsl(258 92% 31%)', $theme['dark']['primary'] ?? null);
        $this->assertSame('oklch(0.269 0 0)', $theme['dark']['accent'] ?? null);
        $this->assertSame('oklch(0.145 0 0)', $theme['dark']['background'] ?? null);
        $this->assertSame('oklch(0.985 0 0)', $theme['dark']['foreground'] ?? null);

        return true;
    }

    /**
     * Baris locales/daftar generik: array berisi baris array.
     * (Kosong adalah bentuk sah bila tabel locale tidak ada.)
     */
    private function assertRowsStructure(mixed $rows): bool
    {
        $rows = $rows instanceof Collection ? $rows->all() : $rows;

        $this->assertIsArray($rows);

        foreach ($rows as $row) {
            $this->assertIsArray($row);
        }

        return true;
    }

    /**
     * websiteNews: maksimal 5 info terbaru (id DESC) dengan field
     * id/category/content/created_at, meniru select info kita.
     */
    private function assertWebsiteNewsStructure(mixed $news): bool
    {
        $rows = $news instanceof Collection ? $news->all() : $news;

        $this->assertIsArray($rows);
        $this->assertLessThanOrEqual(5, count($rows));

        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $this->assertArrayHasKey('id', $row);
            $this->assertArrayHasKey('category', $row);
            $this->assertArrayHasKey('content', $row);
            $this->assertArrayHasKey('created_at', $row);
        }

        $ids = array_map(static fn ($row) => $row['id'] ?? null, $rows);
        $sorted = $ids;
        rsort($sorted);

        $this->assertSame($sorted, $ids, 'websiteNews harus terurut id DESC.');

        return true;
    }

    /**
     * websiteSitemaps: more_pages() yang sama — baris id/title/slug.
     */
    private function assertWebsiteSitemapsStructure(mixed $sitemaps): bool
    {
        $rows = $sitemaps instanceof Collection ? $sitemaps->all() : $sitemaps;

        $this->assertIsArray($rows);

        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $this->assertArrayHasKey('id', $row);
            $this->assertArrayHasKey('title', $row);
            $this->assertArrayHasKey('slug', $row);
        }

        return true;
    }

    /**
     * summary (guest.landing saja): {users, orders, services} int >= 0.
     */
    private function assertSummaryStructure(mixed $summary): bool
    {
        $summary = $summary instanceof Collection ? $summary->all() : $summary;

        $this->assertIsArray($summary);
        $this->assertArrayHasKey('users', $summary);
        $this->assertArrayHasKey('orders', $summary);
        $this->assertArrayHasKey('services', $summary);
        $this->assertIsInt($summary['users']);
        $this->assertIsInt($summary['orders']);
        $this->assertIsInt($summary['services']);
        $this->assertGreaterThanOrEqual(0, $summary['users']);
        $this->assertGreaterThanOrEqual(0, $summary['orders']);
        $this->assertGreaterThanOrEqual(0, $summary['services']);

        return true;
    }
}
