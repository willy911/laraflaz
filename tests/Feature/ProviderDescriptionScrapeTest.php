<?php

namespace Tests\Feature;

use App\Models\ApiService;
use App\Services\Fetch\ProviderDescriptionFetcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Uji integrasi bulk scrape deskripsi provider ke ProviderDescriptionFetcher.
 *
 * WAJIB DB_DATABASE=fp_test_dev — setUp menolak jalan di database lain.
 * Semua HTTP provider di-fake (Http::fake); hanya baris website_config
 * name 'provider_description_scrape' yang disentuh (dibersihkan di setUp +
 * tearDown).
 */
class ProviderDescriptionScrapeTest extends TestCase
{
    private const CONFIG_NAME = 'provider_description_scrape';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Provider description scrape tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupScrapeConfig();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupScrapeConfig();
            config()->set('flazpedia.provider_description_scrape', []);
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_json_inline_scrape_fills_missing_descriptions_with_single_request(): void
    {
        $this->setScrapeConfig([
            '987654' => [
                'enabled' => true,
                'url' => 'https://zz-scrape.example.test/services',
                'mode' => 'json',
                'data_key' => 'SERVICES_DATA',
            ],
        ]);

        $body = '<script>window.SERVICES_DATA = ['
            .'{"id":"501","description":"Halo <b>501</b>"},'
            .'{"id":"502","description":"Kedua<br>Baris"}'
            .'];</script>';

        Http::fake([
            'https://zz-scrape.example.test/services' => Http::response($body, 200, ['Content-Type' => 'text/html']),
        ]);

        $config = new ApiService([
            'api_id' => 987654,
            'end_point' => 'https://zz-scrape.example.test/api/v2',
        ]);

        $mapped = [
            ['service_id' => '501', 'description' => '-'],
            ['service_id' => '502', 'description' => null],
            ['service_id' => '503', 'description' => 'Tetap'],
        ];

        $filled = $this->fetcher()->fillMissingDescriptions($config, $mapped);

        $this->assertSame(2, $filled);
        $this->assertSame('Halo 501', $mapped[0]['description']);
        $this->assertSame("Kedua\nBaris", $mapped[1]['description']);
        $this->assertSame('Tetap', $mapped[2]['description']);

        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://zz-scrape.example.test/services'
                && $request->method() === 'GET'
                && str_contains(implode(',', (array) $request->header('Accept')), 'text/html')
                && $request->hasHeader('User-Agent');
        });
        Http::assertNotSent(function ($request): bool {
            return str_contains($request->url(), '/services/get-service-description/');
        });
    }

    public function test_html_pattern_scrape_fills_descriptions_from_services_page(): void
    {
        $this->setScrapeConfig([
            '987655' => [
                'enabled' => true,
                'url' => 'https://zz-html.example.test/services',
                'mode' => 'html',
                'description_pattern' => '<span id="serviceDesc{id}" class="d-none">{desc}</span>',
            ],
        ]);

        $body = '<span id="serviceDesc601" class="d-none">Halo<br /> Dunia</span>';

        Http::fake([
            'https://zz-html.example.test/services' => Http::response($body, 200, ['Content-Type' => 'text/html']),
        ]);

        $config = new ApiService([
            'api_id' => 987655,
            'end_point' => 'https://zz-html.example.test/api/v2',
        ]);

        $mapped = [
            ['service_id' => '601', 'description' => '-'],
        ];

        $filled = $this->fetcher()->fillMissingDescriptions($config, $mapped);

        $this->assertSame(1, $filled);
        $this->assertSame("Halo\nDunia", $mapped[0]['description']);

        Http::assertSentCount(1);
        Http::assertNotSent(function ($request): bool {
            return str_contains($request->url(), '/services/get-service-description/');
        });
    }

    public function test_default_services_url_built_from_endpoint_with_config_file_map(): void
    {
        config()->set('flazpedia.provider_description_scrape', [
            '987656' => [
                'enabled' => true,
                'data_key' => 'SERVICES_DATA',
            ],
        ]);

        $body = '<script>window.SERVICES_DATA = [{"id":"801","description":"Default 801"}];</script>';

        Http::fake([
            'https://zz-default.example.test/services' => Http::response($body, 200, ['Content-Type' => 'text/html']),
        ]);

        $config = new ApiService([
            'api_id' => 987656,
            'end_point' => 'https://zz-default.example.test/api/v2',
        ]);

        $mapped = [
            ['service_id' => '801', 'description' => '-'],
        ];

        $filled = $this->fetcher()->fillMissingDescriptions($config, $mapped);

        $this->assertSame(1, $filled);
        $this->assertSame('Default 801', $mapped[0]['description']);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://zz-default.example.test/services'
                && $request->method() === 'GET';
        });
        Http::assertSentCount(1);

        config()->set('flazpedia.provider_description_scrape', []);
    }

    public function test_unsafe_scrape_url_is_rejected_without_http_or_per_id_fallback(): void
    {
        $this->setScrapeConfig([
            '987657' => [
                'enabled' => true,
                'url' => 'http://127.0.0.1/services',
                'mode' => 'json',
                'data_key' => 'SERVICES_DATA',
            ],
        ]);

        Http::fake();

        $config = new ApiService([
            'api_id' => 987657,
            'end_point' => 'https://zz-unsafe.example.test/api/v2',
        ]);

        $mapped = [
            ['service_id' => '901', 'description' => '-'],
            ['service_id' => '902', 'description' => null],
            ['service_id' => '903', 'description' => 'Tetap'],
        ];

        $filled = $this->fetcher()->fillMissingDescriptions($config, $mapped);

        $this->assertSame(0, $filled);
        $this->assertSame('-', $mapped[0]['description']);
        $this->assertNull($mapped[1]['description']);
        $this->assertSame('Tetap', $mapped[2]['description']);

        Http::assertNothingSent();
    }

    public function test_disabled_scrape_config_falls_back_to_per_id_description_endpoint(): void
    {
        $this->setScrapeConfig([
            '987658' => [
                'enabled' => false,
                'url' => 'https://zz-off.example.test/services',
                'mode' => 'json',
                'data_key' => 'SERVICES_DATA',
            ],
        ]);

        Http::fake(function ($request) {
            if ($request->url() === 'https://zz-off.example.test/services') {
                return Http::response(
                    '<script>window.SERVICES_DATA = [{"id":"701","description":"Scrape tidak boleh dipakai"}];</script>',
                    200
                );
            }

            if ($request->url() === 'https://zz-off.example.test/services/get-service-description/701') {
                return Http::response(['description' => 'Fallback 701'], 200);
            }

            return Http::response([], 404);
        });

        $config = new ApiService([
            'api_id' => 987658,
            'end_point' => 'https://zz-off.example.test/api/v2',
        ]);

        $mapped = [
            ['service_id' => '701', 'description' => '-'],
        ];

        $filled = $this->fetcher()->fillMissingDescriptions($config, $mapped);

        $this->assertSame(1, $filled);
        $this->assertSame('Fallback 701', $mapped[0]['description']);

        Http::assertNotSent(function ($request): bool {
            return $request->url() === 'https://zz-off.example.test/services';
        });
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://zz-off.example.test/services/get-service-description/701'
                && $request->method() === 'GET';
        });
    }

    private function fetcher(): ProviderDescriptionFetcher
    {
        return app(ProviderDescriptionFetcher::class);
    }

    /**
     * @param  array<int|string, mixed>  $map
     */
    private function setScrapeConfig(array $map): void
    {
        DB::table('website_config')->updateOrInsert(
            ['name' => self::CONFIG_NAME],
            ['value' => json_encode($map)]
        );
    }

    private function cleanupScrapeConfig(): void
    {
        DB::table('website_config')->where('name', self::CONFIG_NAME)->delete();
    }
}
