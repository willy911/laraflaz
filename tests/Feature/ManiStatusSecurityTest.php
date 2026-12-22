<?php

namespace Tests\Feature;

use App\Http\Controllers\Callback\ManiController;
use App\Http\Middleware\VerifyManiStatusAccess;
use App\Models\Admin;
use App\Models\OrderList;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;

/**
 * Uji keamanan /mani/status (T11/T12): middleware fail-closed, payload
 * order tanpa api_order_id, dan normalisasi angka provider non-negatif.
 * Tidak membutuhkan DB maupun jaringan.
 */
class ManiStatusSecurityTest extends TestCase
{
    private function runMiddleware(Request $request): SymfonyResponse
    {
        $middleware = new VerifyManiStatusAccess();

        return $middleware->handle($request, static function (): Response {
            return new Response('ok', 200);
        });
    }

    public function test_middleware_denies_without_token(): void
    {
        config(['services.mani_status.token' => 'secret-token']);

        $response = $this->runMiddleware(Request::create('http://app.test/mani/status', 'GET'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Akses ditolak.', $response->getData(true)['message'] ?? null);
        $this->assertFalse($response->getData(true)['success'] ?? null);
    }

    public function test_middleware_denies_wrong_token(): void
    {
        config(['services.mani_status.token' => 'secret-token']);

        $request = Request::create('http://app.test/mani/status', 'GET', ['token' => 'wrong-token']);
        $request->headers->set('X-Mani-Token', 'wrong-token');

        $response = $this->runMiddleware($request);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_middleware_fails_closed_when_config_token_empty(): void
    {
        config(['services.mani_status.token' => '']);

        $request = Request::create('http://app.test/mani/status', 'GET', ['token' => '']);
        $request->headers->set('X-Mani-Token', 'anything');

        $this->assertSame(403, $this->runMiddleware($request)->getStatusCode());

        config(['services.mani_status.token' => '   ']);

        $request = Request::create('http://app.test/mani/status', 'GET', ['token' => 'anything']);
        $request->headers->set('X-Mani-Token', 'anything');

        $this->assertSame(403, $this->runMiddleware($request)->getStatusCode());

        config(['services.mani_status.token' => null]);

        $request = Request::create('http://app.test/mani/status', 'GET', ['token' => 'anything']);

        $this->assertSame(403, $this->runMiddleware($request)->getStatusCode());
    }

    public function test_middleware_allows_valid_header_token(): void
    {
        config(['services.mani_status.token' => 'secret-token']);

        $request = Request::create('http://app.test/mani/status', 'GET');
        $request->headers->set('X-Mani-Token', 'secret-token');

        $response = $this->runMiddleware($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getContent());
    }

    public function test_middleware_allows_valid_input_token(): void
    {
        config(['services.mani_status.token' => 'secret-token']);

        $request = Request::create('http://app.test/mani/status', 'POST', ['token' => 'secret-token']);

        $response = $this->runMiddleware($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getContent());
    }

    public function test_middleware_allows_authenticated_admin(): void
    {
        config(['services.mani_status.token' => '']);

        Auth::guard('admin')->setUser(new Admin(['id' => 1]));

        $request = Request::create('http://app.test/mani/status', 'GET');

        $response = $this->runMiddleware($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getContent());
    }

    public function test_order_payload_does_not_expose_api_order_id(): void
    {
        $controller = (new \ReflectionClass(ManiController::class))->newInstanceWithoutConstructor();

        $order = new OrderList();
        $order->forceFill([
            'id' => 7,
            'status' => 'Pending',
            'api_order_id' => 123456,
            'start_count' => 10,
            'remains' => 90,
        ]);

        $method = new \ReflectionMethod(ManiController::class, 'orderPayload');
        $method->setAccessible(true);

        $payload = $method->invoke($controller, $order);

        $this->assertArrayNotHasKey('api_order_id', $payload);
        $this->assertSame(7, $payload['id']);
        $this->assertSame('Pending', $payload['status']);
        $this->assertSame(10, $payload['start_count']);
        $this->assertSame(90, $payload['remains']);
        $this->assertSame(['id', 'status', 'start_count', 'remains'], array_keys($payload));
    }

    #[DataProvider('nonNegativeProvider')]
    public function test_normalize_non_negative_int(mixed $input, ?int $expected): void
    {
        $controller = (new \ReflectionClass(ManiController::class))->newInstanceWithoutConstructor();

        $method = new \ReflectionMethod(ManiController::class, 'normalizeNonNegativeInt');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($controller, $input));
    }

    public static function nonNegativeProvider(): array
    {
        return [
            'int positive' => [5, 5],
            'int zero' => [0, 0],
            'int negative' => [-1, null],
            'float positive' => [12.9, 12],
            'float negative' => [-0.5, null],
            'float nan' => [NAN, null],
            'float inf' => [INF, null],
            'numeric string' => ['42', 42],
            'thousand comma string' => ['1,234', 1234],
            'negative string' => ['-10', null],
            'negative comma string' => ['-1,234', null],
            'empty string' => ['', null],
            'whitespace string' => ['   ', null],
            'non numeric string' => ['abc', null],
            'bool true' => [true, null],
            'bool false' => [false, null],
            'null' => [null, null],
            'array' => [['1'], null],
        ];
    }
}
