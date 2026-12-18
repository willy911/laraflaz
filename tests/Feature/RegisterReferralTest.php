<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Uji dukungan pendaftaran via link referral.
 *
 * Mekanisme CI (`request/Auth.php register($refferal)` setelah insert user):
 *   $user_refferal = user_model->get_row(['username' => $refferal]);
 *   if ($user_refferal) user_refferal_model->insert([
 *       'user_id'           => $user_refferal->id, // pemilik link referral
 *       'user_refferal_id'  => $insert_user,       // user yang BARU terdaftar
 *       'created_at'        => now,
 *   ]);
 * Referral tidak ditemukan -> sesi registrasi tetap berhasil, tanpa baris
 * user_refferal. Level/status user baru tidak berubah karena referral
 * (CI selalu status=1, tanpa kolom level eksplisit di data_input).
 * Deviasi atas perintah brief: CI tanpa cek status referrer, di sini
 * referrer valid disyaratkan status=1; nonaktif diperlakukan seperti
 * tak dikenal (tetap daftar, tanpa relasi, prop referrer null).
 *
 * WAJIB DB_DATABASE=fp_test_dev — test membuat user disposable berawalan
 * "zzref" dan membersihkannya TOTAL (user_refferal lalu user) di tearDown.
 * Route /register/{refferal} belum di-wiring unit ini, jadi referral
 * dikirim sebagai input form `refferal` (kontrak controller yang sama:
 * route param `refferal` atau input `refferal`).
 */
class RegisterReferralTest extends TestCase
{
    private const TEST_PASSWORD = 'RefReferral!2026';

    private const REFERRER = 'zzrefupl';

    private const INACTIVE_REFERRER = 'zzrefnon';

    private const NEW_VALID = 'zzrefnew1';

    private const NEW_INACTIVE = 'zzrefbad2';

    private const NEW_UNKNOWN = 'zzrefbad1';

    private const NEW_NONE = 'zzrefno01';

    private const UNKNOWN_REFERRAL = 'zznotfound';

