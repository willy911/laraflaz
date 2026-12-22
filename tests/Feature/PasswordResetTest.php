<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\PasswordResetController;
use App\Models\User;
use App\Notifications\ResetPasswordMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji PasswordResetController langsung (route web belum diwiring unit ini).
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev — tidak pernah menulis
 * ke database lain. User disposable `zz_forgot_test*` dibuat per test dan
 * selalu dibersihkan (password_reset_tokens + user) di tearDown, termasuk
 * bila test gagal.
 *
 * Keputusan anti-enumerasi: email dikenal maupun tak dikenal dibalas
 * respons generik yang sama ('Lupa password berhasil! Silakan cek email
 * anda.'); email tak dikenal tidak membuat token dan tidak mengirim
 * notification. Broker password_reset_tokens menghormati throttle 60 detik.
 */
class PasswordResetTest extends TestCase
{
    private const USERNAME_PREFIX = 'zz_forgot_test';

    private ?User $testUser = null;

    private string $testEmail = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Password reset tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'password_reset_tokens'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Password reset tests require the fp_test_dev '.$table.' table.');
            }
        }

        Notification::fake();

        $this->cleanupTestUsers();
        $this->testUser = $this->makeTestUser();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupTestUsers();
        } catch (\Throwable) {
            // Cleanup best-effort: jangan tutupi hasil test bila DB bermasalah.
            // Kebersihan data diverifikasi terpisah lewat count fp_test_dev.
        } finally {
            $this->testUser = null;
            $this->testEmail = '';
            parent::tearDown();
        }
    }

    public function test_send_reset_link_sends_notification_and_reset_succeeds_once(): void
    {
        $controller = app(PasswordResetController::class);

        $response = $controller->sendResetLink($this->postRequest(
            '/forgot-password',
            ['email' => $this->testEmail],
            'http://localhost/forgot-password',
        ));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));

        $capturedToken = null;
        $capturedUrl = null;

        Notification::assertSentTo(
            $this->testUser,
            ResetPasswordMail::class,
            function ($notification) use (&$capturedToken, &$capturedUrl) {
                $capturedToken = $notification->token;
                $capturedUrl = $notification->resetUrl;

                return is_string($notification->token) && $notification->token !== '';
            },
        );

        $this->assertNotEmpty($capturedToken);
        $this->assertStringContainsString('token='.rawurlencode($capturedToken), (string) $capturedUrl);
        $this->assertStringContainsString('email='.rawurlencode($this->testEmail), (string) $capturedUrl);

        // DB hanya menyimpan hash token, bukan token mentah.
        $row = DB::table('password_reset_tokens')->where('email', $this->testEmail)->first();
        $this->assertNotNull($row, 'password_reset_tokens row harus ada setelah sendResetLink.');
        $this->assertNotSame($capturedToken, $row->token);
        $this->assertTrue(Hash::check($capturedToken, $row->token));

        // Reset dengan token valid: password berubah, remember_token segar.
        $resetResponse = $controller->reset($this->postRequest(
            '/reset-password',
            [
                'token' => $capturedToken,
                'email' => $this->testEmail,
                'password' => 'ZmBaruKuat123',
                'password_confirmation' => 'ZmBaruKuat123',
            ],
            'http://localhost/reset-password?token='.rawurlencode($capturedToken)
                .'&email='.rawurlencode($this->testEmail),
        ));

        $this->assertInstanceOf(RedirectResponse::class, $resetResponse);
        $this->assertSame(302, $resetResponse->getStatusCode());
        $this->assertStringEndsWith('/login', (string) $resetResponse->headers->get('Location'));
        $this->assertSame('Reset password berhasil silahkan login.', session('responseSuccess'));

        $fresh = User::query()->find($this->testUser->id);
        $this->assertNotNull($fresh);
        $this->assertTrue(Hash::check('ZmBaruKuat123', $fresh->password));
        $this->assertFalse(Hash::check('old-password-zz', $fresh->password));
        $this->assertNotSame('initial-remember-token-zz', $fresh->remember_token);
        $this->assertNotEmpty($fresh->remember_token);
        $this->assertSame('', (string) $fresh->token);
        $this->assertSame('', (string) $fresh->log_token);

        // Token reset terhapus setelah sukses.
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $this->testEmail)->count());

        // Token yang sama tidak bisa dipakai kedua kali.
        $secondResponse = $controller->reset($this->postRequest(
            '/reset-password',
            [
                'token' => $capturedToken,
                'email' => $this->testEmail,
                'password' => 'KeduaKali123',
                'password_confirmation' => 'KeduaKali123',
            ],
            'http://localhost/reset-password?token='.rawurlencode($capturedToken)
                .'&email='.rawurlencode($this->testEmail),
        ));

        $this->assertInstanceOf(RedirectResponse::class, $secondResponse);
        $this->assertSame(302, $secondResponse->getStatusCode());

        $errors = session('errors');
        $this->assertNotNull($errors, 'Reset kedua dengan token sama harus gagal lewat session errors.');
        $this->assertSame(
            'Token Reset Password tidak ditemukan atau sudah kedaluwarsa. Silakan meminta request baru.',
            $errors->getBag('default')->first('email'),
        );

        $freshAfterSecond = User::query()->find($this->testUser->id);
        $this->assertTrue(Hash::check('ZmBaruKuat123', $freshAfterSecond->password));
        $this->assertFalse(Hash::check('KeduaKali123', $freshAfterSecond->password));
    }

    public function test_unknown_email_returns_generic_success_without_token(): void
    {
        $controller = app(PasswordResetController::class);

        $unknownEmail = 'zz_forgot_unknown_'.Str::lower(Str::random(8)).'@example.test';

        $response = $controller->sendResetLink($this->postRequest(
            '/forgot-password',
            ['email' => $unknownEmail],
            'http://localhost/forgot-password',
        ));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));

        Notification::assertNothingSent();

        $this->assertNull(session('errors'), 'Email tak dikenal tidak boleh membocorkan error.');
        $this->assertNull(session('responseError'));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $unknownEmail)->count());
    }

    public function test_known_and_unknown_email_receive_the_same_generic_response(): void
    {
        $controller = app(PasswordResetController::class);
        $unknownEmail = 'zz_forgot_unknown_'.Str::lower(Str::random(8)).'@example.test';

        $knownResponse = $controller->sendResetLink($this->postRequest(
            '/forgot-password',
            ['email' => $this->testEmail],
            'http://localhost/forgot-password',
        ));

        $this->assertSame(302, $knownResponse->getStatusCode());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));
        $this->assertNull(session('errors'));
        $this->assertNull(session('responseError'));

        $unknownResponse = $controller->sendResetLink($this->postRequest(
            '/forgot-password',
            ['email' => $unknownEmail],
            'http://localhost/forgot-password',
        ));

        $this->assertSame(302, $unknownResponse->getStatusCode());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));
        $this->assertNull(session('errors'));
        $this->assertNull(session('responseError'));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $unknownEmail)->count());
    }

    public function test_consecutive_forgot_within_broker_cooldown_does_not_create_new_token(): void
    {
        $controller = app(PasswordResetController::class);

        $first = $controller->sendResetLink($this->postRequest(
            '/forgot-password',
            ['email' => $this->testEmail],
            'http://localhost/forgot-password',
        ));

        $this->assertSame(302, $first->getStatusCode());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));

        $tokenRowBefore = DB::table('password_reset_tokens')->where('email', $this->testEmail)->first();
        $this->assertNotNull($tokenRowBefore, 'Forgot pertama harus membuat token broker.');

        $second = $controller->sendResetLink($this->postRequest(
            '/forgot-password',
            ['email' => $this->testEmail],
            'http://localhost/forgot-password',
        ));

        $this->assertSame(302, $second->getStatusCode());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));
        $this->assertNull(session('errors'));

        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $this->testEmail)->count());
        $tokenRowAfter = DB::table('password_reset_tokens')->where('email', $this->testEmail)->first();
        $this->assertSame((string) $tokenRowBefore->token, (string) $tokenRowAfter->token);
        $this->assertCount(1, Notification::sent($this->testUser, ResetPasswordMail::class));
    }

    public function test_reset_link_uses_configured_app_url_even_with_evil_host_headers(): void
    {
        $controller = app(PasswordResetController::class);

        $response = $controller->sendResetLink($this->postRequest(
            'http://evil.tld/forgot-password',
            ['email' => $this->testEmail],
            'http://evil.tld/forgot-password',
            [
                'HTTP_HOST' => 'evil.tld',
                'SERVER_NAME' => 'evil.tld',
                'HTTP_X_FORWARDED_HOST' => 'evil.tld',
            ],
        ));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));

        $capturedToken = null;
        $capturedUrl = null;

        Notification::assertSentTo(
            $this->testUser,
            ResetPasswordMail::class,
            function ($notification) use (&$capturedToken, &$capturedUrl) {
                $capturedToken = $notification->token;
                $capturedUrl = $notification->resetUrl;

                return is_string($notification->token) && $notification->token !== '';
            },
        );

        $base = rtrim((string) config('app.url'), '/');
        $this->assertStringStartsWith($base, (string) $capturedUrl);
        $this->assertStringNotContainsString('evil.tld', (string) $capturedUrl);
        $this->assertStringContainsString('token='.rawurlencode((string) $capturedToken), (string) $capturedUrl);
        $this->assertStringContainsString('email='.rawurlencode($this->testEmail), (string) $capturedUrl);
    }

    public function test_reset_with_unknown_email_uses_generic_token_error(): void
    {
        $controller = app(PasswordResetController::class);
        $unknownEmail = 'zz_forgot_unknown_'.Str::lower(Str::random(8)).'@example.test';

        $response = $controller->reset($this->postRequest(
            '/reset-password',
            [
                'token' => 'zz-any-token',
                'email' => $unknownEmail,
                'password' => 'PasswordBaru123',
                'password_confirmation' => 'PasswordBaru123',
            ],
            'http://localhost/reset-password?token=zz-any-token&email='.rawurlencode($unknownEmail),
        ));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(302, $response->getStatusCode());

        $generic = 'Token Reset Password tidak ditemukan atau sudah kedaluwarsa. Silakan meminta request baru.';
        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertSame($generic, $errors->getBag('default')->first('email'));
        $this->assertSame($generic, session('responseError'));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $unknownEmail)->count());
    }

    /**
     * @param  array<string, string>  $server
     */
    private function postRequest(string $uri, array $params, string $referer, array $server = []): Request
    {
        $request = Request::create($uri, 'POST', $params, [], [], array_merge([
            'HTTP_REFERER' => $referer,
        ], $server));

        $session = $this->app['session.store'];

        if (! $session->isStarted()) {
            $session->start();
        }

        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        return $request;
    }

    private function makeTestUser(): User
    {
        $now = now()->toDateTimeString();
        $username = self::USERNAME_PREFIX.'_'.Str::lower(Str::random(8));
        $this->testEmail = $username.'@example.test';

        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password' => Hash::make('old-password-zz'),
            'full_name' => 'Forgot Test',
            'email' => $this->testEmail,
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000000',
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'remember_token' => 'initial-remember-token-zz',
            'token' => 'zz-forgot-token-sentinel',
            'log_token' => 'zz-forgot-log-sentinel',
            'created_at' => $now,
            'updated_at' => $now,
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);
        $user->save();

        return $user;
    }

    private function cleanupTestUsers(): void
    {
        if ($this->testEmail !== '') {
            DB::table('password_reset_tokens')->where('email', $this->testEmail)->delete();
        }

        $rows = DB::table('user')
            ->where('username', 'like', self::USERNAME_PREFIX.'%')
            ->get(['id', 'email']);

        if ($rows->isNotEmpty()) {
            DB::table('password_reset_tokens')->whereIn('email', $rows->pluck('email'))->delete();
            DB::table('user')->whereIn('id', $rows->pluck('id'))->delete();
        }

        $this->testUser = null;
    }
}
