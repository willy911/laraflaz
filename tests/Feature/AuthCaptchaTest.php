<?php

namespace Tests\Feature;

use App\Http\Controllers\Ajax\LegacyAuthAjaxController;
use App\Models\User;
use App\Notifications\ResetPasswordMail;
use App\Services\Captcha\CaptchaVerifier;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji captcha auth (ReCaptcha v2 + Cloudflare Turnstile):
 * verifikasi server CaptchaVerifier, integrasi register/forgot/reset,
 * serta shared prop captcha + penyaringan secret websiteConfig.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Hanya 6 key captcha website_config yang
 * diubah sementara; snapshot + checksum dipulihkan persis di tearDown.
 * User disposable berawalan zzcap selalu dibersihkan.
 */
class AuthCaptchaTest extends TestCase
{
    /** @var list<string> */
    private const CONFIG_KEYS = [
        'captcha_is_true',
        'recaptcha_site_key',
        'recaptcha_secret_key',
        'turnstile_is_true',
        'turnstile_site_key',
        'turnstile_secret_key',
    ];

    private const CAPTCHA_ERROR = 'Harap mengisi captha dengan benar !!.';

    /**
     * Snapshot baris website_config: name => array{id: int, value: string|null}|null.
     *
     * @var array<string, array{id: int, value: string|null}|null>
     */
    private array $configSnapshot = [];

    private string $configChecksumBefore = '';

    /** @var list<string> */
    private array $createdUsernames = [];

