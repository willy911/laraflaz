<?php

namespace Tests\Feature;

use App\Http\Controllers\User\StaffController;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji porting Staff CI (add_user, balance_transfer, refferal) dengan
 * memanggil controller langsung. WAJIB DB_DATABASE=fp_test_dev — test
 * membuat user disposable berawalan "zz_" dan selalu membersihkannya
 * (log_balance_usage, deposit, user_refferal, user) di tearDown,
 * termasuk saat test gagal.
 */
class StaffReferralTest extends TestCase
{
    private const SENDER = 'zz_staff_test';

    private const RECEIVER = 'zz_staff_recv';

    private const NEW_STAFF = 'zzstaffnew';

    private const REFERRED = 'zzstaffref';

    private const REFERRER = 'zzstaffupl';

    private User $sender;

    private User $receiver;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Staff/referral tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupDisposableData();

        // Sender harus staff (bukan Member) — CI memblokir Member.
        $this->sender = $this->makeUser(self::SENDER, 'Reseller', 50000);
        $this->receiver = $this->makeUser(self::RECEIVER, 'Member', 1000);

        $this->actingAs($this->sender, 'web');
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_balance_transfer_moves_balance_exactly_and_writes_two_logs(): void
    {
        $amount = 10000;

        $response = app(StaffController::class)->balanceTransfer(
            $this->makeRequest('POST', '/staff/balance-transfer', [
                'username' => self::RECEIVER,
                'amount' => $amount,
            ])
        );

        $this->assertInstanceOf(RedirectResponse::class, $response);

        $this->assertSame(40000.0, (float) DB::table('user')->where('id', $this->sender->id)->value('balance'));
        $this->assertSame(11000.0, (float) DB::table('user')->where('id', $this->receiver->id)->value('balance'));

        $logs = DB::table('log_balance_usage')
            ->whereIn('user_id', [$this->sender->id, $this->receiver->id])
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $logs, 'Transfer must write exactly two balance logs.');

        $senderLog = $logs->firstWhere('user_id', $this->sender->id);
        $receiverLog = $logs->firstWhere('user_id', $this->receiver->id);

        $this->assertNotNull($senderLog);
        $this->assertNotNull($receiverLog);

        $this->assertSame('minus', $senderLog->type);
        $this->assertSame('balance transfer', $senderLog->category);
        $this->assertSame(50000.0, (float) $senderLog->beginning_balance);
        $this->assertSame(40000.0, (float) $senderLog->last_balance);

