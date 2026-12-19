<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DirectDepositController;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji DirectDepositController (admin Kirim Saldo) langsung tanpa route —
 * wiring route /admin/deposit/direct dilakukan mandor.
 *
 * WAJIB DB_DATABASE=fp_test_dev pada proses: test SKIP bila bukan, dan
 * MENGASSERT nama database terpilih sebelum menulis apa pun. Semua data
 * disposable berawalan zz_direct_dep_ / "ZZ Direct Deposit Test" (termasuk
 * admin owner `zz_direct_dep_owner`) dibersihkan di setUp dan tearDown.
 * Nilai website_config.bonus_refferal (bisa null)
 * di-snapshot di setUp dan dipulihkan di tearDown.
 */
class AdminDirectDepositTest extends TestCase
{
    private const USER_PREFIX = 'zz_direct_dep_';

    private const ADMIN_USERNAME = 'zz_direct_dep_owner';

    private const METHOD_PREFIX = 'ZZ Direct Deposit Test';

    private const PASSWORD = 'direct-deposit-password';

    private bool $bonusConfigSnapshotTaken = false;

    private bool $bonusConfigRowExisted = false;

    private ?string $bonusConfigOriginalValue = null;

    private ?Admin $owner = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('AdminDirectDepositTest requires process env DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'deposit', 'deposit_method', 'log_balance_usage', 'user_refferal', 'website_config'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('AdminDirectDepositTest requires table '.$table.' in fp_test_dev.');
            }
        }

        $this->cleanupDisposableData();

        $this->owner = $this->makeOwnerAdmin();
        $this->actingAs($this->owner, 'admin');

        $row = DB::table('website_config')->where('name', 'bonus_refferal')->first();
        $this->bonusConfigRowExisted = $row !== null;
        $this->bonusConfigOriginalValue = $row !== null && $row->value !== null
            ? (string) $row->value
            : null;
        $this->bonusConfigSnapshotTaken = true;
    }

    protected function tearDown(): void
    {
        if (env('DB_DATABASE') === 'fp_test_dev'
            && DB::connection()->getDatabaseName() === 'fp_test_dev') {
            try {
                $this->restoreBonusConfig();
            } catch (\Throwable) {
                // Restore best-effort; jangan tutupi hasil test.
            }

            try {
                $this->cleanupDisposableData();
            } catch (\Throwable) {
                // Cleanup best-effort; jangan tutupi hasil test.
            }
        }

        parent::tearDown();
    }

    public function test_direct_deposit_credits_target_and_referral_with_logs(): void
    {
        $targetId = $this->makeUser(self::USER_PREFIX.'target', 5000.0);
        $referrerId = $this->makeUser(self::USER_PREFIX.'referrer', 20000.0);
        $methodId = $this->makeMethod(self::METHOD_PREFIX.' Active', 'direct', 1);
        $this->makeReferral($targetId, $referrerId);
        $this->setBonusPercent(10);

        $response = $this->controller()->store($this->storeRequest([
            'user' => $targetId,
            'deposit_method' => $methodId,
            'amount' => 100000,
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringEndsWith('/admin/deposit/direct', $response->getTargetUrl());

        $flash = (string) session('responseSuccess');
        $this->assertStringContainsString(self::USER_PREFIX.'target', $flash);
        $this->assertStringContainsString('Rp 100.000', $flash);
        $this->assertStringNotContainsString('<', $flash, 'responseSuccess must be plain text without HTML.');

        $deposits = DB::table('deposit')->where('user_id', $targetId)->get();
        $this->assertCount(1, $deposits);
        $deposit = $deposits->first();

        $this->assertSame($methodId, (int) $deposit->deposit_method_id);
        $this->assertSame('Success', $deposit->status);
        $this->assertEqualsWithDelta(100000.0, (float) $deposit->amount, 0.001);
        $this->assertEqualsWithDelta(100000.0, (float) $deposit->balance, 0.001);
        $this->assertNotEmpty($deposit->reference);
        $this->assertNotNull($deposit->created_at);
        $this->assertNotNull($deposit->updated_at);

        $this->assertEqualsWithDelta(105000.0, $this->userBalance($targetId), 0.001);
        $this->assertEqualsWithDelta(30000.0, $this->userBalance($referrerId), 0.001);

        $depositLog = DB::table('log_balance_usage')
            ->where('user_id', $targetId)
            ->where('category', 'deposit')
            ->first();
        $this->assertNotNull($depositLog);
        $this->assertSame('plus', $depositLog->type);
        $this->assertEqualsWithDelta(100000.0, (float) $depositLog->amount, 0.001);
        $this->assertEqualsWithDelta(5000.0, (float) $depositLog->beginning_balance, 0.001);
        $this->assertEqualsWithDelta(105000.0, (float) $depositLog->last_balance, 0.001);
        $this->assertSame('Deposit #'.$deposit->id.'.', $depositLog->description);
        $this->assertNotNull($depositLog->created_at);

        $referralLog = DB::table('log_balance_usage')
            ->where('user_id', $referrerId)
            ->where('category', 'refferal')
            ->first();
        $this->assertNotNull($referralLog);
        $this->assertSame('plus', $referralLog->type);
        $this->assertEqualsWithDelta(10000.0, (float) $referralLog->amount, 0.001);
        $this->assertEqualsWithDelta(20000.0, (float) $referralLog->beginning_balance, 0.001);
        $this->assertEqualsWithDelta(30000.0, (float) $referralLog->last_balance, 0.001);
        $this->assertSame('Bonus refferal dari #'.self::USER_PREFIX.'target.', $referralLog->description);
        $this->assertNotNull($referralLog->created_at);

        $this->assertSame(1, DB::table('log_balance_usage')->where('user_id', $targetId)->count());
        $this->assertSame(1, DB::table('log_balance_usage')->where('user_id', $referrerId)->count());
    }

    public function test_direct_deposit_returns_legacy_json_when_request_expects_json(): void
    {
        $targetId = $this->makeUser(self::USER_PREFIX.'json', 1000.0);
        $methodId = $this->makeMethod(self::METHOD_PREFIX.' JSON', 'direct', 1);
        $this->setBonusPercent(10);

        $response = $this->controller()->store($this->storeRequest([
            'user' => $targetId,
            'deposit_method' => $methodId,
            'amount' => 25000,
        ], ['HTTP_ACCEPT' => 'application/json']));

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'result' => true,
            'type' => 'alert',
            'msg' => 'Pengguna: '.self::USER_PREFIX.'json - Jumlah: Rp 25.000',
            'redirect_url' => url('/admin/deposit/direct'),
        ], $response->getData(true));

        $deposit = DB::table('deposit')->where('user_id', $targetId)->first();
        $this->assertNotNull($deposit);
        $this->assertSame('Success', $deposit->status);
        $this->assertEqualsWithDelta(25000.0, (float) $deposit->amount, 0.001);
        $this->assertEqualsWithDelta(25000.0, (float) $deposit->balance, 0.001);
        $this->assertEqualsWithDelta(26000.0, $this->userBalance($targetId), 0.001);

        $this->assertSame(1, DB::table('log_balance_usage')->where('user_id', $targetId)->count());
        $this->assertSame(
            0,
            DB::table('log_balance_usage')
                ->where('user_id', $targetId)
                ->where('category', 'refferal')
                ->count(),
        );
    }

    public function test_index_renders_direct_page_with_safe_users_and_active_direct_methods(): void
    {
        $targetId = $this->makeUser(self::USER_PREFIX.'index_a', 1234.0);
        $otherId = $this->makeUser(self::USER_PREFIX.'index_b', 5678.0);
        $activeMethodId = $this->makeMethod(self::METHOD_PREFIX.' Active', 'direct', 1);
        $inactiveMethodId = $this->makeMethod(self::METHOD_PREFIX.' Inactive', 'direct', 0);
        $autoMethodId = $this->makeMethod(self::METHOD_PREFIX.' Auto', 'auto', 1);

        $request = Request::create('/admin/deposit/direct', 'GET', [], [], [], [
            'HTTP_X_INERTIA' => 'true',
        ]);
        $inertia = $this->controller()->index($request);

        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('admin/deposits/Direct', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertArrayHasKey('users', $props);
        $this->assertArrayHasKey('depositMethods', $props);
        $this->assertIsArray($props['users']);
        $this->assertIsArray($props['depositMethods']);

        $usersById = collect($props['users'])->keyBy('id');
        $this->assertArrayHasKey($targetId, $usersById->all());
        $this->assertArrayHasKey($otherId, $usersById->all());

        $targetRow = $usersById->get($targetId);
        $this->assertSame(self::USER_PREFIX.'index_a', $targetRow['username']);
        $this->assertSame('ZZ Direct Deposit Test User', $targetRow['full_name']);
        $this->assertEqualsWithDelta(1234.0, (float) $targetRow['balance'], 0.001);

        $sensitiveKeys = ['password', 'pin', 'api_key', 'verification_key', 'log_token', 'token', 'remember_token'];
        foreach ([$targetRow, $usersById->get($otherId)] as $userRow) {
            foreach ($sensitiveKeys as $key) {
                $this->assertArrayNotHasKey($key, $userRow, 'Users prop must not expose '.$key.'.');
            }
        }

        $methodIds = array_map(
            static fn (array $method): int => (int) $method['id'],
            $props['depositMethods'],
        );
        $this->assertContains($activeMethodId, $methodIds);
        $this->assertNotContains($inactiveMethodId, $methodIds);
        $this->assertNotContains($autoMethodId, $methodIds);

        foreach ($props['depositMethods'] as $methodRow) {
            $this->assertSame(['id', 'name'], array_keys($methodRow));
        }
    }

    public function test_validation_failures_do_not_create_deposit_or_move_balance(): void
    {
        $targetId = $this->makeUser(self::USER_PREFIX.'invalid_target', 5000.0);
        $referrerId = $this->makeUser(self::USER_PREFIX.'invalid_referrer', 20000.0);
        $activeMethodId = $this->makeMethod(self::METHOD_PREFIX.' Active', 'direct', 1);
        $inactiveMethodId = $this->makeMethod(self::METHOD_PREFIX.' Inactive', 'direct', 0);
        $autoMethodId = $this->makeMethod(self::METHOD_PREFIX.' Auto', 'auto', 1);
        $this->makeReferral($targetId, $referrerId);
        $this->setBonusPercent(10);

        $cases = [
            [
                'payload' => ['user' => 999999999, 'deposit_method' => $activeMethodId, 'amount' => 100000],
                'field' => 'user',
                'message' => 'Pengguna tidak di temukan.',
            ],
            [
                'payload' => ['user' => $targetId, 'deposit_method' => 999999999, 'amount' => 100000],
                'field' => 'deposit_method',
                'message' => 'Metode Deposit tidak tersedia.',
            ],
            [
                'payload' => ['user' => $targetId, 'deposit_method' => $inactiveMethodId, 'amount' => 100000],
                'field' => 'deposit_method',
                'message' => 'Metode Deposit tidak tersedia.',
            ],
            [
                'payload' => ['user' => $targetId, 'deposit_method' => $autoMethodId, 'amount' => 100000],
                'field' => 'deposit_method',
                'message' => 'Metode Deposit tidak tersedia.',
            ],
            [
                'payload' => ['user' => $targetId, 'deposit_method' => $activeMethodId, 'amount' => 0],
                'field' => 'amount',
                'message' => 'Jumlah harus lebih dari 0.',
            ],
            [
                'payload' => ['user' => $targetId, 'deposit_method' => $activeMethodId, 'amount' => -1000],
                'field' => 'amount',
                'message' => 'Jumlah harus lebih dari 0.',
            ],
            [
                'payload' => ['user' => $targetId, 'deposit_method' => $activeMethodId, 'amount' => ''],
                'field' => 'amount',
                'message' => 'Jumlah wajib diisi.',
            ],
        ];

        foreach ($cases as $case) {
            $this->assertValidationFails($this->storeRequest($case['payload']), $case['field'], $case['message']);

            $this->assertSame(0, DB::table('deposit')->where('user_id', $targetId)->count());
            $this->assertEqualsWithDelta(5000.0, $this->userBalance($targetId), 0.001);
            $this->assertEqualsWithDelta(20000.0, $this->userBalance($referrerId), 0.001);
            $this->assertSame(
                0,
                DB::table('log_balance_usage')->whereIn('user_id', [$targetId, $referrerId])->count(),
            );
        }
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    private function controller(): DirectDepositController
    {
        return new DirectDepositController;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $server
     */
    private function storeRequest(array $payload, array $server = []): Request
    {
        return Request::create('/admin/deposit/direct', 'POST', $payload, [], [], $server);
    }

    private function assertValidationFails(Request $request, string $field, string $message): void
    {
        try {
            $this->controller()->store($request);
            $this->fail('Expected ValidationException for field '.$field);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $this->assertArrayHasKey($field, $errors);
            $this->assertContains($message, $errors[$field], 'Unexpected validation message for '.$field);
        }
    }

    private function makeOwnerAdmin(): Admin
    {
        DB::table('admin')->insert([
            'username' => self::ADMIN_USERNAME,
            'password' => Hash::make(self::PASSWORD),
            'full_name' => 'ZZ Direct Deposit Test Owner',
            'level' => 'owner',
        ]);

        return Admin::query()->where('username', self::ADMIN_USERNAME)->firstOrFail();
    }

    private function makeUser(string $username, float $balance): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(self::PASSWORD),
            'full_name' => 'ZZ Direct Deposit Test User',
            'email' => $username.'@example.invalid',
            'balance' => $balance,
            'level' => 'Member',
            'status' => 1,
            'api_key' => '',
            'whatsapp_number' => null,
            'pin' => 0,
            'is_verif' => 0,
            'created_at' => $now,
            'updated_at' => $now,
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
            'whitelist_ip' => '',
        ]);
    }

    private function makeMethod(string $name, string $type = 'direct', int $status = 1): int
    {
        return (int) DB::table('deposit_method')->insertGetId([
            'image' => null,
            'name' => $name,
            'type' => $type,
            'category' => 'bank',
            'rate' => 1.0,
            'description' => 'ZZ Direct Deposit Test',
            'min_deposit' => 1.0,
            'payment_gateway' => null,
            'payment_gateway_code' => null,
            'status' => $status,
        ]);
    }

    private function makeReferral(int $targetUserId, int $referrerUserId): void
    {
        $now = now()->format('Y-m-d H:i:s');

        DB::table('user_refferal')->insert([
            'user_id' => $referrerUserId,
            'user_refferal_id' => $targetUserId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function userBalance(int $userId): float
    {
        return (float) DB::table('user')->where('id', $userId)->value('balance');
    }

    private function setBonusPercent(int $percent): void
    {
        if ($this->bonusConfigRowExisted) {
            DB::table('website_config')
                ->where('name', 'bonus_refferal')
                ->update(['value' => (string) $percent]);

            return;
        }

        DB::table('website_config')->insert([
            'name' => 'bonus_refferal',
            'value' => (string) $percent,
        ]);
    }

    private function restoreBonusConfig(): void
    {
        if (! $this->bonusConfigSnapshotTaken) {
            return;
        }

        if ($this->bonusConfigRowExisted) {
            DB::table('website_config')
                ->where('name', 'bonus_refferal')
                ->update(['value' => $this->bonusConfigOriginalValue]);
        } else {
            DB::table('website_config')
                ->where('name', 'bonus_refferal')
                ->delete();
        }

        $this->bonusConfigSnapshotTaken = false;
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')->where('username', 'like', self::USER_PREFIX.'%')->pluck('id');
        $methodIds = DB::table('deposit_method')->where('name', 'like', self::METHOD_PREFIX.'%')->pluck('id');

        $depositIds = collect();
        if ($userIds->isNotEmpty()) {
            $depositIds = $depositIds->merge(
                DB::table('deposit')->whereIn('user_id', $userIds)->pluck('id'),
            );
        }
        if ($methodIds->isNotEmpty()) {
            $depositIds = $depositIds->merge(
                DB::table('deposit')->whereIn('deposit_method_id', $methodIds)->pluck('id'),
            );
        }
        $depositIds = $depositIds->unique()->values();

        if ($userIds->isNotEmpty()) {
            DB::table('user_refferal')
                ->where(function ($query) use ($userIds, $depositIds) {
                    $query->whereIn('user_id', $userIds)
                        ->orWhereIn('user_refferal_id', $userIds);

                    if ($depositIds->isNotEmpty()) {
                        $query->orWhereIn('user_refferal_id', $depositIds);
                    }
                })
                ->delete();
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        } elseif ($depositIds->isNotEmpty()) {
            DB::table('user_refferal')->whereIn('user_refferal_id', $depositIds)->delete();
        }

        if ($depositIds->isNotEmpty()) {
            DB::table('deposit')->whereIn('id', $depositIds)->delete();
        }
        if ($userIds->isNotEmpty()) {
            DB::table('user')->whereIn('id', $userIds)->delete();
        }
        if ($methodIds->isNotEmpty()) {
            DB::table('deposit_method')->whereIn('id', $methodIds)->delete();
        }

        DB::table('admin')->where('username', self::ADMIN_USERNAME)->delete();
    }
}
