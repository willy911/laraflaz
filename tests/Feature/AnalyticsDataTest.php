<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Uji endpoint publik `GET /analytics-data` (Monitor Layanan).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — test tidak memakai
 * RefreshDatabase/migrasi karena tabel legacy sudah tersedia di DB uji.
 */
class AnalyticsDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Analytics data tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_analytics_data_returns_200_and_renders_monitor_layanan(): void
    {
        $response = $this->get('/analytics-data');

        $response->assertOk();
        $response->assertSee('Monitor Layanan');
        $response->assertViewHas('windowDays', 14);
        $response->assertViewHas('dataFast');
        $response->assertViewHas('dataSlow');
        $response->assertViewHas('dataNew');
    }
}