        $this->assertSame('plus', $receiverLog->type);
        $this->assertSame('deposit', $receiverLog->category);
        $this->assertSame(1000.0, (float) $receiverLog->beginning_balance);
        $this->assertSame(11000.0, (float) $receiverLog->last_balance);
    }

    public function test_balance_transfer_above_balance_is_rejected_without_changing_balance(): void
    {
        try {
            app(StaffController::class)->balanceTransfer(
                $this->makeRequest('POST', '/staff/balance-transfer', [
                    'username' => self::RECEIVER,
                    'amount' => 100000,
                ])
            );
            $this->fail('Transfer above balance must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertSame(50000.0, (float) DB::table('user')->where('id', $this->sender->id)->value('balance'));
        $this->assertSame(1000.0, (float) DB::table('user')->where('id', $this->receiver->id)->value('balance'));
        $this->assertSame(
            0,
            DB::table('log_balance_usage')
                ->whereIn('user_id', [$this->sender->id, $this->receiver->id])
                ->count(),
            'Failed transfer must not write balance logs.'
        );
    }

    public function test_balance_transfer_to_self_is_rejected(): void
    {
        try {
            app(StaffController::class)->balanceTransfer(
                $this->makeRequest('POST', '/staff/balance-transfer', [
                    'username' => self::SENDER,
                    'amount' => 1000,
                ])
            );
            $this->fail('Self transfer must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('username', $e->errors());
        }

        $this->assertSame(50000.0, (float) DB::table('user')->where('id', $this->sender->id)->value('balance'));
    }

    public function test_add_user_creates_staff_member_with_referral_relation(): void
    {
        $response = app(StaffController::class)->addUser(
            $this->makeRequest('POST', '/staff/users', [
                'email' => 'zzstaffnew@example.test',
                'full_name' => 'ZZ Staff New',
                'username' => self::NEW_STAFF,
                'password' => 'secret123',
                'level' => 'Member',
            ])
        );

        $this->assertInstanceOf(RedirectResponse::class, $response);

        $created = User::query()->where('username', self::NEW_STAFF)->first();
        $this->assertNotNull($created, 'New staff user must be created.');
        $this->assertSame('Member', $created->level);
        $this->assertSame(0.0, (float) $created->balance);
        $this->assertSame(1, (int) $created->status);
        $this->assertTrue(Hash::check('secret123', (string) $created->password));

        // Level Member tidak berbayar, saldo pengirim tetap.
        $this->assertSame(50000.0, (float) DB::table('user')->where('id', $this->sender->id)->value('balance'));

        $this->assertTrue(
            DB::table('user_refferal')
                ->where('user_id', $this->sender->id)
                ->where('user_refferal_id', $created->id)
                ->exists(),
            'Referral relation parent -> new user must be recorded.'
        );

        $this->assertTrue(
            DB::table('log_balance_usage')
                ->where('user_id', $this->sender->id)
                ->where('category', 'add user')
                ->exists(),
            'Add user must be logged like CI.'
        );
    }

    public function test_referral_page_contains_own_code_and_referral_list(): void
    {
        $referred = $this->makeUser(self::REFERRED, 'Member', 0);

        DB::table('user_refferal')->insert([
            'user_id' => $this->sender->id,
            'user_refferal_id' => $referred->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $request = $this->makeRequest('GET', '/staff/referral');

        $inertia = app(StaffController::class)->referral($request);
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $props = $this->inertiaProps($inertia, $request);

        $this->assertSame(self::SENDER, $props['referral_code'] ?? null, 'Referral page must expose own code.');
        $this->assertStringContainsString(self::SENDER, (string) ($props['referral_url'] ?? ''));

        $rows = $props['referrals']['data'] ?? [];
        $this->assertIsArray($rows);
        $this->assertSame(self::REFERRED, $rows[0]['username'] ?? null);

        foreach (['password', 'api_key', 'token', 'verification_key'] as $sensitive) {
            $this->assertArrayNotHasKey($sensitive, $rows[0] ?? [], "Referral row must not expose {$sensitive}.");
        }
    }

    public function test_balance_transfer_credits_referral_bonus_to_recipient_upline(): void
    {
        $percent = (int) (DB::table('website_config')->where('name', 'bonus_refferal')->value('value') ?? 0);

        if ($percent <= 0) {
            $this->markTestSkipped('bonus_refferal must be > 0 to test referral bonus.');
        }

        $referrer = $this->makeUser(self::REFERRER, 'Member', 0);

        DB::table('user_refferal')->insert([
            'user_id' => $referrer->id,
            'user_refferal_id' => $this->receiver->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $amount = 10000;
        $expectedBonus = $amount * $percent / 100;

        app(StaffController::class)->balanceTransfer(
            $this->makeRequest('POST', '/staff/balance-transfer', [
                'username' => self::RECEIVER,
                'amount' => $amount,
            ])
        );

        $this->assertSame(
            (float) $expectedBonus,
            (float) DB::table('user')->where('id', $referrer->id)->value('balance'),
            'Upline must receive bonus_refferal percent of the transfer.'
        );

        $bonusLog = DB::table('log_balance_usage')
            ->where('user_id', $referrer->id)
            ->where('category', 'refferal')
            ->first();

        $this->assertNotNull($bonusLog, 'Referral bonus must be logged.');
        $this->assertSame('plus', $bonusLog->type);
        $this->assertSame((float) $expectedBonus, (float) $bonusLog->amount);
    }

    private function makeRequest(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters, server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn (): User => $this->sender);

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function inertiaProps(InertiaResponse $inertia, Request $request): array
    {
        $payload = $inertia->toResponse($request)->getData(true);

        return is_array($payload['props'] ?? null) ? $payload['props'] : [];
    }

    private function makeUser(string $username, string $level, float $balance): User
    {
        $id = DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(16)),
            'full_name' => ucfirst($username),
            'email' => $username.'@example.test',
            'balance' => $balance,
            'level' => $level,
            'status' => 1,
            'api_key' => Str::random(32),
            'verification_key' => Str::random(40),
            'is_verif' => 1,
            'pin' => 0,
            'whitelist_ip' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function cleanupDisposableData(): void
    {
        $usernames = [self::SENDER, self::RECEIVER, self::NEW_STAFF, self::REFERRED, self::REFERRER];
        $ids = DB::table('user')->whereIn('username', $usernames)->pluck('id')->all();

        if ($ids !== []) {
            DB::table('log_balance_usage')->whereIn('user_id', $ids)->delete();
            DB::table('deposit')->whereIn('user_id', $ids)->delete();
            DB::table('user_refferal')->whereIn('user_id', $ids)->delete();
            DB::table('user_refferal')->whereIn('user_refferal_id', $ids)->delete();
            DB::table('user')->whereIn('id', $ids)->delete();
        }
    }
}
