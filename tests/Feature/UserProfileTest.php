<?php

namespace Tests\Feature;

use App\Http\Controllers\User\PreferenceController;
use App\Http\Controllers\User\ProfileController;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji port User::setting(), User::mode(), User::layout(), dan
 * User::read_popup() lewat pemanggilan controller langsung (route web
 * belum diwiring unit ini).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev (cek env + DATABASE()
 * aktual). User disposable berprefix `zz_profile_test` dibuat per test dan
 * selalu dibersihkan bersama log_login_user/log_balance_usage miliknya di
 * tearDown, termasuk bila test gagal.
 *
 * Kontrak yang dikunci:
 *  - update() mengubah full_name/whatsapp_number (+ layout bila dikirim)
 *    hanya bila password saat ini benar (mirror CI password_verify);
 *    email/username readonly; password tidak pernah bocor ke props index.
 *  - updatePassword() wajib current_password benar; password lama salah
 *    tidak mengubah hash.
 *  - mode/layout/read_popup disimpan di kolom tabel `user`, bukan session.
 */
class UserProfileTest extends TestCase
{
    private const USERNAME_PREFIX = 'zz_profile_test';

    private const CURRENT_PASSWORD = 'OldProfilePass123';

    private ?User $user = null;

    private string $username = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('User profile tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'log_login_user', 'log_balance_usage', 'password_reset_tokens'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('User profile tests require the fp_test_dev '.$table.' table.');
            }
        }

        $this->cleanupDisposableData();
        $this->user = $this->makeTestUser();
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
            $this->username = '';
            parent::tearDown();
        }
    }

    public function test_index_exposes_safe_profile_and_own_logs_without_secrets(): void
    {
        $now = now()->toDateTimeString();

        DB::table('log_login_user')->insert([
            [
                'user_id' => $this->user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'ZZ Profile Test Agent 1',
                'created_at' => $now,
            ],
            [
                'user_id' => $this->user->id,
                'ip_address' => '127.0.0.2',
                'user_agent' => 'ZZ Profile Test Agent 2',
                'created_at' => $now,
            ],
        ]);

        DB::table('log_balance_usage')->insert([
            [
                'user_id' => $this->user->id,
                'type' => 'plus',
                'category' => 'deposit',
                'amount' => 10000,
                'beginning_balance' => 0,
                'last_balance' => 10000,
                'description' => 'ZZ Profile Test Deposit',
                'created_at' => $now,
            ],
            [
                'user_id' => $this->user->id,
                'type' => 'minus',
                'category' => 'place order',
                'amount' => 2500,
                'beginning_balance' => 10000,
                'last_balance' => 7500,
                'description' => 'ZZ Profile Test Order',
                'created_at' => $now,
            ],
        ]);

        $request = $this->makeRequest('GET', '/user/settings');
        $index = app(ProfileController::class)->index($request);

        $this->assertInstanceOf(InertiaResponse::class, $index);

        $props = $this->inertiaProps($index, $request);

        $this->assertArrayHasKey('profile', $props);
        $this->assertSame($this->username, $props['profile']['username']);
        $this->assertSame('ZZ Profile User', $props['profile']['full_name']);
        $this->assertCount(2, $props['loginLogs']);
        $this->assertCount(2, $props['balanceLogs']);
        $this->assertSame('127.0.0.2', $props['loginLogs'][0]['ip_address']);
        $this->assertSame('minus', $props['balanceLogs'][0]['type']);

        $forbidden = ['password', 'pin', 'api_key', 'token', 'log_token', 'verification_key', 'remember_token'];

        foreach ($forbidden as $key) {
            $this->assertArrayNotHasKey($key, $props['profile'], "Profile props must not expose {$key}.");
        }

        // Nilai hash/secret tidak boleh muncul mentah di payload mana pun.
        $encoded = json_encode($props, JSON_UNESCAPED_SLASHES) ?: '';
        $this->assertStringNotContainsString((string) $this->user->password, $encoded);
        $this->assertStringNotContainsString((string) $this->user->api_key, $encoded);
        $this->assertStringNotContainsString('zz-profile-pin-secret', $encoded);
        $this->assertStringNotContainsString('zz-profile-token', $encoded);

        // Profil hanya memuat 10 log terbaru milik sendiri (bukan user lain).
        $this->assertLessThanOrEqual(10, count($props['loginLogs']));
        $this->assertLessThanOrEqual(10, count($props['balanceLogs']));
    }

    public function test_update_profile_changes_db_requires_current_password_and_keeps_identity_readonly(): void
    {
        $controller = app(ProfileController::class);

        // Password salah: tidak ada yang berubah.
        $wrong = $controller->update($this->makeRequest('PUT', '/user/settings', [
            'full_name' => 'ZZ Nama Ditolak',
            'current_password' => 'password-salah',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $wrong);
        $this->assertSame('Password salah.', session('responseError'));
        $this->assertSame('ZZ Profile User', DB::table('user')->where('id', $this->user->id)->value('full_name'));

        // Sukses: full_name & whatsapp_number berubah; email/username diabaikan.
        $newWhatsapp = $this->uniqueWhatsappNumber();

        $response = $controller->update($this->makeRequest('PUT', '/user/settings', [
            'full_name' => 'ZZ Profile Updated',
            'whatsapp_number' => $newWhatsapp,
            'email' => 'zz-hacked@example.test',
            'username' => 'zz_hacked_username',
            'balance' => 999999,
            'level' => 'Owner',
            'current_password' => self::CURRENT_PASSWORD,
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('Informasi akun Anda berhasil diperbaharui.', session('responseSuccess'));

        $fresh = User::query()->findOrFail($this->user->id);
        $this->assertSame('ZZ Profile Updated', $fresh->full_name);
        $this->assertSame($newWhatsapp, $fresh->whatsapp_number);
        $this->assertSame($this->username, $fresh->username, 'Username must stay readonly (CI).');
        $this->assertSame($this->username.'@example.test', $fresh->email, 'Email must stay readonly (CI).');
        $this->assertSame(0.0, (float) $fresh->balance, 'Balance must not be updatable via profile.');
        $this->assertSame('Member', $fresh->level, 'Level must not be updatable via profile.');

        // whatsapp_number sudah tertaut akun lain -> ditolak.
        $other = $this->makeTestUser('zz_profile_test_other');
        DB::table('user')->where('id', $other->id)->update(['whatsapp_number' => $newWhatsapp]);

        try {
            try {
                $controller->update($this->makeRequest('PUT', '/user/settings', [
                    'full_name' => 'ZZ Profile Updated',
                    'whatsapp_number' => $newWhatsapp,
                    'current_password' => self::CURRENT_PASSWORD,
                ]));

                $this->fail('Duplicate whatsapp_number must be rejected by validation.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('whatsapp_number', $e->errors());
            }

            $this->assertSame(
                $newWhatsapp,
                DB::table('user')->where('id', $this->user->id)->value('whatsapp_number'),
                'Own whatsapp_number must stay unchanged after duplicate rejection.'
            );
            $this->assertSame(
                $newWhatsapp,
                DB::table('user')->where('id', $other->id)->value('whatsapp_number'),
                'Other user row must stay untouched.'
            );
        } finally {
            DB::table('user')->where('id', $other->id)->delete();
        }
    }

    public function test_update_password_requires_correct_current_password_and_updates_hash(): void
    {
        $controller = app(ProfileController::class);

        // Password lama salah: error & hash tidak berubah.
        $wrong = $controller->updatePassword($this->makeRequest('PUT', '/user/settings/password', [
            'current_password' => 'bukan-password-lama',
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $wrong);
        $this->assertSame('Password salah.', session('responseError'));

        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertSame('Password salah.', $errors->getBag('default')->first('current_password'));

        $unchanged = User::query()->findOrFail($this->user->id);
        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $unchanged->password));
        $this->assertFalse(Hash::check('NewPassword123', $unchanged->password));

        // Siapkan token legacy sentinel + baris reset broker aktif.
        DB::table('user')->where('id', $this->user->id)->update([
            'token' => 'zz-profile-token-2',
            'log_token' => 'zz-profile-token',
        ]);
        DB::table('password_reset_tokens')->insert([
            'email' => $this->user->email,
            'token' => Hash::make('zz-profile-reset-token'),
            'created_at' => now(),
        ]);

        // Password lama benar: hash baru tersimpan.
        $ok = $controller->updatePassword($this->makeRequest('PUT', '/user/settings/password', [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $ok);
        $this->assertSame('Password berhasil diubah.', session('responseSuccess'));

        $fresh = User::query()->findOrFail($this->user->id);
        $this->assertTrue(Hash::check('NewPassword123', $fresh->password));
        $this->assertFalse(Hash::check(self::CURRENT_PASSWORD, $fresh->password));
        $this->assertSame('', (string) $fresh->token);
        $this->assertSame('', (string) $fresh->log_token);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $this->user->email)->count());

        // Alias nama field CI: password (lama) + new_password + confirm_new_password.
        $alias = $controller->updatePassword($this->makeRequest('PUT', '/user/settings/password', [
            'password' => 'NewPassword123',
            'new_password' => 'AliasPassword123',
            'confirm_new_password' => 'AliasPassword123',
        ]));

        $this->assertInstanceOf(RedirectResponse::class, $alias);

        $afterAlias = User::query()->findOrFail($this->user->id);
        $this->assertTrue(Hash::check('AliasPassword123', $afterAlias->password));

        // Konfirmasi tidak cocok -> ditolak, hash tetap.
        try {
            $controller->updatePassword($this->makeRequest('PUT', '/user/settings/password', [
                'current_password' => 'AliasPassword123',
                'password' => 'FinalPassword123',
                'password_confirmation' => 'BedaPassword123',
            ]));

            $this->fail('Mismatched password confirmation must be rejected by validation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('password', $e->errors());
        }

        $this->assertTrue(Hash::check('AliasPassword123', User::query()->findOrFail($this->user->id)->password));
    }

    public function test_read_popup_mode_and_layout_are_persisted_on_user_row(): void
    {
        $controller = app(PreferenceController::class);

        $this->assertSame(0, (int) DB::table('user')->where('id', $this->user->id)->value('is_read_popup'));

        $popup = $controller->readPopup($this->makeRequest('POST', '/user/read-popup'));
        $this->assertInstanceOf(RedirectResponse::class, $popup);
        $this->assertSame(1, (int) DB::table('user')->where('id', $this->user->id)->value('is_read_popup'));

        $mode = $controller->mode($this->makeRequest('PUT', '/user/preferences/mode', ['mode' => 'true']));
        $this->assertInstanceOf(RedirectResponse::class, $mode);
        $this->assertSame('true', DB::table('user')->where('id', $this->user->id)->value('mode'));

        $layout = $controller->layout($this->makeRequest('PUT', '/user/preferences/layout', ['layout' => 'preset-5']));
        $this->assertInstanceOf(RedirectResponse::class, $layout);
        $this->assertSame('preset-5', DB::table('user')->where('id', $this->user->id)->value('layout'));

        // Nilai enum liar ditolak (CI langsung update; enum MySQL akan error).
        $invalid = $controller->layout($this->makeRequest('PUT', '/user/preferences/layout', ['layout' => 'preset-99']));
        $this->assertInstanceOf(RedirectResponse::class, $invalid);
        $this->assertSame('preset-5', DB::table('user')->where('id', $this->user->id)->value('layout'));
        $this->assertSame('Layout tidak valid.', session('responseError'));

        $invalidMode = $controller->mode($this->makeRequest('PUT', '/user/preferences/mode', ['mode' => 'gelap']));
        $this->assertInstanceOf(RedirectResponse::class, $invalidMode);
        $this->assertSame('true', DB::table('user')->where('id', $this->user->id)->value('mode'));
    }

    private function makeRequest(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters, [], [], [
            'HTTP_REFERER' => 'http://localhost/user/settings',
            'HTTP_X_INERTIA' => 'true',
        ]);

        $session = $this->app['session.store'];

        if (! $session->isStarted()) {
            $session->start();
        }

        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $this->user);
        $this->app->instance('request', $request);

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

    private function makeTestUser(?string $username = null): User
    {
        $this->username = $username ?? self::USERNAME_PREFIX.'_'.Str::lower(Str::random(8));
        $now = now()->toDateTimeString();

        $user = new User;
        $user->forceFill([
            'username' => $this->username,
            'password' => Hash::make(self::CURRENT_PASSWORD),
            'full_name' => 'ZZ Profile User',
            'email' => $this->username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => $this->uniqueWhatsappNumber(),
            'pin' => 0,
            'verification_key' => 'zz-profile-pin-secret',
            'is_verif' => 0,
            'log_token' => 'zz-profile-token',
            'token' => 'zz-profile-token-2',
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

        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->whereIn('email', $rows->pluck('email')->filter()->all())->delete();
        }

        DB::table('log_login_user')->whereIn('user_id', $ids)->delete();
        DB::table('log_balance_usage')->whereIn('user_id', $ids)->delete();
        DB::table('user')->whereIn('id', $ids)->delete();
    }
}
