<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LegacyApiExtraController;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Kontrak props halaman dokumentasi API (guest/ApiDocumentation):
 * kedua URL API tersedia agar halaman bisa berpindah tab V1/V2 tanpa
 * reload, sementara `apiUrl` tetap mengikuti versi route yang diminta.
 */
class ApiDocsPagePropsTest extends TestCase
{
    public function test_documentation_page_exposes_both_api_urls_with_v1_default(): void
    {
        [$component, $props] = $this->inertiaCall('documentation');

        $this->assertSame('guest/ApiDocumentation', $component);
        $this->assertSame('v1', $props['version'] ?? null);
        $this->assertSame(url('/api'), $props['apiUrl'] ?? null);
        $this->assertSame(url('/api'), $props['apiUrlV1'] ?? null);
        $this->assertSame(url('/api/v2'), $props['apiUrlV2'] ?? null);
    }

    public function test_documentation_v2_page_exposes_both_api_urls_with_v2_default(): void
    {
        [$component, $props] = $this->inertiaCall('documentationv2');

        $this->assertSame('guest/ApiDocumentation', $component);
        $this->assertSame('v2', $props['version'] ?? null);
        $this->assertSame(url('/api/v2'), $props['apiUrl'] ?? null);
        $this->assertSame(url('/api'), $props['apiUrlV1'] ?? null);
        $this->assertSame(url('/api/v2'), $props['apiUrlV2'] ?? null);
    }

    /**
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    private function inertiaCall(string $method): array
    {
        $request = Request::create('/api-test', 'GET', server: ['HTTP_X_INERTIA' => 'true']);

        $result = app(LegacyApiExtraController::class)->{$method}();

        $this->assertInstanceOf(InertiaResponse::class, $result);

        $payload = $result->toResponse($request)->getData(true);

        return [$payload['component'] ?? null, $payload['props'] ?? []];
    }
}
