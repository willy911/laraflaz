<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji kontrak jumlah baris per halaman daftar admin layanan
 * (`GET /admin/service`): prop top-level `rowsOptions`, `filters.rows`,
 * serta `services.per_page` mengikuti whitelist [10, 15, 25, 50, 100]
 * dengan default 15, dan query `rows` valid terbawa di link pagination.
 *
 * WAJIB DB_DATABASE=fp_test_dev — test SKIP bila bukan, dan MENGASSERT
 * database terpilih. Test ini read-only: memakai admin yang sudah ada
 * dan hanya mengirim pencarian yang tidak match data nyata.
 */
class AdminServiceRowsTest extends TestCase
{
    private const ROWS_OPTIONS = [10, 15, 25, 50, 100];

    private const NO_MATCH_SEARCH = 'ZZ ROWS TEST NO MATCH 9f3a7c5e';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('AdminServiceRowsTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_rows_options_prop_contains_whitelist(): void
    {
        $admin = $this->requireAdmin();

        $response = $this->indexRequest($admin);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('rowsOptions', self::ROWS_OPTIONS));
    }

    public function test_default_rows_is_15(): void
    {
        $admin = $this->requireAdmin();

        $response = $this->indexRequest($admin);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('filters.rows', '15')
            ->where('services.per_page', 15));
    }

    public function test_rows_whitelist_controls_per_page_and_filters_rows(): void
    {
        $admin = $this->requireAdmin();

        foreach ([10, 15, 25, 50, 100] as $rows) {
            $response = $this->indexRequest($admin, ['rows' => (string) $rows]);
            $response->assertOk();
            $response->assertInertia(fn (Assert $page) => $page
                ->component('admin/services/Index')
                ->where('filters.rows', (string) $rows)
                ->where('services.per_page', $rows)
                ->where('rowsOptions', self::ROWS_OPTIONS));
        }
    }

    public function test_invalid_rows_falls_back_to_default_15(): void
    {
        $admin = $this->requireAdmin();

        foreach (['999', '0', '-5', 'abc', '25; DROP TABLE service', ''] as $invalidRows) {
            $response = $this->indexRequest($admin, ['rows' => $invalidRows]);
            $response->assertOk();
            $response->assertInertia(fn (Assert $page) => $page
                ->component('admin/services/Index')
                ->where('filters.rows', '15')
                ->where('services.per_page', 15)
                ->where('rowsOptions', self::ROWS_OPTIONS));
        }
    }

    public function test_pagination_links_preserve_valid_rows_query(): void
    {
        $admin = $this->requireAdmin();

        $response = $this->indexRequest($admin, [
            'search' => self::NO_MATCH_SEARCH,
            'rows' => '10',
        ]);
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('admin/services/Index')
            ->where('filters.rows', '10')
            ->where('services.per_page', 10)
            ->where('services.links', function ($links): bool {
                $rows = $links instanceof Collection ? $links->all() : (array) $links;
                $checked = 0;

                foreach ($rows as $link) {
                    $url = (string) ($link['url'] ?? '');

                    if ($url === '') {
                        continue;
                    }

                    $query = [];
                    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                    if (($query['rows'] ?? null) !== '10'
                        || ($query['search'] ?? null) !== self::NO_MATCH_SEARCH) {
                        return false;
                    }

                    $checked++;
                }

                return $checked > 0;
            }));
    }

    private function indexRequest(Admin $admin, array $query = []): TestResponse
    {
        $qs = http_build_query($query);

        return $this->actingAs($admin, 'admin')
            ->get('/admin/service'.($qs !== '' ? '?'.$qs : ''));
    }

    private function requireAdmin(): Admin
    {
        $admin = Admin::query()->first();

        if ($admin === null) {
            $this->markTestSkipped('AdminServiceRowsTest needs at least one existing admin row.');
        }

        return $admin;
    }
}
