<?php

namespace Tests\Feature;

use App\Models\OrderList;
use App\Models\Service;
use App\Services\Cron\ProviderParamBuilder;
use App\Services\Legacy\OrderActionService;
use App\Services\Order\OrderPlacementService;
use App\Support\ProviderParam;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Uji remediasi T7 (secret provider): marker ProviderParam, normalisasi/
 * resolve nilai secret, dan resolve marker di semua runtime reader
 * (ProviderParamBuilder, OrderPlacementService, OrderActionService).
 *
 * WAJIB DB_DATABASE=fp_test_dev. Provider disposable berprefix
 * 'ZZ Param Secret Provider' dibuat dan dibersihkan total di tearDown.
 */
class ProviderParamSecretTest extends TestCase
{
    private const PROVIDER_PREFIX = 'ZZ Param Secret Provider';

    /** @var list<int> */
    private array $providerIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ProviderParamSecretTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test.
        } finally {
            parent::tearDown();
        }
    }

    public function test_marker_helpers_round_trip(): void
    {
        foreach (ProviderParam::TARGETS as $target) {
            $marker = ProviderParam::markerFor($target);
            $this->assertStringContainsString($target, $marker);
            $this->assertTrue(ProviderParam::isMarker($marker));
            $this->assertSame($target, ProviderParam::targetFromMarker($marker));
        }

        $this->assertFalse(ProviderParam::isMarker('plain-value'));
        $this->assertFalse(ProviderParam::isMarker(''));
        $this->assertFalse(ProviderParam::isMarker(null));
        $this->assertFalse(ProviderParam::isMarker(['@@provider_default:api_key@@']));
        $this->assertNull(ProviderParam::targetFromMarker('@@provider_default:bogus@@'));

        $this->expectException(InvalidArgumentException::class);
        ProviderParam::markerFor('bogus');
    }

    public function test_normalize_and_resolve_with_disposable_provider(): void
    {
        $provider = $this->makeProvider();
        $id = $provider['id'];

        $this->assertSame(ProviderParam::markerFor('api_key'), ProviderParam::normalizeForStorage($id, $provider['api_key']));
        $this->assertSame(ProviderParam::markerFor('secret_key'), ProviderParam::normalizeForStorage($id, $provider['secret_key']));
        $this->assertSame(ProviderParam::markerFor('api_id'), ProviderParam::normalizeForStorage($id, $provider['api_id']));
        $this->assertSame('other-value', ProviderParam::normalizeForStorage($id, 'other-value'));
        $this->assertSame('', ProviderParam::normalizeForStorage($id, ''));
        $this->assertSame(
            ProviderParam::markerFor('api_key'),
            ProviderParam::normalizeForStorage($id, ProviderParam::markerFor('api_key')),
            'Existing marker must be kept unchanged.'
        );

        $this->assertSame($provider['api_key'], ProviderParam::resolveValue($id, ProviderParam::markerFor('api_key')));
        $this->assertSame($provider['secret_key'], ProviderParam::resolveValue($id, ProviderParam::markerFor('secret_key')));
        $this->assertSame($provider['api_id'], ProviderParam::resolveValue($id, ProviderParam::markerFor('api_id')));
        $this->assertSame('legacy-plaintext', ProviderParam::resolveValue($id, 'legacy-plaintext'));
        $this->assertSame('', ProviderParam::resolveValue(999999999, ProviderParam::markerFor('api_key')));

        $resolved = ProviderParam::resolveParams($id, [
            'key' => ProviderParam::markerFor('api_key'),
            'token' => ProviderParam::markerFor('secret_key'),
            'action' => 'balance',
        ]);
        $this->assertSame($provider['api_key'], $resolved['key']);
        $this->assertSame($provider['secret_key'], $resolved['token']);
        $this->assertSame('balance', $resolved['action']);

        // Update key provider: marker tetap marker, resolve mengikuti nilai baru.
        DB::table('api')->where('id', $id)->update(['api_key' => 'zz-param-new-key']);

        $this->assertSame(
            ProviderParam::markerFor('api_key'),
            ProviderParam::normalizeForStorage($id, ProviderParam::markerFor('api_key'))
        );
        $this->assertSame('zz-param-new-key', ProviderParam::resolveValue($id, ProviderParam::markerFor('api_key')));
    }

    public function test_provider_param_builder_resolves_markers_and_keeps_legacy_plaintext(): void
    {
        $provider = $this->makeProvider();
        $id = $provider['id'];

        $this->insertParam($id, 'service', 'key', ProviderParam::markerFor('api_key'), 'custom');
        $this->insertParam($id, 'service', 'action', 'services', 'custom');
        $this->insertParam($id, 'service', 'legacy', 'zz-legacy-plain', 'custom');
        $this->insertParam($id, 'service', 'ignored', 'must-not-send', 'table_column');

        $this->insertParam($id, 'status', 'key', ProviderParam::markerFor('api_key'), 'custom');
        $this->insertParam($id, 'status', 'order', 'id', 'table_column');

        $this->insertParam($id, 'refill', 'token', ProviderParam::markerFor('secret_key'), 'custom');
        $this->insertParam($id, 'refill', 'order', 'order_id', 'table_column');

        $this->insertParam($id, 'status_refill', 'key', ProviderParam::markerFor('api_key'), 'custom');
        $this->insertParam($id, 'status_refill', 'refill', 'order_id', 'table_column');

        $builder = app(ProviderParamBuilder::class);

        $this->assertSame([
            'key' => $provider['api_key'],
            'action' => 'services',
            'legacy' => 'zz-legacy-plain',
        ], $builder->forService($id));

        $this->assertSame([
            'key' => $provider['api_key'],
            'order' => 'zz-order-1',
        ], $builder->forOrderStatus($id, 'zz-order-1'));

        $this->assertSame([
            'token' => $provider['secret_key'],
            'order' => 'zz-order-2',
        ], $builder->forRefill($id, 'zz-order-2'));

        $this->assertSame([
            'key' => $provider['api_key'],
            'refill' => 'zz-refill-1',
        ], $builder->forRefillStatus($id, 'zz-refill-1'));

        $this->assertTrue($builder->hasParams($id, 'service'));
        $this->assertFalse($builder->hasParams($id, 'does_not_exist'));
    }

    public function test_order_placement_build_provider_params_resolves_markers(): void
    {
        $provider = $this->makeProvider();
        $id = $provider['id'];

        $this->insertParam($id, 'order', 'key', ProviderParam::markerFor('api_key'), 'custom');
        $this->insertParam($id, 'order', 'action', 'add', 'custom');
        $this->insertParam($id, 'order', 'legacy', 'zz-legacy-plain', 'custom');
        $this->insertParam($id, 'order', 'link', 'target', 'table_column');
        $this->insertParam($id, 'order', 'service', 'service_id', 'table_column');
        $this->insertParam($id, 'order', 'quantity', 'quantity', 'table_column');

        $service = new Service();
        $service->forceFill(['api_id' => $id, 'type' => 'Default', 'api_service_id' => '77']);

        $method = new ReflectionMethod(OrderPlacementService::class, 'buildProviderParams');
        $method->setAccessible(true);

        $params = $method->invoke(
            app(OrderPlacementService::class),
            $service,
            ['target' => 'https://example.test/target'],
            'https://example.test/target',
            25,
            null
        );

        $this->assertSame($provider['api_key'], $params['key']);
        $this->assertSame('add', $params['action']);
        $this->assertSame('zz-legacy-plain', $params['legacy']);
        $this->assertSame('https://example.test/target', $params['link']);
        $this->assertSame('77', $params['service']);
        $this->assertSame(25, $params['quantity']);
    }

    public function test_order_action_build_provider_params_resolves_markers(): void
    {
        $provider = $this->makeProvider();
        $id = $provider['id'];

        $this->insertParam($id, 'cancel', 'key', ProviderParam::markerFor('api_key'), 'custom');
        $this->insertParam($id, 'cancel', 'legacy', 'zz-legacy-plain', 'custom');
        $this->insertParam($id, 'cancel', 'order', 'order_id', 'table_column');

        $order = new OrderList();
        $order->forceFill(['api_order_id' => 'zz-api-order-9']);

        $method = new ReflectionMethod(OrderActionService::class, 'buildProviderParams');
        $method->setAccessible(true);

        $params = $method->invoke(app(OrderActionService::class), $id, 'cancel', $order);

        $this->assertSame($provider['api_key'], $params['key']);
        $this->assertSame('zz-legacy-plain', $params['legacy']);
        $this->assertSame('zz-api-order-9', $params['order']);
    }

    /**
     * @return array{id: int, api_id: string, api_key: string, secret_key: string}
     */
    private function makeProvider(): array
    {
        $id = (int) DB::table('api')->insertGetId([
            'name' => self::PROVIDER_PREFIX.' '.Str::random(8),
            'api_id' => 'zz-ps-api-id-'.Str::random(8),
            'api_key' => 'zz-ps-api-key-'.Str::random(10),
            'secret_key' => 'zz-ps-secret-key-'.Str::random(10),
            'currency' => 'idr',
            'kurs' => 0,
            'profit_type' => 'biasa',
            'profit' => 0,
            'is_auto_update' => 0,
            'is_manual' => 0,
            'status' => 0,
        ]);

        $this->providerIds[] = $id;
        $row = DB::table('api')->where('id', $id)->first();

        return [
            'id' => $id,
            'api_id' => (string) $row->api_id,
            'api_key' => (string) $row->api_key,
            'secret_key' => (string) $row->secret_key,
        ];
    }

    private function insertParam(int $apiId, string $apiType, string $key, string $value, string $type): void
    {
        DB::table('api_request_param')->insert([
            'api_id' => $apiId,
            'api_type' => $apiType,
            'param_key' => $key,
            'param_value' => $value,
            'param_type' => $type,
        ]);
    }

    private function cleanupDisposableData(): void
    {
        $ids = DB::table('api')
            ->where('name', 'like', self::PROVIDER_PREFIX.'%')
            ->pluck('id')
            ->all();

        foreach ($ids as $id) {
            DB::table('api_request_param')->where('api_id', $id)->delete();
        }

        DB::table('api')->where('name', 'like', self::PROVIDER_PREFIX.'%')->delete();
    }
}
