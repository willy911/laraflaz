<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DepositMethodController;
use App\Models\Admin;
use App\Models\User;
use App\Services\Deposit\DepositCreationException;
use App\Services\Deposit\DepositCreationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Uji validasi nominal deposit S10: amount negatif/nol/non-finite ditolak
 * di API legacy, DepositCreationService (web+API), dan validasi min_deposit
 * admin. WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — semua fixture
 * disposable berprefix `zz_depamt_` dibuat per test dan dibersihkan di
 * tearDown, termasuk bila test gagal.
 */
class DepositAmountValidationTest extends TestCase
{
    private const USERNAME_PREFIX = 'zz_depamt_user_';

    private const METHOD_PREFIX = 'zz_depamt_method_';

    private const ADMIN_USERNAME = 'zz_depamt_admin';

    private ?User $user = null;

    private ?Admin $admin = null;

    private string $methodName = '';

    private int $methodId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Deposit amount validation tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach ([
            'user',
            'deposit',
            'deposit_method',
            'deposit_methode_param',
            'admin',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Deposit amount validation tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        Http::fake();

        $this->cleanupDisposable();
        $this->user = $this->makeUser();
        $this->admin = $this->makeAdmin();
        $this->methodName = self::METHOD_PREFIX . 'zero_' . Str::lower(Str::random(8));
        $this->methodId = $this->makeMethod($this->methodName, 0.0);
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposable();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            $this->user = null;
            $this->admin = null;
            $this->methodName = '';
            $this->methodId = 0;
            parent::tearDown();
        }
    }

    public function test_api_deposit_rejects_zero_and_negative_amounts_without_insert(): void
    {
        $before = DB::table('deposit')->where('user_id', $this->user->id)->count();

        foreach ([0, '0', -100, '-100'] as $amount) {
            $response = $this->post('/api/deposit', [
                'key' => (string) $this->user->api_key,
                'method' => $this->methodId,
                'amount' => $amount,
                'phone_number' => '081200000000',
            ]);

            $response->assertStatus(200)
                ->assertJsonPath('status', false);

            $this->assertIsString($response->json('data'));
            $this->assertStringContainsString('lebih dari 0', (string) $response->json('data'));
        }

        // Non-finite (is_numeric true di PHP, float INF) tetap ditolak service.
        $nonFinite = $this->post('/api/deposit', [
            'key' => (string) $this->user->api_key,
            'method' => $this->methodId,
            'amount' => '1e400',
            'phone_number' => '081200000000',
        ]);

        $nonFinite->assertStatus(200)
            ->assertJsonPath('status', false);

        $this->assertStringContainsString('Jumlah deposit minimal', (string) $nonFinite->json('data'));

        $this->assertSame($before, DB::table('deposit')->where('user_id', $this->user->id)->count());
        Http::assertNothingSent();
    }

    public function test_service_rejects_zero_negative_and_non_finite_for_zero_min_method(): void
    {
        $service = app(DepositCreationService::class);

        $cases = [
            'zero int' => 0,
            'zero string' => '0',
            'negative int' => -500,
            'negative string' => '-500',
            'below effective minimum' => 0.5,
            'non-finite overflow' => '1e400',
            'non-finite literal' => 'INF',
        ];

        foreach ($cases as $label => $amount) {
            try {
                $service->create($this->user, [
                    'method_id' => $this->methodId,
                    'amount' => $amount,
                    'phone_number' => null,
                ]);
                $this->fail('Expected DepositCreationException for ' . $label . '.');
            } catch (DepositCreationException $e) {
                $this->assertStringContainsString('Jumlah deposit minimal Rp 1', $e->getMessage(), $label);
            }
        }

        // Metode dengan min_deposit negatif tetap memakai minimum efektif 1.
        $negativeMethodName = self::METHOD_PREFIX . 'neg_' . Str::lower(Str::random(8));
        $negativeMethodId = $this->makeMethod($negativeMethodName, -500.0);

        try {
            $service->create($this->user, [
                'method_id' => $negativeMethodId,
                'amount' => 0,
                'phone_number' => null,
            ]);
            $this->fail('Expected DepositCreationException for min_deposit negative method.');
        } catch (DepositCreationException $e) {
            $this->assertStringContainsString('Jumlah deposit minimal Rp 1', $e->getMessage());
        }

        $this->assertSame(0, DB::table('deposit')->where('user_id', $this->user->id)->count());
        Http::assertNothingSent();
    }

