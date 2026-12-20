<?php

namespace Tests\Feature;

use App\Http\Controllers\Callback\ManiController;
use App\Http\Controllers\Callback\PaydisiniCreateController;
use App\Models\OrderList;
use App\Models\User;
use App\Services\Cron\ProviderParamBuilder;
use App\Services\Deposit\DepositCreationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Feature test PaydisiniCreateController + ManiController.
 *
 * Diisolasi ke clone DB tulis `fp_test_dev`: test ini SKIP bila env proses
 * DB_DATABASE bukan fp_test_dev, dan MENGASSERT nama database terpilih
 * sebelum menulis apa pun — tidak pernah menulis ke database lain.
 *
 * Method controller dipanggil langsung dengan Request buatan (route
 * diwiring mandor). Panggilan provider/gateway aktif dan seluruh HTTP
 * keluar di-fake deterministik via Http::fake(); jalur yang memang tidak
 * memanggil HTTP dibuktikan dengan Http::assertNothingSent.
 *
 * Data disposable: user berusername `zz_paymani_*`, deposit Pending,
 * order_list, dan satu deposit_method test 'ZZ Paymani Test' —
 * semuanya dihapus pada cleanup (setUp membersihkan sisa run
 * sebelumnya, tearDown membersihkan run ini).
 */
class PaydisiniCreateManiTest extends TestCase
{
    private const DUP_API_ID = 990012;

    private const DUP_ENDPOINT = 'https://zz-mani-dup.test/status';