    private bool $databaseGuardPassed = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Register referral tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'user_refferal'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Register referral tests require the fp_test_dev '.$table.' table.');
            }
        }

        $this->databaseGuardPassed = true;

        $this->cleanupDisposableData();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->databaseGuardPassed) {
                $usernames = [self::REFERRER, self::INACTIVE_REFERRER, self::NEW_VALID, self::NEW_INACTIVE, self::NEW_UNKNOWN, self::NEW_NONE];
                $idsBeforeCleanup = DB::table('user')->whereIn('username', $usernames)->pluck('id')->all();
                $cleanupError = null;

                try {
                    $this->cleanupDisposableData();
                } catch (\Throwable $e) {
                    $cleanupError = $e;
                }

                $this->assertNoTestRowsRemain($idsBeforeCleanup);

                if ($cleanupError !== null) {
                    $this->fail('Cleanup data test gagal: '.$cleanupError->getMessage());
                }
            }
        } finally {
            $this->databaseGuardPassed = false;
            parent::tearDown();
        }
    }

    public function test_register_with_valid_referral_records_user_refferal_row_like_ci(): void
    {
        $referrerId = $this->makeReferrer(self::REFERRER, 1);

        $this->postRegister(self::NEW_VALID, self::REFERRER, '6281200000001')
            ->assertRedirect('/login')
            ->assertSessionHas('responseSuccess', 'Registrasi berhasil! Silahkan login.');

        $this->assertGuest('web');
        $this->assertDatabaseHas('user', [
            'username' => self::NEW_VALID,
            'email' => self::NEW_VALID.'@example.test',
            'level' => 'Member',
            'status' => 1,
        ]);

        $newUserId = $this->userId(self::NEW_VALID);
        $this->assertGreaterThan(0, $newUserId);

        // Baris PERSIS yang ditulis CI: user_id=referrer, user_refferal_id=user baru.
        $this->assertDatabaseHas('user_refferal', [
            'user_id' => $referrerId,
            'user_refferal_id' => $newUserId,
        ]);

        $row = DB::table('user_refferal')
            ->where('user_id', $referrerId)
            ->where('user_refferal_id', $newUserId)
            ->first();
        $this->assertNotNull($row);
        $this->assertNotEmpty($row->created_at);
    }

    public function test_register_with_unknown_referral_still_registers_without_referral_row(): void
    {
        $this->postRegister(self::NEW_UNKNOWN, self::UNKNOWN_REFERRAL, '6281200000002')
            ->assertRedirect('/login')
            ->assertSessionHas('responseSuccess', 'Registrasi berhasil! Silahkan login.');

        $this->assertGuest('web');
        $this->assertDatabaseHas('user', [
            'username' => self::NEW_UNKNOWN,
            'email' => self::NEW_UNKNOWN.'@example.test',
        ]);

        $newUserId = $this->userId(self::NEW_UNKNOWN);
        $this->assertDatabaseMissing('user_refferal', [
            'user_refferal_id' => $newUserId,
        ]);
    }

    public function test_register_with_inactive_referral_registers_without_referral_row(): void
    {
        $inactiveId = $this->makeReferrer(self::INACTIVE_REFERRER, 0);

        $this->postRegister(self::NEW_INACTIVE, self::INACTIVE_REFERRER, '6281200000004')
            ->assertRedirect('/login')
            ->assertSessionHas('responseSuccess', 'Registrasi berhasil! Silahkan login.');

        $newUserId = $this->userId(self::NEW_INACTIVE);
        $this->assertDatabaseMissing('user_refferal', [
            'user_id' => $inactiveId,
            'user_refferal_id' => $newUserId,
        ]);
    }

    public function test_register_without_referral_still_succeeds(): void
    {
        $this->postRegister(self::NEW_NONE, null, '6281200000003')
            ->assertRedirect('/login')
            ->assertSessionHas('responseSuccess', 'Registrasi berhasil! Silahkan login.');

        $this->assertGuest('web');
        $this->assertDatabaseHas('user', [
            'username' => self::NEW_NONE,
            'email' => self::NEW_NONE.'@example.test',
        ]);

        $newUserId = $this->userId(self::NEW_NONE);
        $this->assertDatabaseMissing('user_refferal', [
            'user_refferal_id' => $newUserId,
        ]);
    }

    public function test_show_register_passes_referrer_prop_only_when_valid(): void
    {
        $this->makeReferrer(self::REFERRER, 1);

        $this->get('/register?refferal='.self::REFERRER)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/register')
                ->where('referrer', self::REFERRER));

        $this->get('/register?refferal='.self::UNKNOWN_REFERRAL)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/register')
                ->where('referrer', null));

        $this->makeReferrer(self::INACTIVE_REFERRER, 0);

        $this->get('/register?refferal='.self::INACTIVE_REFERRER)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/register')
                ->where('referrer', null));

        $this->get('/register')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/register')
                ->where('referrer', null));
    }

    private function postRegister(string $username, ?string $refferal, string $whatsapp): TestResponse
    {
        $payload = [
            'email' => $username.'@example.test',
            'full_name' => 'Register Referral Test',
            'username' => $username,
            'whatsapp_number' => $whatsapp,
            'password' => self::TEST_PASSWORD,
            'password_confirmation' => self::TEST_PASSWORD,
        ];

        if ($refferal !== null) {
            $payload['refferal'] = $refferal;
        }

        return $this->post('/register', $payload);
    }

    private function makeReferrer(string $username, int $status): int
    {
        return (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(16)),
            'full_name' => ucfirst($username),
            'email' => $username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => $status,
            'api_key' => Str::random(32),
            'verification_key' => Str::random(40),
            'is_verif' => 1,
            'pin' => 0,
            'whitelist_ip' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function userId(string $username): int
    {
        return (int) DB::table('user')->where('username', $username)->value('id');
    }

    private function cleanupDisposableData(): void
    {
        $usernames = [self::REFERRER, self::INACTIVE_REFERRER, self::NEW_VALID, self::NEW_INACTIVE, self::NEW_UNKNOWN, self::NEW_NONE];
        $ids = DB::table('user')->whereIn('username', $usernames)->pluck('id')->all();

        if ($ids !== []) {
            DB::table('user_refferal')->whereIn('user_id', $ids)->delete();
            DB::table('user_refferal')->whereIn('user_refferal_id', $ids)->delete();
            DB::table('user')->whereIn('id', $ids)->delete();
        }
    }

    private function assertNoTestRowsRemain(array $idsBeforeCleanup): void
    {
        $usernames = [self::REFERRER, self::INACTIVE_REFERRER, self::NEW_VALID, self::NEW_INACTIVE, self::NEW_UNKNOWN, self::NEW_NONE];

        $this->assertSame(0, DB::table('user')->whereIn('username', $usernames)->count());

        $this->assertSame(
            0,
            DB::table('user_refferal')
                ->whereIn('user_id', $idsBeforeCleanup ?: [0])
                ->orWhereIn('user_refferal_id', $idsBeforeCleanup ?: [0])
                ->count()
        );
    }
}
