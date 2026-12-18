<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\PasswordResetController;
use App\Models\User;
use App\Notifications\ResetPasswordMail;
use App\Services\Mail\WebsiteConfigSmtp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji konfigurasi SMTP runtime dari tabel website_config.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Nilai asli 8 kunci website_config
 * disimpan sebagai snapshot + checksum, diubah sementara dengan nilai
 * dummy, lalu dikembalikan persis di tearDown (checksum dibandingkan).
 * Tidak ada nilai asli yang dicetak; pesan assertion hanya menyebut
 * nama kunci/checksum.
 *
 * Tidak ada koneksi SMTP nyata: Notification::fake() menangkap notifikasi
 * dan phpunit.xml memakai MAIL_MAILER=array.
 */
class SmtpConfigTest extends TestCase
{
    private const USERNAME_PREFIX = 'zz_smtp_test';

    /** @var list<string> */
    private const CONFIG_KEYS = [
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'smtp_password',
        'smtp_auth',
        'smtp_from',
        'contact_email',
    ];

    /**
     * Snapshot baris website_config: name => array{id: int, value: string|null}|null.
     *
     * @var array<string, array{id: int, value: string|null}|null>
     */
    private array $configSnapshot = [];

    private string $configChecksumBefore = '';

    private ?User $testUser = null;