    private int $testMethodId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('PaydisiniCreateManiTest requires process env DB_DATABASE=fp_test_dev.');
        }

        // Guard keras sebelum query/tulis apa pun: database terpilih
        // (dari config koneksi) harus tepat fp_test_dev.
        $this->assertSame('fp_test_dev', DB::connection()->getDatabaseName());

        if (! Schema::hasTable('deposit') || ! Schema::hasTable('user')
            || ! Schema::hasTable('deposit_method') || ! Schema::hasTable('order_list')) {
            $this->markTestSkipped('PaydisiniCreateManiTest requires deposit/user/deposit_method/order_list tables in fp_test_dev.');
        }

        $this->cleanupDisposableData();

        $this->testMethodId = (int) DB::table('deposit_method')->insertGetId([
            'name' => 'ZZ Paymani Test',
            'type' => 'auto',
            'category' => 'other',
            'rate' => 1,
            'description' => '-',
            'min_deposit' => 1000,
            'payment_gateway' => 'paydisini',
            'payment_gateway_code' => 'ZZTEST',
            'status' => 1,
            'image' => null,
        ]);
    }

    protected function tearDown(): void
    {
        if (env('DB_DATABASE') === 'fp_test_dev'
            && DB::connection()->getDatabaseName() === 'fp_test_dev') {
            $this->cleanupDisposableData();
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // (a) create() dengan deposit Pending milik user disposable ditolak
    //     limit deposit Pending sebelum HTTP gateway; deposit tidak
    //     berubah status.
    // ------------------------------------------------------------------

    public function test_create_owned_pending_deposit_is_rejected_by_pending_limit_without_http(): void
    {
        Http::fake();

        $userId = $this->makeUser('zz_paymani_a');
        $reference = $this->uniqueReference('owned');
        $depositId = $this->makeDeposit($userId, $reference);

        $response = $this->paydisiniController()->create(
            $this->requestAsUser('/paydisini/create', ['deposit_id' => $depositId], $userId)
        );

        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(false, $body['result']);
        $this->assertSame('alert', $body['type']);
        $this->assertSame(
            'Anda memiliki deposit Pending #'.$depositId.', selesaikan atau batalkan terlebih dahulu.',
            $body['msg']
        );
        $this->assertArrayNotHasKey('redirect_url', $body);

        Http::assertNothingSent();

        // Deposit tidak berubah status dan tidak ada deposit baru.
        $this->assertSame('Pending', $this->depositStatus($depositId));
        $this->assertSame(1, (int) DB::table('deposit')->where('user_id', $userId)->count());
    }

    // ------------------------------------------------------------------
    // (a2) create() baru (method+amount) memanggil gateway paydisini
    //      lewat DepositCreationService lalu membuat deposit Pending
    //      dengan reference dari respons gateway.
    // ------------------------------------------------------------------

    public function test_create_new_deposit_calls_gateway_and_creates_pending_deposit(): void
    {
        $uniqueCode = 'zz-dep-'.bin2hex(random_bytes(8));

        Http::fake(function ($request) use ($uniqueCode) {
            return Http::response([
                'status' => true,
                'data' => ['unique_code' => $uniqueCode],
            ], 200);
        });

        $userId = $this->makeUser('zz_paymani_new');

        $response = $this->paydisiniController()->create(
            $this->requestAsUser('/paydisini/create', [
                'method_id' => $this->testMethodId,
                'amount' => 5000,
            ], $userId)
        );

        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(true, $body['result']);
        $this->assertSame('alert', $body['type']);
        $this->assertSame('Deposit berhasil dibuat!', $body['msg']);
        $this->assertArrayHasKey('deposit_id', $body);
        $this->assertStringEndsWith('/deposit/'.$body['deposit_id'].'/invoice', (string) $body['redirect_url']);

        $deposit = DB::table('deposit')->where('id', $body['deposit_id'])->first();

        $this->assertNotNull($deposit);
        $this->assertSame('Pending', $deposit->status);
        $this->assertSame('paydisini', $deposit->payment_gateway);
        $this->assertSame($uniqueCode, $deposit->reference);

        $decoded = json_decode((string) $deposit->payment_gateway_response, true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['status'] ?? false);
        $this->assertSame($uniqueCode, $decoded['data']['unique_code'] ?? null);

        Http::assertSent(fn ($request) => $request->url() === 'https://flazpay.id/snap/v1/request/create');
        Http::assertSentCount(1);
    }

    // ------------------------------------------------------------------
    // (b) create() untuk deposit milik user lain -> ditolak.
    // ------------------------------------------------------------------

    public function test_create_for_other_users_deposit_is_rejected(): void
    {
        Http::fake();

        $ownerId = $this->makeUser('zz_paymani_owner');
        $otherId = $this->makeUser('zz_paymani_other');
        $depositId = $this->makeDeposit($ownerId, $this->uniqueReference('other'));

        $response = $this->paydisiniController()->create(
            $this->requestAsUser('/paydisini/create', ['deposit_id' => $depositId], $otherId)
        );

        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(false, $body['result']);
        $this->assertSame('alert', $body['type']);
        $this->assertSame('Anda tidak memiliki akses ke deposit ini.', $body['msg']);
        $this->assertArrayNotHasKey('redirect_url', $body);

        Http::assertNothingSent();

        $this->assertSame('Pending', $this->depositStatus($depositId));
        $this->assertSame(0, (int) DB::table('deposit')->where('user_id', $otherId)->count());
    }

    // ------------------------------------------------------------------
    // (c) Mani status() pada order manual disposable (api_id 0, tanpa
    //     api_status) -> JSON memuat status DB dan updated=false, tanpa
    //     HTTP. Loop CI tetap memuat order tersebut dengan status DB.
    // ------------------------------------------------------------------

    public function test_mani_status_skips_manual_order_without_http_and_loop_returns_db_status(): void
    {
        Http::fake();

        $userId = $this->makeUser('zz_paymani_mani');
        $orderId = $this->makeOrder($userId, 'Processing');

        $response = $this->maniController()->status(
            Request::create('/mani/status', 'GET', ['id' => $orderId])
        );

        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($orderId, $body['id']);
        $this->assertSame('Processing', $body['status']);
        $this->assertFalse($body['updated']);
        $this->assertSame('Processing', DB::table('order_list')->where('id', $orderId)->value('status'));

        Http::assertNothingSent();

        // Bentuk loop CI (tanpa id): JSON daftar berisi status DB yang sama.
        // Order non-final lain dapat memanggil fake provider, tetapi respons
        // kosong Http::fake() bukan JSON valid sehingga tidak ada update.
        $loopResponse = $this->maniController()->status(
            Request::create('/mani/status', 'GET', [])
        );
        $loopBody = json_decode((string) $loopResponse->getContent(), true);

        $this->assertArrayHasKey('orders', $loopBody);
        $this->assertArrayHasKey('count', $loopBody);

        $found = null;

        foreach ($loopBody['orders'] as $row) {
            if ((int) $row['id'] === $orderId) {
                $found = $row;
                break;
            }
        }

        $this->assertNotNull($found, 'Order disposable harus ada di daftar status Mani.');
        $this->assertSame('Processing', $found['status']);
        $this->assertFalse($found['updated']);
    }

    // ------------------------------------------------------------------
    // (e) Mani status() pada order non-manual dengan konfigurasi
    //     api_status lengkap -> memanggil provider via Http:: dan
    //     mengupdate baris order berdasarkan id lokal.
    // ------------------------------------------------------------------

    public function test_mani_status_polls_non_manual_provider_and_updates_order(): void
    {
        $config = $this->apiWithStatusConfig();

        if (! $config) {
            $this->markTestSkipped('fp_test_dev has no non-manual api with complete status config.');
        }

        $endPoint = (string) $config->end_point;

        Http::fake(function ($request) use ($config) {
            return Http::response([
                (string) $config->status_key => 'Completed',
                (string) $config->start_count_key => 12,
                (string) $config->remains_key => 0,
            ], 200);
        });

        $userId = $this->makeUser('zz_paymani_poll');
        $apiOrderId = 'zz-paymani-poll-'.bin2hex(random_bytes(6));
        $orderId = $this->makeOrder($userId, 'Processing', (int) $config->api_id, $apiOrderId);

        $response = $this->maniController()->status(
            Request::create('/mani/status', 'GET', ['id' => $orderId])
        );

        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($orderId, $body['id']);
        $this->assertTrue($body['updated']);
        $this->assertSame('Success', $body['status']);

        $row = DB::table('order_list')->where('id', $orderId)->first();
        $this->assertNotNull($row);
        $this->assertSame('Success', $row->status);
        $this->assertSame(12, (int) $row->start_count);
        $this->assertSame(0, (int) $row->remains);

        Http::assertSent(fn ($request) => $request->url() === $endPoint);
        Http::assertSentCount(1);
    }

    // ------------------------------------------------------------------
    // (e1) Regresi duplicate api_order_id: dua order dengan api_order_id
    //      sama; polling id=orderA hanya boleh mengupdate order A secara
    //      lokal, order B tetap utuh. Parameter provider tetap memakai
    //      api_order_id milik order A.
    // ------------------------------------------------------------------

    public function test_mani_status_updates_only_selected_local_order_when_api_order_id_duplicated(): void
    {
        $this->makeManiStatusFixture();

        Http::fake(function ($request) {
            return Http::response([
                'status' => 'Completed',
                'start_count' => 7,
                'remains' => 0,
            ], 200);
        });

        $userId = $this->makeUser('zz_paymani_dup');
        $sharedApiOrderId = 'zz-paymani-dup-'.bin2hex(random_bytes(6));
        $orderA = $this->makeOrder($userId, 'Pending', self::DUP_API_ID, $sharedApiOrderId);
        $orderB = $this->makeOrder($userId, 'Pending', self::DUP_API_ID, $sharedApiOrderId);

        $response = $this->maniController()->status(
            Request::create('/mani/status', 'GET', ['id' => $orderA])
        );

        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($orderA, $body['id']);
        $this->assertTrue($body['updated']);
        $this->assertSame('Success', $body['status']);

        $rowA = DB::table('order_list')->where('id', $orderA)->first();
        $rowB = DB::table('order_list')->where('id', $orderB)->first();

        $this->assertNotNull($rowA);
        $this->assertNotNull($rowB);
        $this->assertSame('Success', $rowA->status);
        $this->assertSame('Pending', $rowB->status, 'Order dengan api_order_id sama tidak boleh ikut tertimpa.');

        Http::assertSent(fn ($request) => $request->url() === self::DUP_ENDPOINT
            && str_contains((string) $request->body(), $sharedApiOrderId));
        Http::assertSentCount(1);
    }

    // ------------------------------------------------------------------
    // (e2) Time budget: order non-manual dengan sisa deadline <= 0.5s
    //      dilewati tanpa HTTP dan status DB tidak berubah.
    // ------------------------------------------------------------------

    public function test_mani_poll_respects_deadline_and_skips_http_when_budget_exhausted(): void
    {
        $config = $this->apiWithStatusConfig();

        if (! $config) {
            $this->markTestSkipped('fp_test_dev has no non-manual api with complete status config.');
        }

        Http::fake();

        $userId = $this->makeUser('zz_paymani_deadline');
        $apiOrderId = 'zz-paymani-deadline-'.bin2hex(random_bytes(6));
        $orderId = $this->makeOrder($userId, 'Processing', (int) $config->api_id, $apiOrderId);
        $order = OrderList::query()->whereKey($orderId)->first();
        $this->assertNotNull($order);

        $method = new \ReflectionMethod(ManiController::class, 'pollOrderIfNeeded');
        $method->setAccessible(true);

        $updatedPast = $method->invoke($this->maniController(), $order, microtime(true) - 1.0);
        $updatedTight = $method->invoke($this->maniController(), $order, microtime(true) + 0.4);

        $this->assertFalse($updatedPast);
        $this->assertFalse($updatedTight);

        Http::assertNothingSent();

        $this->assertSame('Processing', DB::table('order_list')->where('id', $orderId)->value('status'));
    }

    // ------------------------------------------------------------------
    // (d) Grep mandiri: tidak ada referensi gate panggilan eksternal;
    //     jalur HTTP tetap hanya di pollProvider() ManiController dan
    //     DepositCreationService (bukan di PaydisiniCreateController).
    // ------------------------------------------------------------------

    public function test_no_calls_gate_references_remain_and_http_stays_in_provider_paths(): void
    {
        $providerGate = 'provider'.'_calls_enabled';
        $paymentGate = 'payment'.'_calls_enabled';

        $maniPath = __DIR__.'/../../app/Http/Controllers/Callback/ManiController.php';
        $paydisiniPath = __DIR__.'/../../app/Http/Controllers/Callback/PaydisiniCreateController.php';
        $servicePath = __DIR__.'/../../app/Services/Deposit/DepositCreationService.php';

        $maniSource = file_get_contents($maniPath);
        $this->assertNotFalse($maniSource, "Tidak dapat membaca {$maniPath}");
        $paydisiniSource = file_get_contents($paydisiniPath);
        $this->assertNotFalse($paydisiniSource, "Tidak dapat membaca {$paydisiniPath}");
        $serviceSource = file_get_contents($servicePath);
        $this->assertNotFalse($serviceSource, "Tidak dapat membaca {$servicePath}");

        foreach ([
            'ManiController' => $maniSource,
            'PaydisiniCreateController' => $paydisiniSource,
            'DepositCreationService' => $serviceSource,
        ] as $label => $source) {
            $this->assertStringNotContainsString($providerGate, $source, "{$label} tidak boleh lagi mereferensikan {$providerGate}.");
            $this->assertStringNotContainsString($paymentGate, $source, "{$label} tidak boleh lagi mereferensikan {$paymentGate}.");
        }

        $maniCode = $this->codeWithoutComments($maniSource);
        $pollPosition = strpos($maniCode, 'function pollProvider');
        $this->assertNotFalse($pollPosition, 'ManiController harus punya pollProvider().');

        $httpPositions = [];
        $offset = 0;

        while (($position = strpos($maniCode, 'Http::', $offset)) !== false) {
            $httpPositions[] = $position;
            $offset = $position + 5;
        }

        $this->assertCount(1, $httpPositions, 'ManiController harus memanggil provider lewat tepat satu Http::.');
        $this->assertGreaterThan(
            $pollPosition,
            $httpPositions[0],
            'Http:: di ManiController harus berada di dalam pollProvider().'
        );

        // PaydisiniCreateController tidak memanggil Http:: sama sekali:
        // seluruh panggilan gateway hidup di DepositCreationService.
        $paydisiniCode = $this->codeWithoutComments($paydisiniSource);
        $this->assertStringNotContainsString(
            'Http::',
            $paydisiniCode,
            'PaydisiniCreateController tidak boleh memanggil Http:: — gateway hanya lewat DepositCreationService.'
        );
        $this->assertStringContainsString('DepositCreationService', $paydisiniCode);

        $serviceCode = $this->codeWithoutComments($serviceSource);
        $this->assertStringContainsString(
            'Http::',
            $serviceCode,
            'DepositCreationService harus memanggil gateway lewat Http::.'
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function paydisiniController(): PaydisiniCreateController
    {
        return new PaydisiniCreateController(app(DepositCreationService::class));
    }

    private function maniController(): ManiController
    {
        return new ManiController(app(ProviderParamBuilder::class));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function requestAsUser(string $uri, array $params, int $userId): Request
    {
        $user = User::query()->whereKey($userId)->first();
        $this->assertNotNull($user);

        $request = Request::create($uri, 'POST', $params);
        $request->setUserResolver(static fn () => $user);

        return $request;
    }

    private function uniqueReference(string $prefix): string
    {
        return 'zzpm_'.$prefix.'_'.bin2hex(random_bytes(8));
    }

    private function makeUser(string $username): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => 'disposable-test-password',
            'full_name' => 'ZZ Paymani Test',
            'email' => $username.'@example.invalid',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => '',
            'whatsapp_number' => null,
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);
    }

    private function makeDeposit(int $userId, string $reference): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('deposit')->insertGetId([
            'user_id' => $userId,
            'deposit_method_id' => $this->testMethodId,
            'amount' => 5000,
            'balance' => 5000,
            'status' => 'Pending',
            'payment_gateway' => 'paydisini',
            'reference' => $reference,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function makeOrder(int $userId, string $status, int $apiId = 0, ?string $apiOrderId = null): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('order_list')->insertGetId([
            'user_id' => $userId,
            'target' => 'zz-paymani-target',
            'quantity' => 100,
            'price' => 1000,
            'profit' => 100,
            'status' => $status,
            'is_api' => 0,
            'is_refund' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'total_refund' => 0,
            'api_id' => $apiId,
            'api_order_id' => $apiOrderId ?? 'zz-paymani-'.bin2hex(random_bytes(6)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function depositStatus(int $depositId): string
    {
        $status = DB::table('deposit')->where('id', $depositId)->value('status');
        $this->assertNotNull($status);

        return (string) $status;
    }

    private function apiWithStatusConfig(): ?object
    {
        return DB::table('api')
            ->join('api_status', 'api_status.api_id', '=', 'api.id')
            ->where('api.is_manual', 0)
            ->where('api.status', 1)
            ->whereNotNull('api_status.end_point')
            ->where('api_status.end_point', '<>', '')
            ->whereNotNull('api_status.status_key')
            ->where('api_status.status_key', '<>', '')
            ->whereNotNull('api_status.start_count_key')
            ->where('api_status.start_count_key', '<>', '')
            ->whereNotNull('api_status.remains_key')
            ->where('api_status.remains_key', '<>', '')
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('api_request_param')
                    ->whereColumn('api_request_param.api_id', 'api.id')
                    ->where('api_request_param.api_type', 'status');
            })
            ->orderBy('api.id')
            ->first([
                'api.id as api_id',
                'api_status.end_point',
                'api_status.status_key',
                'api_status.start_count_key',
                'api_status.remains_key',
            ]);
    }

    private function makeManiStatusFixture(): void
    {
        DB::table('api_status')->insert([
            'api_id' => self::DUP_API_ID,
            'end_point' => self::DUP_ENDPOINT,
            'success_response' => 'Completed',
            'method' => 'POST',
            'status_key' => 'status',
            'start_count_key' => 'start_count',
            'remains_key' => 'remains',
        ]);

        DB::table('api_request_param')->insert([
            [
                'param_key' => 'key',
                'param_value' => 'zz-key',
                'param_type' => 'custom',
                'api_type' => 'status',
                'api_id' => self::DUP_API_ID,
            ],
            [
                'param_key' => 'order',
                'param_value' => 'id',
                'param_type' => 'table_column',
                'api_type' => 'status',
                'api_id' => self::DUP_API_ID,
            ],
        ]);
    }

    private function codeWithoutComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }

                $code .= $token[1];
            } else {
                $code .= $token;
            }
        }

        return $code;
    }

    /**
     * Hapus total data disposable (user zz_paymani_*, deposit,
     * log_balance_usage, order_list, deposit_method test) dari fp_test_dev.
     */
    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', 'zz_paymani_%')
            ->pluck('id');

        if ($userIds->isNotEmpty()) {
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        DB::table('deposit_method')->where('name', 'ZZ Paymani Test')->delete();
        DB::table('api_request_param')->where('api_id', self::DUP_API_ID)->delete();
        DB::table('api_status')->where('api_id', self::DUP_API_ID)->delete();
    }
}
