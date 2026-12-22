<?php

namespace Tests\Feature;

use App\Http\Controllers\Ajax\LegacyAuthAjaxController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\User\ProfileController;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * S17 — perubahan/reset password wajib mencabut sesi user di tabel
 * `sessions` dan merotasi `remember_token`.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev. Semua user disposable
 * berawalan `zz_s17_test` dan selalu dibersihkan (sessions,
 * password_reset_tokens, user) di setUp/tearDown.
 *
 * Kontrak:
 *  - ganti password dari profil: sesi lain terhapus, sesi saat ini tetap,
 *    remember_token berubah, token/log_token dikosongkan.
 *  - reset password (web broker & legacy AJAX): SEMUA sesi user terhapus,
 *    remember_token berubah, token/log_token dikosongkan.
 *  - sesi user lain tidak pernah ikut terhapus.
 */
class PasswordSessionRevocationTest extends TestCase
{
    private const USERNAME_PREFIX = 'zz_s17_test';

    private const CURRENT_PASSWORD = 'OldS17Password123';

    private ?User $user = null;

    private ?User $otherUser = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('S17 session revocation tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'sessions', 'password_reset_tokens'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('S17 session revocation tests require the fp_test_dev '.$table.' table.');
            }
        }

        $this->cleanupDisposableData();
        $this->user = $this->makeTestUser();
        $this->otherUser = $this->makeTestUser();
        $this->actingAs($this->user, 'web');
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            $this->user = null;
            $this->otherUser = null;
            parent::tearDown();
        }
    }

    public function test_profile_password_change_revokes_other_sessions_but_keeps_current_and_rotates_remember_token(): void
    {
        $session = $this->ensureSessionStarted();
        $currentSessionId = $session->getId();
        $this->assertNotSame('', $currentSessionId);

        $this->insertSession($currentSessionId, $this->user->id);
        $this->insertSession('zz_s17_profile_other_a', $this->user->id);
        $this->insertSession('zz_s17_profile_other_b', $this->user->id);
        $this->insertSession('zz_s17_profile_other_user', $this->otherUser->id);

        DB::table('user')->where('id', $this->user->id)->update([
            'remember_token' => 'initial-remember-token-zz',
            'token' => 'zz-s17-profile-token',
            'log_token' => 'zz-s17-profile-log-token',
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => $this->user->email,
            'token' => Hash::make('zz-s17-profile-reset'),
            'created_at' => now(),
        ]);

        $response = app(ProfileController::class)->updatePassword($this->makeRequest('PUT', '/user/settings/password', [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => 'NewS17Password123',
            'password_confirmation' => 'NewS17Password123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('Password berhasil diubah.', session('responseSuccess'));

        $fresh = User::query()->findOrFail($this->user->id);
        $this->assertTrue(Hash::check('NewS17Password123', $fresh->password));
        $this->assertFalse(Hash::check(self::CURRENT_PASSWORD, $fresh->password));
        $this->assertNotSame('initial-remember-token-zz', $fresh->remember_token);
        $this->assertNotEmpty($fresh->remember_token);
        $this->assertSame('', (string) $fresh->token);
        $this->assertSame('', (string) $fresh->log_token);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $this->user->email)->count());

        $remaining = DB::table('sessions')->where('user_id', $this->user->id)->pluck('id')->all();
        $this->assertSame([$currentSessionId], $remaining, 'Hanya sesi saat ini yang boleh tetap ada.');
        $this->assertTrue(
            DB::table('sessions')->where('id', 'zz_s17_profile_other_user')->where('user_id', $this->otherUser->id)->exists(),
            'Sesi user lain tidak boleh ikut terhapus.'
        );
    }

    public function test_web_password_reset_revokes_all_sessions_and_rotates_remember_token(): void
    {
        $this->insertSession('zz_s17_web_reset_a', $this->user->id);
        $this->insertSession('zz_s17_web_reset_b', $this->user->id);
        $this->insertSession('zz_s17_web_reset_other_user', $this->otherUser->id);

        DB::table('user')->where('id', $this->user->id)->update([
            'remember_token' => 'initial-remember-token-zz',
            'token' => 'zz-s17-web-token',
            'log_token' => 'zz-s17-web-log-token',
        ]);

        $token = 'zz-s17-web-reset-token-'.Str::lower(Str::random(10));

        DB::table('password_reset_tokens')->insert([
            'email' => $this->user->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        $response = app(PasswordResetController::class)->reset($this->makeRequest('POST', '/reset-password', [
            'token' => $token,
            'email' => $this->user->email,
            'password' => 'NewS17Password123',
            'password_confirmation' => 'NewS17Password123',
        ], 'http://localhost/reset-password?token='.rawurlencode($token)
            .'&email='.rawurlencode($this->user->email)));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/login', (string) $response->headers->get('Location'));
        $this->assertSame('Reset password berhasil silahkan login.', session('responseSuccess'));

        $fresh = User::query()->findOrFail($this->user->id);
        $this->assertTrue(Hash::check('NewS17Password123', $fresh->password));
        $this->assertNotSame('initial-remember-token-zz', $fresh->remember_token);
        $this->assertNotEmpty($fresh->remember_token);
        $this->assertSame('', (string) $fresh->token);
        $this->assertSame('', (string) $fresh->log_token);

        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->user->id)->count(), 'Reset harus mencabut semua sesi user.');
        $this->assertTrue(
            DB::table('sessions')->where('id', 'zz_s17_web_reset_other_user')->where('user_id', $this->otherUser->id)->exists(),
            'Sesi user lain tidak boleh ikut terhapus.'
        );
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $this->user->email)->count());
    }

    public function test_legacy_ajax_password_reset_revokes_all_sessions_for_email_and_token_only_paths(): void
    {
        $controller = app(LegacyAuthAjaxController::class);

        // Jalur modern: email + token.
        $this->insertSession('zz_s17_ajax_reset_a', $this->user->id);
        $this->insertSession('zz_s17_ajax_reset_b', $this->user->id);
        $this->insertSession('zz_s17_ajax_reset_other_user', $this->otherUser->id);

        DB::table('user')->where('id', $this->user->id)->update([
            'remember_token' => 'initial-remember-token-zz',
            'token' => 'zz-s17-ajax-token',
            'log_token' => 'zz-s17-ajax-log-token',
        ]);

        $token = 'zz-s17-ajax-reset-token-'.Str::lower(Str::random(10));

        DB::table('password_reset_tokens')->insert([
            'email' => $this->user->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        $modern = $controller->resetPassword($this->makeRequest('POST', '/request/Auth/reset_password', [
            'email' => $this->user->email,
            'token' => $token,
            'password' => 'NewS17Password123',
            'confirm_password' => 'NewS17Password123',
        ]));

        $this->assertTrue($modern->getData(true)['result'], (string) $modern->getContent());
        $this->assertSame('Reset password berhasil silahkan login.', $modern->getData(true)['msg']);
        $this->assertSame(url('/auth/login'), $modern->getData(true)['redirect_url']);

        $afterModern = User::query()->findOrFail($this->user->id);
        $this->assertTrue(Hash::check('NewS17Password123', $afterModern->password));
        $this->assertNotSame('initial-remember-token-zz', $afterModern->remember_token);
        $this->assertNotEmpty($afterModern->remember_token);
        $this->assertSame('', (string) $afterModern->token);
        $this->assertSame('', (string) $afterModern->log_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->user->id)->count(), 'Reset legacy harus mencabut semua sesi user.');

        // Jalur legacy: token saja (tanpa email).
        $this->insertSession('zz_s17_ajax_token_only_a', $this->user->id);
        $this->insertSession('zz_s17_ajax_token_only_b', $this->user->id);

        $previousRemember = (string) $afterModern->remember_token;
        $tokenOnly = 'zz-s17-ajax-tokenonly-'.Str::lower(Str::random(10));

        DB::table('password_reset_tokens')->insert([
            'email' => $this->user->email,
            'token' => Hash::make($tokenOnly),
            'created_at' => now(),
        ]);

        $tokenResponse = $controller->resetPassword($this->makeRequest('POST', '/request/Auth/reset_password', [
            'token' => $tokenOnly,
            'password' => 'TokenOnlyS17Pass123',
            'confirm_password' => 'TokenOnlyS17Pass123',
        ]));

        $this->assertTrue($tokenResponse->getData(true)['result'], (string) $tokenResponse->getContent());
        $this->assertSame('Reset password berhasil silahkan login.', $tokenResponse->getData(true)['msg']);

        $afterTokenOnly = User::query()->findOrFail($this->user->id);
        $this->assertTrue(Hash::check('TokenOnlyS17Pass123', $afterTokenOnly->password));
        $this->assertNotSame($previousRemember, $afterTokenOnly->remember_token);
        $this->assertNotEmpty($afterTokenOnly->remember_token);
        $this->assertSame('', (string) $afterTokenOnly->token);
        $this->assertSame('', (string) $afterTokenOnly->log_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->user->id)->count(), 'Reset legacy token-only harus mencabut semua sesi user.');
        $this->assertTrue(
            DB::table('sessions')->where('id', 'zz_s17_ajax_reset_other_user')->where('user_id', $this->otherUser->id)->exists(),
            'Sesi user lain tidak boleh ikut terhapus.'
        );
    }

    private function ensureSessionStarted(): \Illuminate\Session\Store
    {
        $session = $this->app['session.store'];

        if (! $session->isStarted()) {
            $session->start();
        }

        return $session;
    }

    private function insertSession(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'ZZ S17 Test Agent',
            'payload' => base64_encode(serialize([])),
            'last_activity' => time(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function makeRequest(string $method, string $uri, array $parameters = [], ?string $referer = null): Request
    {
        $request = Request::create($uri, $method, $parameters, [], [], [
            'HTTP_REFERER' => $referer ?? 'http://localhost/user/settings',
        ]);

        $session = $this->ensureSessionStarted();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $this->user);
        $this->app->instance('request', $request);

        return $request;
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();
        $username = self::USERNAME_PREFIX.'_'.Str::lower(Str::random(8));

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make(self::CURRENT_PASSWORD),
            'full_name' => 'ZZ S17 User',
            'email' => $username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => $this->uniqueWhatsappNumber(),
            'pin' => 0,
            'verification_key' => 'zz-s17-pin',
            'is_verif' => 0,
            'whitelist_ip' => '',
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $user->save();

        return $user;
    }

    private function uniqueWhatsappNumber(): string
    {
        do {
            $number = '6287'.random_int(100000000, 999999999);
        } while (DB::table('user')->where('whatsapp_number', $number)->exists());

        return $number;
    }

    private function cleanupDisposableData(): void
    {
        $rows = DB::table('user')
            ->where('username', 'like', self::USERNAME_PREFIX.'%')
            ->get(['id', 'email']);

        if ($rows->isEmpty()) {
            return;
        }

        $ids = $rows->pluck('id');

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->whereIn('user_id', $ids)->delete();
        }

        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->whereIn('email', $rows->pluck('email')->filter()->all())->delete();
        }

        DB::table('user')->whereIn('id', $ids)->delete();
    }
}