    public function test_service_accepts_positive_amount_when_min_deposit_is_zero(): void
    {
        $result = app(DepositCreationService::class)->create($this->user, [
            'method_id' => $this->methodId,
            'amount' => 1,
            'phone_number' => null,
        ]);

        $deposit = $result['deposit'];

        $this->assertSame('Pending', $deposit->status);
        $this->assertSame(1.0, (float) $deposit->amount);
        $this->assertSame(1.0, (float) $deposit->balance);
        $this->assertDatabaseHas('deposit', [
            'id' => $deposit->id,
            'user_id' => $this->user->id,
            'deposit_method_id' => $this->methodId,
        ]);
        Http::assertNothingSent();
    }

    public function test_admin_validate_method_rejects_zero_and_negative_min_deposit(): void
    {
        $this->actingAs($this->admin, 'admin');

        $controller = app(DepositMethodController::class);
        $methodCountBefore = DB::table('deposit_method')
            ->where('name', 'like', self::METHOD_PREFIX . '%')
            ->count();

        foreach ([0, '0', -1, '-25000'] as $invalidMin) {
            try {
                $controller->store($this->adminRequest('/admin/deposit-method', [
                    'name' => self::METHOD_PREFIX . 'store_' . Str::lower(Str::random(8)),
                    'type' => 'manual',
                    'category' => 'bank',
                    'rate' => '1',
                    'description' => 'ZZ deposit amount validation method.',
                    'min_deposit' => $invalidMin,
                    'status' => '1',
                ]));
                $this->fail('Expected ValidationException for min_deposit ' . $invalidMin . '.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('min_deposit', $e->errors());
            }
        }

        $this->assertSame(
            $methodCountBefore,
            DB::table('deposit_method')->where('name', 'like', self::METHOD_PREFIX . '%')->count(),
            'Invalid min_deposit must not insert a deposit method.'
        );

        // Update juga memakai validateMethod yang sama.
        try {
            $controller->update($this->adminRequest('/admin/deposit-method/' . $this->methodId, [
                'name' => $this->methodName,
                'type' => 'manual',
                'category' => 'bank',
                'rate' => '1',
                'description' => 'ZZ deposit amount validation method.',
                'min_deposit' => '-50',
                'status' => '1',
            ]), $this->methodId);
            $this->fail('Expected ValidationException for negative min_deposit on update.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('min_deposit', $e->errors());
        }

        $this->assertSame(
            0.0,
            (float) DB::table('deposit_method')->where('id', $this->methodId)->value('min_deposit'),
            'Invalid min_deposit update must not alter the stored method.'
        );
    }

    private function adminRequest(string $uri, array $params = [], string $method = 'POST'): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->setUserResolver(fn ($guard = null) => $this->admin);

        return $request;
    }

    private function makeMethod(string $name, float $minDeposit): int
    {
        return (int) DB::table('deposit_method')->insertGetId([
            'name' => $name,
            'type' => 'manual',
            'category' => 'other',
            'rate' => 1.0,
            'description' => 'ZZ deposit amount validation method.',
            'min_deposit' => $minDeposit,
            'payment_gateway' => null,
            'payment_gateway_code' => null,
            'status' => 1,
            'image' => null,
        ]);
    }

    private function makeUser(): User
    {
        $now = now()->toDateTimeString();
        $username = self::USERNAME_PREFIX . Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('deposit-amount-test-password'),
            'full_name' => 'Deposit Amount Test',
            'email' => $username . '@example.test',
            'balance' => 1000000000,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(40),
            'whatsapp_number' => '081200000002',
            'pin' => 0,
            'is_verif' => 0,
            'is_read_popup' => 0,
            'whitelist_ip' => '',
            'mode' => 'false',
            'layout' => 'preset-10',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $user->save();

        return $user;
    }

    private function makeAdmin(): Admin
    {
        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Deposit Amount Admin',
            'level' => 'owner',
        ]);

        return Admin::query()->where('username', self::ADMIN_USERNAME)->firstOrFail();
    }

    private function cleanupDisposable(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::USERNAME_PREFIX . '%')
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            if (Schema::hasTable('log_balance_usage')) {
                DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
            }
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        $methodIds = DB::table('deposit_method')
            ->where('name', 'like', self::METHOD_PREFIX . '%')
            ->pluck('id')
            ->all();

        if ($methodIds !== []) {
            DB::table('deposit_methode_param')->whereIn('methode_id', $methodIds)->delete();
            DB::table('deposit')->whereIn('deposit_method_id', $methodIds)->delete();
            DB::table('deposit_method')->whereIn('id', $methodIds)->delete();
        }

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
