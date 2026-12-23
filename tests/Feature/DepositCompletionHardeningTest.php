<?php

namespace Tests\Feature;

use App\Services\Payment\DepositCompletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Feature test kontrak ketat DepositCompletionService (T-03 + T-04).
 *
 * Diisolasi ke clone DB tulis `fp_test_dev`: test ini SKIP bila env proses
 * DB_DATABASE bukan fp_test_dev, dan MENGASSERT database terpilih sebelum
 * menulis apa pun — tidak pernah menulis ke database lain.
 *
 * Cakupan:
 *  - completeByReference dengan expectedAmount null ditolak.
 *  - completePendingByAmount: duplikat lokal ditolak, deposit gateway lain
 *    diabaikan, hanya satu deposit lokal yang boleh dikreditkan.
 *  - completePendingById: mengikat ke id deposit eksak.
 *  - completePendingGopayByReferences: expectedAmount null ditolak.
 *  - T-04: bonus referral masuk ke pemilik baris user_refferal dengan
 *    user_refferal_id = deposit.user_id, bukan user yang id-nya sama
 *    dengan deposit.id.
 *
 * Data disposable: user berusername `zz_depcomp_%`, deposit, log, dan baris
 * user_refferal terkait — semuanya dihapus pada setUp (sisa run sebelumnya)
 * dan tearDown. Nilai website_config.bonus_refferal di-snapshot dan
 * dipulihkan.
 */
class DepositCompletionHardeningTest extends TestCase
{
    private const USER_PREFIX = 'zz_depcomp_';

    private int $depositMethodId;

    private bool $bonusConfigSnapshotTaken = false;

    private bool $bonusConfigRowExisted = false;

    private ?string $bonusConfigOriginalValue = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('DepositCompletionHardeningTest requires process env DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
        $this->assertSame('fp_test_dev', DB::connection()->getDatabaseName());

        foreach (['user', 'deposit', 'deposit_method', 'website_config', 'user_refferal', 'log_balance_usage'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('DepositCompletionHardeningTest requires table '.$table.' in fp_test_dev.');
            }
        }

        DepositCompletionService::flushWebsiteConfigCache();
        $this->cleanupDisposableData();

        $methodId = DB::table('deposit_method')->min('id');

        if ($methodId === null) {
            $this->markTestSkipped('DepositCompletionHardeningTest requires at least one deposit_method row in fp_test_dev.');
        }

        $this->depositMethodId = (int) $methodId;
        $this->snapshotBonusConfig();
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

        DepositCompletionService::flushWebsiteConfigCache();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // (1) completeByReference: expectedAmount null ditolak
    // ------------------------------------------------------------------

    public function test_complete_by_reference_rejects_null_expected_amount(): void
    {
        $ownerId = $this->makeUser('zz_depcomp_null_ref', 1000.0);
        $amount = $this->uniqueAmount();
        $balance = (float) ($amount - 500);
        $reference = $this->uniqueReference();
        $depositId = $this->makeDeposit($ownerId, $reference, '', (float) $amount, $balance);

        $completed = $this->service()->completeByReference(
            $reference,
            '',
            '{"raw":"null-amount"}',
            null
        );

        $this->assertFalse($completed);

        $row = $this->depositRow($depositId);
        $this->assertSame('Pending', $row->status);
        $this->assertNull($row->payment_gateway_callback);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($ownerId), 0.001);
        $this->assertSame(0, $this->depositLogCount($ownerId));
    }

    // ------------------------------------------------------------------
    // (2) completePendingByAmount: dua deposit lokal -> ambigu, tanpa kredit
    // ------------------------------------------------------------------

