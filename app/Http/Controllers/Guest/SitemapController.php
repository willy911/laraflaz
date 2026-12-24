<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Throwable;

/**
 * Sitemap XML publik (`GET /sitemap.xml`).
 *
 * Hanya memuat URL yang benar-benar 200 tanpa login: landing, price-list,
 * dokumentasi API, dan halaman statis `/page/{slug}` dari tabel `page`.
 * Area user/admin dan alias `/page/price-list` sengaja tidak dimasukkan.
 */
class SitemapController extends Controller
{
    private const SLUG_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /** Slug yang sudah punya URL kanonik sendiri; jangan diduplikasi lewat /page/{slug}. */
    private const ALIAS_SLUGS = ['price-list'];

    public function __invoke(): Response
    {
        $urls = [];
        $seen = [];

        $add = function (string $loc, string $changefreq, string $priority, ?string $lastmod = null) use (&$urls, &$seen): void {
            if ($loc === '' || isset($seen[$loc])) {
                return;
            }

            $seen[$loc] = true;

            $urls[] = [
                'loc' => $loc,
                'lastmod' => $lastmod,
                'changefreq' => $changefreq,
                'priority' => $priority,
            ];
        };

        $add(route('guest.landing'), 'daily', '1.0');
        $add(route('guest.price-list'), 'daily', '0.9', $this->priceListLastmod());
        $add(route('api.documentation'), 'weekly', '0.5');

        foreach ($this->publicPages() as $page) {
            $add(
                route('guest.page', ['slug' => $page->slug]),
                'weekly',
                '0.6',
                $this->formatLastmod($page->updated_at ?? null)
            );
        }

        $xml = view('sitemap', ['urls' => $urls])->render();

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    /**
     * @return iterable<int, Page>
     */
    private function publicPages(): iterable
    {
        $pages = Page::query()
            ->select(['slug', 'updated_at'])
            ->orderBy('id')
            ->get();

        foreach ($pages as $page) {
            $slug = $page->slug;

            if (! is_string($slug) || $slug === '' || ! preg_match(self::SLUG_PATTERN, $slug)) {
                continue;
            }

            if (in_array(strtolower($slug), self::ALIAS_SLUGS, true)) {
                continue;
            }

            yield $page;
        }
    }

    private function priceListLastmod(): ?string
    {
        try {
            $updatedAt = Service::query()->where('status', 1)->max('updated_at');
        } catch (Throwable) {
            return null;
        }

        return $this->formatLastmod($updatedAt);
    }

    private function formatLastmod(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toAtomString();
        } catch (Throwable) {
            return null;
        }
    }
}
