<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji shared props hasil clone CI di HandleInertiaRequests:
 * info_popup, unread_ticket, more_pages.
 *
 * Test ini READ-ONLY dan aman di database mana pun: tidak membuat,
 * mengubah, atau menghapus baris apa pun. User diambil dari baris
 * yang sudah ada (bila tidak ada, test dilewati), hanya untuk
 * actingAs menuju GET /dashboard.
 */
class SharedPropsCloneTest extends TestCase
{
    public function test_guest_receives_shared_clone_props_with_empty_info_popup(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('guest/Landing')
                ->whereType('info_popup', 'array')
                ->where('info_popup', [])
                ->whereType('unread_ticket', 'integer')
                ->where('unread_ticket', 0)
                ->whereType('more_pages', 'array')
                ->where('more_pages', fn ($pages) => $this->assertMorePagesStructure($pages))
                ->etc());
    }

    public function test_logged_in_user_receives_shared_clone_props(): void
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
                ->whereType('info_popup', 'array')
                ->where('info_popup', fn ($infoPopup) => $this->assertInfoPopupStructure($infoPopup))
                ->whereType('unread_ticket', 'integer')
                ->where('unread_ticket', fn ($unreadTicket) => is_int($unreadTicket) && $unreadTicket >= 0)
                ->whereType('more_pages', 'array')
                ->where('more_pages', fn ($pages) => $this->assertMorePagesStructure($pages))
                ->etc());
    }

    /**
     * Setiap baris info_popup (bila tabel info berisi popup) hanya
     * memuat field CI yang dibagikan, maksimal 5 baris (limit CI),
     * terurut id menurun.
     */
    private function assertInfoPopupStructure(mixed $infoPopup): bool
    {
        $this->assertInstanceOf(Collection::class, $infoPopup);
        $this->assertLessThanOrEqual(5, $infoPopup->count());

        foreach ($infoPopup as $row) {
            $this->assertIsArray($row);
            $this->assertArrayHasKey('id', $row);
            $this->assertArrayHasKey('category', $row);
            $this->assertArrayHasKey('content', $row);
            $this->assertArrayHasKey('created_at', $row);
        }

        $ids = $infoPopup->pluck('id')->all();
        $sorted = $ids;
        rsort($sorted);

        $this->assertSame($sorted, $ids, 'info_popup harus terurut id DESC seperti CI.');

        return true;
    }

    /**
     * Setiap baris more_pages (bila tabel page berisi halaman)
     * memuat title dan slug yang dipakai footer/sitemap CI.
     */
    private function assertMorePagesStructure(mixed $pages): bool
    {
        $this->assertInstanceOf(Collection::class, $pages);

        foreach ($pages as $row) {
            $this->assertIsArray($row);
            $this->assertArrayHasKey('id', $row);
            $this->assertArrayHasKey('title', $row);
            $this->assertArrayHasKey('slug', $row);
        }

        return true;
    }
}