    public function test_complete_pending_by_amount_rejects_duplicate_local_deposits(): void
    {
        $userA = $this->makeUser('zz_depcomp_dup_a', 1000.0);
        $userB = $this->makeUser('zz_depcomp_dup_b', 2000.0);
        $amount = $this->uniqueAmount();
        $depositA = $this->makeDeposit($userA, $this->uniqueReference(), '', (float) $amount, (float) ($amount - 500));
        $depositB = $this->makeDeposit($userB, $this->uniqueReference(), '', (float) $amount, (float) ($amount - 400));

        $completed = $this->service()->completePendingByAmount($amount, null);

        $this->assertNull($completed);
        $this->assertSame('Pending', $this->depositRow($depositA)->status);
        $this->assertSame('Pending', $this->depositRow($depositB)->status);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userA), 0.001);
        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userB), 0.001);
        $this->assertSame(0, $this->depositLogCount($userA));
        $this->assertSame(0, $this->depositLogCount($userB));
    }

    // ------------------------------------------------------------------
    // (3) completePendingByAmount: deposit gateway tripay diabaikan
    // ------------------------------------------------------------------

    public function test_complete_pending_by_amount_ignores_gateway_deposits(): void
    {
        $userId = $this->makeUser('zz_depcomp_tripay', 1000.0);
        $amount = $this->uniqueAmount();
        $depositId = $this->makeDeposit(
            $userId,
            $this->uniqueReference(),
            'tripay',
            (float) $amount,
            (float) ($amount - 500)
        );

        $completed = $this->service()->completePendingByAmount($amount, null);

        $this->assertNull($completed);
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));
    }

    // ------------------------------------------------------------------
    // (4) completePendingById: id eksak diselesaikan, deposit lain tetap
    // ------------------------------------------------------------------

    public function test_complete_pending_by_id_completes_exact_deposit_only(): void
    {
        $userA = $this->makeUser('zz_depcomp_byid_a', 1000.0);
        $userB = $this->makeUser('zz_depcomp_byid_b', 2000.0);
        $amount = $this->uniqueAmount();
        $balanceA = (float) ($amount - 500);
        $depositA = $this->makeDeposit($userA, $this->uniqueReference(), '', (float) $amount, $balanceA);
        $depositB = $this->makeDeposit($userB, $this->uniqueReference(), '', (float) $amount, (float) ($amount - 400));

        $completed = $this->service()->completePendingById($depositA, (float) $amount, '{"via":"id"}');

        $this->assertNotNull($completed);
        $this->assertSame($depositA, (int) $completed->id);
        $this->assertSame('Success', $completed->status);
        $this->assertSame('Success', $this->depositRow($depositA)->status);
        $this->assertSame('Pending', $this->depositRow($depositB)->status);

        $this->assertEqualsWithDelta(1000.0 + $balanceA, $this->userBalance($userA), 0.001);
        $this->assertEqualsWithDelta(2000.0, $this->userBalance($userB), 0.001);
        $this->assertSame(1, $this->depositLogCount($userA));
        $this->assertSame(0, $this->depositLogCount($userB));
    }

    // ------------------------------------------------------------------
    // (5) completePendingGopayByReferences: nominal null ditolak
    // ------------------------------------------------------------------

    public function test_complete_pending_gopay_by_references_requires_matching_amount(): void
    {
        $userId = $this->makeUser('zz_depcomp_gopay', 1000.0);
        $amount = $this->uniqueAmount();
        $balance = (float) ($amount - 500);
        $reference = $this->uniqueReference();
        $depositId = $this->makeDeposit($userId, $reference, 'gopay', (float) $amount, $balance);

        $rejected = $this->service()->completePendingGopayByReferences(
            [$reference],
            null,
            '{"raw":"null-amount"}'
        );

        $this->assertNull($rejected);
        $this->assertSame('Pending', $this->depositRow($depositId)->status);
        $this->assertEqualsWithDelta(1000.0, $this->userBalance($userId), 0.001);
        $this->assertSame(0, $this->depositLogCount($userId));

        $completed = $this->service()->completePendingGopayByReferences(
            [$reference],
            (float) $amount,
            '{"raw":"ok"}'
        );

        $this->assertNotNull($completed);
        $this->assertSame($depositId, (int) $completed->id);
        $this->assertSame('Success', $completed->status);

        $row = $this->depositRow($depositId);
        $this->assertSame('Success', $row->status);
        $this->assertSame('{"raw":"ok"}', $row->payment_gateway_callback);
        $this->assertEqualsWithDelta(1000.0 + $balance, $this->userBalance($userId), 0.001);
        $this->assertSame(1, $this->depositLogCount($userId));
    }

    // ------------------------------------------------------------------
    // (6) T-04: bonus referral dikunci ke deposit.user_id, bukan deposit.id
    // ------------------------------------------------------------------

    public function test_referral_bonus_goes_to_owner_referrer_not_user_with_deposit_id(): void
    {
        $ownerId = $this->makeUser('zz_depcomp_ref_owner', 1000.0);
        $referralUserId = $this->makeUser('zz_depcomp_ref_promoter', 2000.0);

        // Decoy: user yang id-nya akan sama dengan deposit.id, sekaligus
        // diberi baris user_refferal lama (user_refferal_id = deposit.id)
        // agar kunci lama akan mengkredit decoy.
        $maxUserId = (int) DB::table('user')->max('id');
        $maxDepositId = (int) DB::table('deposit')->max('id');
        $decoyId = max($maxUserId, $maxDepositId) + 1000 + random_int(0, 999);
        $decoyId = $this->makeUser('zz_depcomp_ref_decoy', 3000.0, $decoyId);

        $now = now()->format('Y-m-d H:i:s');

        // Kunci baru (T-04): user_refferal_id = deposit.user_id (owner).
        DB::table('user_refferal')->insert([
            'user_id' => $referralUserId,
            'user_refferal_id' => $ownerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Kunci lama (bug): user_refferal_id = deposit.id (= id decoy).
        DB::table('user_refferal')->insert([
            'user_id' => $decoyId,
            'user_refferal_id' => $decoyId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $amount = 100000.0;
        $balance = 90000.0;
        $reference = $this->uniqueReference();
        $depositId = $this->makeDeposit($ownerId, $reference, '', $amount, $balance, $decoyId);

        $this->assertSame($decoyId, $depositId, 'Sanity: deposit.id harus sama dengan id decoy.');
        $this->assertSame($ownerId, (int) DB::table('deposit')->where('id', $depositId)->value('user_id'));

        $this->setBonusPercent(10);

        $completed = $this->service()->completeByReference(
            $reference,
            '',
            '{"raw":"referral-fixed"}',
            $amount
        );

        $this->assertTrue($completed);

        $expectedBonus = $balance * 10 / 100; // 9000

        $this->assertEqualsWithDelta(1000.0 + $balance, $this->userBalance($ownerId), 0.001);
        $this->assertEqualsWithDelta(2000.0 + $expectedBonus, $this->userBalance($referralUserId), 0.001);
        $this->assertEqualsWithDelta(3000.0, $this->userBalance($decoyId), 0.001);

        $referralLog = DB::table('log_balance_usage')
            ->where('user_id', $referralUserId)
            ->where('category', 'refferal')
            ->first();

        $this->assertNotNull($referralLog);
        $this->assertSame('plus', $referralLog->type);
        $this->assertEqualsWithDelta($expectedBonus, (float) $referralLog->amount, 0.001);
        $this->assertEqualsWithDelta(2000.0, (float) $referralLog->beginning_balance, 0.001);
        $this->assertEqualsWithDelta(2000.0 + $expectedBonus, (float) $referralLog->last_balance, 0.001);
        $this->assertSame('Bonus refferal dari #zz_depcomp_ref_owner.', $referralLog->description);

        $decoyLogs = DB::table('log_balance_usage')->where('user_id', $decoyId)->count();
        $this->assertSame(0, $decoyLogs, 'Decoy (id = deposit.id) tidak boleh menerima bonus referral.');

        $ownerLog = DB::table('log_balance_usage')
            ->where('user_id', $ownerId)
            ->where('category', 'deposit')
            ->first();

        $this->assertNotNull($ownerLog);
        $this->assertEqualsWithDelta($balance, (float) $ownerLog->amount, 0.001);
        $this->assertSame('Deposit #'.$depositId.'.', $ownerLog->description);
        $this->assertSame(1, $this->depositLogCount($ownerId));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function service(): DepositCompletionService
    {
        return app(DepositCompletionService::class);
    }

    /**
     * Amount acak yang tidak dipakai deposit Pending mana pun di
     * fp_test_dev, agar penyelesaian hanya mengenai deposit disposable.
     */
    private function uniqueAmount(): int
    {
        for ($i = 0; $i < 50; $i++) {
            $amount = random_int(700000, 769999);

            $exists = DB::table('deposit')
                ->where('amount', $amount)
                ->where('status', 'Pending')
                ->exists();

            if (! $exists) {
                return $amount;
            }
        }

        $this->fail('Could not find an unused pending amount for DepositCompletionHardeningTest.');

        return 0;
    }

    private function uniqueReference(): string
    {
        return 'zzdepcomp_'.bin2hex(random_bytes(8));
    }

    private function makeUser(string $username, float $balance, ?int $explicitId = null): int
    {
        $now = now()->format('Y-m-d H:i:s');

        $data = [
            'username' => $username,
            'password' => 'disposable-test-password',
            'full_name' => 'ZZ Deposit Completion Test',
            'email' => $username.'@example.invalid',
            'balance' => $balance,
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
        ];

        if ($explicitId !== null) {
            $data['id'] = $explicitId;
            DB::table('user')->insert($data);

            return $explicitId;
        }

        return (int) DB::table('user')->insertGetId($data);
    }

    private function makeDeposit(
        int $userId,
        string $reference,
        ?string $gateway,
        float $amount,
        float $balance,
        ?int $explicitId = null
    ): int {
        $now = now()->format('Y-m-d H:i:s');

        $data = [
            'user_id' => $userId,
            'deposit_method_id' => $this->depositMethodId,
            'amount' => $amount,
            'balance' => $balance,
            'status' => 'Pending',
            'payment_gateway' => $gateway,
            'reference' => $reference,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($explicitId !== null) {
            $data['id'] = $explicitId;
            DB::table('deposit')->insert($data);

            return $explicitId;
        }

        return (int) DB::table('deposit')->insertGetId($data);
    }

    private function depositRow(int $depositId): object
    {
        $row = DB::table('deposit')->where('id', $depositId)->first();

        $this->assertNotNull($row);

        return $row;
    }

    private function userBalance(int $userId): float
    {
        return (float) DB::table('user')->where('id', $userId)->value('balance');
    }

    private function depositLogCount(int $userId): int
    {
        return (int) DB::table('log_balance_usage')
            ->where('user_id', $userId)
            ->where('type', 'plus')
            ->where('category', 'deposit')
            ->count();
    }

    private function snapshotBonusConfig(): void
    {
        $row = DB::table('website_config')->where('name', 'bonus_refferal')->first();

        $this->bonusConfigRowExisted = $row !== null;
        $this->bonusConfigOriginalValue = $row !== null && $row->value !== null
            ? (string) $row->value
            : null;
        $this->bonusConfigSnapshotTaken = true;
    }

    private function setBonusPercent(int $percent): void
    {
        if ($this->bonusConfigRowExisted) {
            DB::table('website_config')
                ->where('name', 'bonus_refferal')
                ->update(['value' => (string) $percent]);
        } else {
            DB::table('website_config')->insert([
                'name' => 'bonus_refferal',
                'value' => (string) $percent,
            ]);
        }

        DepositCompletionService::flushWebsiteConfigCache();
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
        DepositCompletionService::flushWebsiteConfigCache();
    }

    /**
     * Hapus total data disposable (user zz_depcomp_*, deposit, log, dan
     * baris user_refferal yang menyentuh user disposable) dari fp_test_dev.
     */
    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::USER_PREFIX.'%')
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        if (Schema::hasTable('user_refferal')) {
            DB::table('user_refferal')
                ->where(function ($query) use ($userIds) {
                    $query->whereIn('user_id', $userIds)
                        ->orWhereIn('user_refferal_id', $userIds);
                })
                ->delete();
        }

        DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();
        DB::table('deposit')->whereIn('user_id', $userIds)->delete();
        DB::table('user')->whereIn('id', $userIds)->delete();
    }
}