    /** @var list<string> */
    private array $createdEmails = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('AuthCaptchaTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'password_reset_tokens', 'website_config'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('AuthCaptchaTest requires the fp_test_dev '.$table.' table.');
            }
        }

        $this->cleanupDisposableUsers();
        $this->snapshotWebsiteConfig();
        $this->configChecksumBefore = $this->websiteConfigChecksum();

        Notification::fake();
    }

    protected function tearDown(): void
    {
        $restoreFailure = null;

        try {
            if ($this->configChecksumBefore !== '') {
                $this->restoreWebsiteConfig();

                $this->assertSame(
                    $this->configChecksumBefore,
                    $this->websiteConfigChecksum(),
                    'website_config rows for captcha keys must be restored exactly after the test.',
                );
            }
        } catch (\Throwable $e) {
            $restoreFailure = $e;
        } finally {
            $this->cleanupDisposableUsers();
        }

        if ($restoreFailure !== null) {
            throw $restoreFailure;
        }

        parent::tearDown();
    }

    public function test_verifier_returns_true_without_http_when_captcha_disabled(): void
    {
        $this->disableCaptcha();
        Http::fake();

        $verifier = app(CaptchaVerifier::class);

        $this->assertNull($verifier->type());
        $this->assertFalse($verifier->isEnabled());
        $this->assertNull($verifier->siteKey());
        $this->assertTrue($verifier->verify(null));
        $this->assertTrue($verifier->verify('zz-any-token', '203.0.113.10'));

        Http::assertNothingSent();
    }

    public function test_verifier_rejects_empty_token_without_http_when_enabled(): void
    {
        $this->enableRecaptcha('zz-recaptcha-site', 'zz-recaptcha-secret');
        Http::fake();

        $verifier = app(CaptchaVerifier::class);

        $this->assertSame('recaptcha', $verifier->type());
        $this->assertTrue($verifier->isEnabled());
        $this->assertSame('zz-recaptcha-site', $verifier->siteKey());
        $this->assertFalse($verifier->verify(null));
        $this->assertFalse($verifier->verify(''));
        $this->assertFalse($verifier->verify('   '));

        Http::assertNothingSent();
    }

    public function test_verifier_fails_closed_when_config_query_fails(): void
    {
        $original = DB::getFacadeRoot();

        $failing = new class($original)
        {
            public function __construct(private object $original) {}

            public function __call(string $name, array $arguments)
            {
                if ($name === 'table' && ($arguments[0] ?? null) === 'website_config') {
                    throw new \RuntimeException('Simulated website_config query failure.');
                }

                return $this->original->{$name}(...$arguments);
            }
        };

        DB::swap($failing);
        Http::fake();

        try {
            $verifier = app(CaptchaVerifier::class);

            $this->assertNull($verifier->type());
            $this->assertFalse($verifier->isEnabled());
            $this->assertNull($verifier->siteKey());
            $this->assertFalse($verifier->verify('zz-any-token'), 'Config gagal harus fail-closed.');
            $this->assertFalse($verifier->verify(null), 'Config gagal harus fail-closed.');
        } finally {
            DB::swap($original);
        }

        Http::assertNothingSent();
    }

    public function test_register_with_recaptcha_success_creates_user_and_sends_secret_and_response(): void
    {
        $this->enableRecaptcha('zz-recaptcha-site', 'zz-recaptcha-secret');
        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify*' => Http::response(['success' => true]),
        ]);

        $username = $this->newUsername();

        $response = $this->post('/register', $this->registerPayload($username, 'zz-recaptcha-token'));

        $response->assertRedirect('/login');
        $response->assertSessionHas('responseSuccess', 'Registrasi berhasil! Silahkan login.');
        $this->assertGuest('web');
        $this->assertDatabaseHas('user', [
            'username' => $username,
            'email' => $username.'@example.test',
            'status' => 1,
        ]);

        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return $request->method() === 'POST'
                && str_starts_with($request->url(), 'https://www.google.com/recaptcha/api/siteverify')
                && ($data['secret'] ?? null) === 'zz-recaptcha-secret'
                && ($data['response'] ?? null) === 'zz-recaptcha-token';
        });
    }

    public function test_register_with_recaptcha_failure_blocks_user_creation(): void
    {
        $this->enableRecaptcha('zz-recaptcha-site', 'zz-recaptcha-secret');
        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify*' => Http::response(['success' => false]),
        ]);

        $username = $this->newUsername();

        $response = $this->post('/register', $this->registerPayload($username, 'zz-invalid-token'));

        $response->assertRedirect();

        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertSame(self::CAPTCHA_ERROR, $errors->first('captcha_token'));
        $this->assertSame(self::CAPTCHA_ERROR, session('responseError'));
        $this->assertDatabaseMissing('user', ['username' => $username]);

        Http::assertSentCount(1);
    }

    public function test_forgot_password_with_turnstile_success_returns_generic_success_for_unknown_email(): void
    {
        $this->enableTurnstile('zz-turnstile-site', 'zz-turnstile-secret');
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify*' => Http::response(['success' => true]),
        ]);

        $unknownEmail = 'zzcap_unknown_'.Str::lower(Str::random(8)).'@example.test';

        // Memakai fallback field legacy cf-turnstile-response.
        $response = $this->post('/forgot-password', [
            'email' => $unknownEmail,
            'cf-turnstile-response' => 'zz-turnstile-token',
        ]);

        $response->assertRedirect();

        // Anti-enumerasi: email tak dikenal dibalas sukses generik.
        $this->assertNull(session('errors'), 'Captcha dan email tak dikenal tidak boleh membocorkan error.');
        $this->assertNull(session('responseError'));
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));
        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $unknownEmail)->count());

        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return $request->method() === 'POST'
                && str_starts_with($request->url(), 'https://challenges.cloudflare.com/turnstile/v0/siteverify')
                && ($data['secret'] ?? null) === 'zz-turnstile-secret'
                && ($data['response'] ?? null) === 'zz-turnstile-token';
        });
    }

    public function test_forgot_password_with_turnstile_failure_blocks_before_email_lookup(): void
    {
        $this->enableTurnstile('zz-turnstile-site', 'zz-turnstile-secret');
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify*' => Http::response(['success' => false]),
        ]);

        $unknownEmail = 'zzcap_unknown_'.Str::lower(Str::random(8)).'@example.test';

        $response = $this->post('/forgot-password', [
            'email' => $unknownEmail,
            'captcha_token' => 'zz-invalid-turnstile-token',
        ]);

        $response->assertRedirect();

        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertTrue($errors->has('captcha_token'));
        $this->assertSame(self::CAPTCHA_ERROR, $errors->first('captcha_token'));
        $this->assertFalse($errors->has('email'), 'Email lookup tidak boleh dijalankan saat captcha gagal.');
        $this->assertSame(self::CAPTCHA_ERROR, session('responseError'));
        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $unknownEmail)->count());

        Http::assertSentCount(1);
    }

    public function test_reset_password_with_failed_turnstile_keeps_password_unchanged(): void
    {
        $this->enableTurnstile('zz-turnstile-site', 'zz-turnstile-secret');
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify*' => Http::response(['success' => false]),
        ]);

        $user = $this->makeDisposableUser();
        $token = Password::broker('users')->createToken($user['model']);

        $response = $this->post('/reset-password', [
            'token' => $token,
            'email' => $user['email'],
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
            'captcha_token' => 'zz-bad-turnstile-token',
        ]);

        $response->assertRedirect();

        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertSame(self::CAPTCHA_ERROR, $errors->first('captcha_token'));
        $this->assertFalse($errors->has('email'));
        $this->assertSame(self::CAPTCHA_ERROR, session('responseError'));

        $fresh = User::query()->find($user['id']);
        $this->assertNotNull($fresh);
        $this->assertTrue(Hash::check('old-password-zz', (string) $fresh->password));
        $this->assertFalse(Hash::check('NewPassword123', (string) $fresh->password));
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $user['email'])->count());

        Http::assertSentCount(1);
    }

    public function test_reset_password_with_turnstile_success_handles_invalid_then_valid_token(): void
    {
        $this->enableTurnstile('zz-turnstile-site', 'zz-turnstile-secret');
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify*' => Http::response(['success' => true]),
        ]);

        $user = $this->makeDisposableUser();
        $token = Password::broker('users')->createToken($user['model']);

        // Token invalid: captcha lolos, error berasal dari broker reset.
        $invalid = $this->post('/reset-password', [
            'token' => 'zz-invalid-reset-token',
            'email' => $user['email'],
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
            'captcha_token' => 'zz-turnstile-token-1',
        ]);

        $invalid->assertRedirect();

        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertFalse($errors->has('captcha_token'));
        $this->assertSame(
            'Token Reset Password tidak ditemukan atau sudah kedaluwarsa. Silakan meminta request baru.',
            $errors->first('email'),
        );

        $stillOld = User::query()->find($user['id']);
        $this->assertTrue(Hash::check('old-password-zz', (string) $stillOld->password));

        // Token valid + captcha lolos: password berubah.
        $valid = $this->post('/reset-password', [
            'token' => $token,
            'email' => $user['email'],
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
            'captcha_token' => 'zz-turnstile-token-2',
        ]);

        $valid->assertRedirect('/login');
        $valid->assertSessionHas('responseSuccess', 'Reset password berhasil silahkan login.');

        $fresh = User::query()->find($user['id']);
        $this->assertNotNull($fresh);
        $this->assertTrue(Hash::check('NewPassword123', (string) $fresh->password));
        $this->assertFalse(Hash::check('old-password-zz', (string) $fresh->password));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user['email'])->count());

        Http::assertSentCount(2);
    }

    public function test_shared_captcha_prop_uses_turnstile_and_hides_secrets(): void
    {
        $this->setConfig([
            'captcha_is_true' => '',
            'recaptcha_site_key' => 'zz-recaptcha-site-public',
            'recaptcha_secret_key' => 'zz-recaptcha-secret-hidden',
            'turnstile_is_true' => 'on',
            'turnstile_site_key' => 'zz-turnstile-site-public',
            'turnstile_secret_key' => 'zz-turnstile-secret-hidden',
        ]);
        Http::fake();

        $response = $this->get('/register');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('auth/register')
            ->where('captcha.enabled', true)
            ->where('captcha.type', 'turnstile')
            ->where('captcha.site_key', 'zz-turnstile-site-public')
            ->where('websiteConfig', function ($config): bool {
                $config = $config instanceof Collection ? $config->all() : $config;
                $this->assertIsArray($config);
                $this->assertArrayNotHasKey('recaptcha_secret_key', $config);
                $this->assertArrayNotHasKey('turnstile_secret_key', $config);
                $this->assertArrayNotHasKey('smtp_password', $config);
                $this->assertArrayNotHasKey('cdn_secret_access_key', $config);
                $this->assertSame('zz-turnstile-site-public', $config['turnstile_site_key'] ?? null);
                $this->assertSame('zz-recaptcha-site-public', $config['recaptcha_site_key'] ?? null);

                return true;
            })
            ->where('configs.website', function ($config): bool {
                $config = $config instanceof Collection ? $config->all() : $config;
                $this->assertIsArray($config);
                $this->assertArrayNotHasKey('recaptcha_secret_key', $config);
                $this->assertArrayNotHasKey('turnstile_secret_key', $config);

                return true;
            })
            ->etc());

        $content = (string) $response->getContent();
        $this->assertStringNotContainsString('zz-recaptcha-secret-hidden', $content);
        $this->assertStringNotContainsString('zz-turnstile-secret-hidden', $content);

        Http::assertNothingSent();
    }

    public function test_shared_captcha_prop_disabled_when_no_switch_active(): void
    {
        $this->disableCaptcha();
        Http::fake();

        $this->get('/register')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/register')
                ->where('captcha.enabled', false)
                ->where('captcha.type', null)
                ->where('captcha.site_key', '')
                ->etc());

        Http::assertNothingSent();
    }

    public function test_verifier_prefers_recaptcha_when_both_switches_are_on(): void
    {
        $this->setConfig([
            'captcha_is_true' => 'on',
            'recaptcha_site_key' => 'zz-recaptcha-site',
            'recaptcha_secret_key' => 'zz-recaptcha-secret',
            'turnstile_is_true' => 'on',
            'turnstile_site_key' => 'zz-turnstile-site',
            'turnstile_secret_key' => 'zz-turnstile-secret',
        ]);
        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify*' => Http::response(['success' => true]),
        ]);

        $verifier = app(CaptchaVerifier::class);

        $this->assertSame('recaptcha', $verifier->type());
        $this->assertSame('zz-recaptcha-site', $verifier->siteKey());
        $this->assertTrue($verifier->verify('zz-token'));

        Http::assertSent(fn (ClientRequest $request): bool => str_starts_with(
            $request->url(),
            'https://www.google.com/recaptcha/api/siteverify'
        ));
    }

    public function test_legacy_register_requires_captcha_before_user_creation(): void
    {
        $this->enableRecaptcha('zz-recaptcha-site', 'zz-recaptcha-secret');
        $success = false;
        Http::fake(function () use (&$success) {
            return Http::response(['success' => $success]);
        });

        $controller = app(LegacyAuthAjaxController::class);
        $username = $this->newUsername();
        $payload = [
            'email' => $username.'@example.test',
            'full_name' => 'Captcha Legacy Register',
            'username' => $username,
            'whatsapp_number' => '6281200001234',
            'password' => 'CaptchaPass123',
            'password_confirmation' => 'CaptchaPass123',
            'terms' => '1',
        ];

        // Tanpa token captcha: gagal sebelum HTTP dan tanpa membuat user.
        $empty = $controller->register($this->legacyRequest('POST', '/request/auth/register', $payload));
        $this->assertSame(200, $empty->getStatusCode());
        $this->assertFalse($empty->getData(true)['result']);
        $this->assertSame('form-validation', $empty->getData(true)['type']);
        $this->assertSame(self::CAPTCHA_ERROR, $empty->getData(true)['msg']['captcha_token']);
        $this->assertDatabaseMissing('user', ['username' => $username]);
        Http::assertNothingSent();

        // Token salah (fake HTTP failure): gagal sebelum cek duplikat/penulisan.
        $wrong = $controller->register($this->legacyRequest('POST', '/request/auth/register', $payload + [
            'captcha_token' => 'zz-invalid-token',
        ]));
        $this->assertFalse($wrong->getData(true)['result']);
        $this->assertSame('form-validation', $wrong->getData(true)['type']);
        $this->assertSame(self::CAPTCHA_ERROR, $wrong->getData(true)['msg']['captcha_token']);
        $this->assertDatabaseMissing('user', ['username' => $username]);
        Http::assertSentCount(1);

        // Token valid + fake HTTP success: lolos dan user dibuat.
        $success = true;
        $ok = $controller->register($this->legacyRequest('POST', '/request/auth/register', $payload + [
            'captcha_token' => 'zz-valid-token',
        ]));
        $this->assertTrue($ok->getData(true)['result'], (string) $ok->getContent());
        $this->assertSame('alert', $ok->getData(true)['type']);
        $this->assertDatabaseHas('user', [
            'username' => $username,
            'email' => $username.'@example.test',
        ]);
    }

    public function test_legacy_forgot_password_requires_captcha_before_lookup_or_token(): void
    {
        $this->enableTurnstile('zz-turnstile-site', 'zz-turnstile-secret');
        $success = false;
        Http::fake(function () use (&$success) {
            return Http::response(['success' => $success]);
        });

        $user = $this->makeDisposableUser();
        $controller = app(LegacyAuthAjaxController::class);

        // Token kosong: gagal tanpa HTTP, tanpa token/notifikasi.
        $missing = $controller->forgotPassword($this->legacyRequest('POST', '/request/auth/forgot_password', [
            'email' => $user['email'],
        ]));
        $this->assertFalse($missing->getData(true)['result']);
        $this->assertSame('form-validation', $missing->getData(true)['type']);
        $this->assertSame(self::CAPTCHA_ERROR, $missing->getData(true)['msg']['captcha_token']);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user['email'])->count());
        Notification::assertNothingSent();
        Http::assertNothingSent();

        // Token salah: gagal sebelum lookup user/pembuatan token.
        $wrong = $controller->forgotPassword($this->legacyRequest('POST', '/request/auth/forgot_password', [
            'email' => $user['email'],
            'captcha_token' => 'zz-bad-turnstile-token',
        ]));
        $this->assertFalse($wrong->getData(true)['result']);
        $this->assertSame('form-validation', $wrong->getData(true)['type']);
        $this->assertSame(self::CAPTCHA_ERROR, $wrong->getData(true)['msg']['captcha_token']);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user['email'])->count());
        Notification::assertNothingSent();
        Http::assertSentCount(1);

        // Token valid + fake success (fallback cf-turnstile-response): lolos.
        $success = true;
        $ok = $controller->forgotPassword($this->legacyRequest('POST', '/request/auth/forgot_password', [
            'email' => $user['email'],
            'cf-turnstile-response' => 'zz-good-turnstile-token',
        ]));
        $this->assertTrue($ok->getData(true)['result'], (string) $ok->getContent());
        $this->assertSame('alert', $ok->getData(true)['type']);
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', $ok->getData(true)['msg']);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $user['email'])->count());
        Notification::assertSentTo($user['model'], ResetPasswordMail::class);
    }

    public function test_legacy_reset_password_requires_captcha_before_changing_password(): void
    {
        $this->enableRecaptcha('zz-recaptcha-site', 'zz-recaptcha-secret');
        $success = false;
        Http::fake(function () use (&$success) {
            return Http::response(['success' => $success]);
        });

        $user = $this->makeDisposableUser();
        $token = Password::broker('users')->createToken($user['model']);
        $controller = app(LegacyAuthAjaxController::class);

        // Token captcha salah: gagal sebelum reset, password & token utuh.
        $wrong = $controller->resetPassword($this->legacyRequest('POST', '/request/auth/reset_password', [
            'email' => $user['email'],
            'token' => $token,
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
            'captcha_token' => 'zz-bad-token',
        ]));
        $this->assertFalse($wrong->getData(true)['result']);
        $this->assertSame('form-validation', $wrong->getData(true)['type']);
        $this->assertSame(self::CAPTCHA_ERROR, $wrong->getData(true)['msg']['captcha_token']);
        $fresh = User::query()->find($user['id']);
        $this->assertTrue(Hash::check('old-password-zz', (string) $fresh->password));
        $this->assertFalse(Hash::check('NewPassword123', (string) $fresh->password));
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $user['email'])->count());
        Http::assertSentCount(1);

        // Token captcha kosong juga ditolak tanpa HTTP.
        $empty = $controller->resetPassword($this->legacyRequest('POST', '/request/auth/reset_password', [
            'email' => $user['email'],
            'token' => $token,
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ]));
        $this->assertFalse($empty->getData(true)['result']);
        $this->assertSame('form-validation', $empty->getData(true)['type']);
        $this->assertSame(self::CAPTCHA_ERROR, $empty->getData(true)['msg']['captcha_token']);
        Http::assertSentCount(1);

        // Captcha valid + fake success: password berubah, token broker terpakai.
        $success = true;
        $ok = $controller->resetPassword($this->legacyRequest('POST', '/request/auth/reset_password', [
            'email' => $user['email'],
            'token' => $token,
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
            'captcha_token' => 'zz-good-token',
        ]));
        $this->assertTrue($ok->getData(true)['result'], (string) $ok->getContent());
        $this->assertSame('Reset password berhasil silahkan login.', $ok->getData(true)['msg']);
        $freshAfter = User::query()->find($user['id']);
        $this->assertTrue(Hash::check('NewPassword123', (string) $freshAfter->password));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user['email'])->count());
    }

    private function legacyRequest(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);

        $session = $this->app['session.store'];

        if (! $session->isStarted()) {
            $session->start();
        }

        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        return $request;
    }

    /** @return array<string, mixed> */
    private function registerPayload(string $username, ?string $captchaToken = null): array
    {
        $payload = [
            'email' => $username.'@example.test',
            'full_name' => 'Captcha Register Test',
            'username' => $username,
            'whatsapp_number' => '6281200001234',
            'password' => 'CaptchaPass123',
            'password_confirmation' => 'CaptchaPass123',
        ];

        if ($captchaToken !== null) {
            $payload['captcha_token'] = $captchaToken;
        }

        return $payload;
    }

    private function newUsername(): string
    {
        $username = 'zzcap'.Str::lower(Str::random(6));
        $email = $username.'@example.test';

        if (! in_array($username, $this->createdUsernames, true)) {
            $this->createdUsernames[] = $username;
        }

        if (! in_array($email, $this->createdEmails, true)) {
            $this->createdEmails[] = $email;
        }

        return $username;
    }

    /**
     * @return array{id: int, username: string, email: string, model: User}
     */
    private function makeDisposableUser(): array
    {
        $username = $this->newUsername();
        $email = $username.'@example.test';
        $now = now()->toDateTimeString();

        $id = (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make('old-password-zz'),
            'full_name' => 'Captcha Reset Test',
            'email' => $email,
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'verification_key' => Str::random(40),
            'whatsapp_number' => '6281200001234',
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'remember_token' => 'initial-remember-token-zz',
            'created_at' => $now,
            'updated_at' => $now,
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);

        $model = User::query()->findOrFail($id);

        return [
            'id' => $id,
            'username' => $username,
            'email' => $email,
            'model' => $model,
        ];
    }

    private function enableRecaptcha(string $siteKey, string $secret): void
    {
        $this->setConfig([
            'captcha_is_true' => 'on',
            'recaptcha_site_key' => $siteKey,
            'recaptcha_secret_key' => $secret,
            'turnstile_is_true' => '',
            'turnstile_site_key' => '',
            'turnstile_secret_key' => '',
        ]);
    }

    private function enableTurnstile(string $siteKey, string $secret): void
    {
        $this->setConfig([
            'captcha_is_true' => '',
            'recaptcha_site_key' => '',
            'recaptcha_secret_key' => '',
            'turnstile_is_true' => 'on',
            'turnstile_site_key' => $siteKey,
            'turnstile_secret_key' => $secret,
        ]);
    }

    private function disableCaptcha(): void
    {
        $this->setConfig([
            'captcha_is_true' => '',
            'turnstile_is_true' => '',
        ]);
    }

    /**
     * @param  array<string, string>  $values
     */
    private function setConfig(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->assertContains($name, self::CONFIG_KEYS, 'Test may only override captcha config keys.');

            $exists = DB::table('website_config')->where('name', $name)->exists();

            if ($exists) {
                DB::table('website_config')->where('name', $name)->update(['value' => $value]);
            } else {
                DB::table('website_config')->insert(['name' => $name, 'value' => $value]);
            }
        }
    }

    private function cleanupDisposableUsers(): void
    {
        $usernames = $this->createdUsernames;
        $emails = $this->createdEmails;

        // Bersihkan juga sisa run sebelumnya yang memakai prefix test ini.
        foreach (DB::table('user')->where('username', 'like', 'zzcap%')->get(['username', 'email']) as $row) {
            $usernames[] = (string) $row->username;
            $emails[] = (string) $row->email;
        }

        $emails = array_values(array_unique(array_filter($emails, static fn (string $email): bool => $email !== '')));

        if ($emails !== []) {
            DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
        }

        $ids = $usernames === []
            ? []
            : DB::table('user')->whereIn('username', array_values(array_unique($usernames)))->pluck('id')->all();

        if ($ids !== []) {
            if (Schema::hasTable('user_refferal')) {
                DB::table('user_refferal')->whereIn('user_id', $ids)->delete();
                DB::table('user_refferal')->whereIn('user_refferal_id', $ids)->delete();
            }

            if (Schema::hasTable('log_register_user')) {
                DB::table('log_register_user')->whereIn('user_id', $ids)->delete();
            }

            if (Schema::hasTable('log_login_user')) {
                DB::table('log_login_user')->whereIn('user_id', $ids)->delete();
            }

            DB::table('user')->whereIn('id', $ids)->delete();
        }

        $this->createdUsernames = [];
        $this->createdEmails = [];
    }

    private function snapshotWebsiteConfig(): void
    {
        $this->configSnapshot = [];

        foreach (self::CONFIG_KEYS as $name) {
            $row = DB::table('website_config')
                ->where('name', $name)
                ->orderBy('id')
                ->first(['id', 'value']);

            $this->configSnapshot[$name] = $row === null
                ? null
                : ['id' => (int) $row->id, 'value' => $row->value === null ? null : (string) $row->value];
        }
    }

    private function restoreWebsiteConfig(): void
    {
        foreach (self::CONFIG_KEYS as $name) {
            $snapshot = $this->configSnapshot[$name] ?? null;

            if ($snapshot === null) {
                DB::table('website_config')->where('name', $name)->delete();

                continue;
            }

            $updated = DB::table('website_config')->where('name', $name)->update(['value' => $snapshot['value']]);

            if ($updated === 0 && ! DB::table('website_config')->where('name', $name)->exists()) {
                DB::table('website_config')->insert([
                    'id' => $snapshot['id'],
                    'name' => $name,
                    'value' => $snapshot['value'],
                ]);
            }
        }
    }

    /**
     * Checksum baris website_config untuk kunci captcha. Nilai asli tidak
     * pernah dicetak; hanya hash yang dibandingkan.
     */
    private function websiteConfigChecksum(): string
    {
        $rows = DB::table('website_config')
            ->whereIn('name', self::CONFIG_KEYS)
            ->orderBy('id')
            ->get(['id', 'name', 'value'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'value' => $row->value === null ? null : (string) $row->value,
            ])
            ->all();

        return hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }
}