    private string $testEmail = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('SmtpConfigTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'password_reset_tokens', 'website_config'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('SmtpConfigTest requires the fp_test_dev '.$table.' table.');
            }
        }

        $this->snapshotWebsiteConfig();
        $this->configChecksumBefore = $this->websiteConfigChecksum();

        Notification::fake();

        $this->cleanupTestUsers();
        $this->testUser = $this->makeTestUser();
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
                    'website_config rows for SMTP keys must be restored exactly after the test.',
                );
            }
        } catch (\Throwable $e) {
            $restoreFailure = $e;
        } finally {
            $this->cleanupTestUsers();
        }

        if ($restoreFailure !== null) {
            throw $restoreFailure;
        }

        parent::tearDown();
    }

    public function test_apply_maps_website_config_smtp_keys_to_mail_config(): void
    {
        $this->overrideWebsiteConfig([
            'smtp_host' => 'smtp.zz-smtp-test.invalid',
            'smtp_port' => '2525',
            'smtp_encryption' => 'tls',
            'smtp_username' => 'zz-smtp-user',
            'smtp_password' => 'zz-smtp-pass-not-real',
            'smtp_auth' => 'on',
            'smtp_from' => 'zz-smtp-from@example.test',
        ]);

        $defaultFromName = (string) config('mail.from.name');
        $siteTitle = trim((string) DB::table('website_config')->where('name', 'title')->value('value'));

        app(WebsiteConfigSmtp::class)->apply();

        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.zz-smtp-test.invalid', config('mail.mailers.smtp.host'));
        $this->assertSame(2525, config('mail.mailers.smtp.port'));
        $this->assertIsInt(config('mail.mailers.smtp.port'));
        $this->assertSame('tls', config('mail.mailers.smtp.encryption'));
        $this->assertSame('smtp', config('mail.mailers.smtp.scheme'));
        $this->assertTrue(config('mail.mailers.smtp.auth'));
        $this->assertSame('zz-smtp-user', config('mail.mailers.smtp.username'));
        $this->assertSame('zz-smtp-pass-not-real', config('mail.mailers.smtp.password'));
        $this->assertSame('zz-smtp-from@example.test', config('mail.from.address'));

        $expectedFromName = $siteTitle !== '' ? $siteTitle : $defaultFromName;
        $this->assertSame(
            hash('sha256', $expectedFromName),
            hash('sha256', (string) config('mail.from.name')),
            'mail.from.name harus mengikuti title website_config (tanpa mencetak nilainya).',
        );

        // smtp_auth falsy (checkbox CI tidak dicentang) -> tanpa kredensial.
        $this->overrideWebsiteConfig(['smtp_auth' => '0']);
        app(WebsiteConfigSmtp::class)->apply();

        $this->assertFalse(config('mail.mailers.smtp.auth'));
        $this->assertNull(config('mail.mailers.smtp.username'));
        $this->assertNull(config('mail.mailers.smtp.password'));

        // ssl -> scheme smtps (implicit TLS), encryption tetap 'ssl'.
        $this->overrideWebsiteConfig(['smtp_encryption' => 'ssl', 'smtp_port' => '465']);
        app(WebsiteConfigSmtp::class)->apply();

        $this->assertSame('ssl', config('mail.mailers.smtp.encryption'));
        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
        $this->assertSame(465, config('mail.mailers.smtp.port'));
    }

    public function test_send_reset_link_sends_notification_with_smtp_config_applied(): void
    {
        $this->overrideWebsiteConfig([
            'smtp_host' => 'smtp.zz-smtp-test.invalid',
            'smtp_port' => '2525',
            'smtp_encryption' => 'tls',
            'smtp_username' => 'zz-smtp-user',
            'smtp_password' => 'zz-smtp-pass-not-real',
            'smtp_auth' => 'on',
            'smtp_from' => 'zz-smtp-from@example.test',
        ]);

        $controller = app(PasswordResetController::class);

        $response = $controller->sendResetLink($this->postRequest(
            '/forgot-password',
            ['email' => $this->testEmail],
            'http://localhost/forgot-password',
        ));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', session('responseSuccess'));

        // Controller sudah memanggil apply() sebelum mengirim notifikasi.
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.zz-smtp-test.invalid', config('mail.mailers.smtp.host'));
        $this->assertSame(2525, config('mail.mailers.smtp.port'));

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

        $row = DB::table('password_reset_tokens')->where('email', $this->testEmail)->first();
        $this->assertNotNull($row, 'password_reset_tokens row harus ada setelah sendResetLink.');
        $this->assertNotSame($capturedToken, $row->token);
        $this->assertTrue(Hash::check($capturedToken, $row->token));

        // Token tetap berfungsi seperti alur existing.
        $resetResponse = $controller->reset($this->postRequest(
            '/reset-password',
            [
                'token' => $capturedToken,
                'email' => $this->testEmail,
                'password' => 'ZmSmtpBaru123',
                'password_confirmation' => 'ZmSmtpBaru123',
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
        $this->assertTrue(Hash::check('ZmSmtpBaru123', $fresh->password));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $this->testEmail)->count());
    }

    public function test_empty_smtp_host_leaves_default_mail_config_untouched(): void
    {
        $this->overrideWebsiteConfig(['smtp_host' => '']);

        $before = hash('sha256', (string) json_encode(config('mail')));

        app(WebsiteConfigSmtp::class)->apply();

        $this->assertSame(
            $before,
            hash('sha256', (string) json_encode(config('mail'))),
            'apply() must not change mail config when smtp_host is empty (hash only, no values printed).',
        );
        $this->assertSame('array', config('mail.default'));
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function overrideWebsiteConfig(array $overrides): void
    {
        foreach ($overrides as $name => $value) {
            $this->assertContains($name, self::CONFIG_KEYS, 'Test may only override SMTP config keys.');

            $exists = DB::table('website_config')->where('name', $name)->exists();

            if ($exists) {
                DB::table('website_config')->where('name', $name)->update(['value' => $value]);
            } else {
                DB::table('website_config')->insert(['name' => $name, 'value' => $value]);
            }
        }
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
     * Checksum baris website_config untuk kunci yang disentuh test. Nilai
     * asli tidak pernah dicetak; hanya hash yang dibandingkan.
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

    private function postRequest(string $uri, array $params, string $referer): Request
    {
        $request = Request::create($uri, 'POST', $params, [], [], [
            'HTTP_REFERER' => $referer,
        ]);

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
            'full_name' => 'Smtp Config Test',
            'email' => $this->testEmail,
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000001',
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
