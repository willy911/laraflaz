<?php

namespace Tests\Feature;

use App\Http\Controllers\Ajax\LegacyAuthAjaxController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji pembatasan domain email pendaftaran manual:
 * hanya @gmail.com, @yahoo.com, dan @outlook.com yang diterima.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua perubahan data (user, referral, log,
 * website_config) di-rollback lewat DatabaseTransactions (tabel InnoDB).
 */
class ManualRegistrationEmailDomainTest extends TestCase
{
    use DatabaseTransactions;

    private const EXPECTED_ERROR = 'Email harus menggunakan domain @gmail.com, @yahoo.com, atau @outlook.com.';

    private const PASSWORD = 'DomainPass123';

    /** @var list<string> */
    private const DISALLOWED_DOMAINS = [
        'tempmail.com',
        'mailinator.com',
        'example.test',
        'notgmail.com',
        'gmail.com.evil.com',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ManualRegistrationEmailDomainTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'user_refferal', 'log_register_user', 'website_config'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('ManualRegistrationEmailDomainTest requires the fp_test_dev '.$table.' table.');
            }
        }

        // Captcha nonaktif selama test; perubahan di-rollback oleh DatabaseTransactions.
        DB::table('website_config')
            ->whereIn('name', ['captcha_is_true', 'turnstile_is_true'])
            ->update(['value' => '']);
    }

    public function test_web_register_rejects_disallowed_email_domains(): void
    {
        foreach (self::DISALLOWED_DOMAINS as $domain) {
            $username = 'zzdombad'.Str::lower(Str::random(4));
            $email = $username.'@'.$domain;

            $response = $this->from('/register')->post('/register', $this->webPayload($username, $email));

            $response->assertRedirect('/register');
            $response->assertSessionHasErrors([
                'email' => self::EXPECTED_ERROR,
            ]);
            $this->assertDatabaseMissing('user', ['username' => $username]);
            $this->assertDatabaseMissing('user', ['email' => strtolower($email)]);
        }
    }

    public function test_web_register_accepts_allowed_email_domains_and_uppercase_domain(): void
    {
        $cases = [
            ['gmail.com', 'gmail.com'],
            ['yahoo.com', 'yahoo.com'],
            ['outlook.com', 'outlook.com'],
            ['GMAIL.COM', 'gmail.com'],
        ];

        foreach ($cases as [$domainInput, $domainStored]) {
            $username = 'zzdomok'.Str::lower(Str::random(4));
            $email = $username.'@'.$domainInput;

            $response = $this->post('/register', $this->webPayload($username, $email));

            $response->assertRedirect('/login');
            $response->assertSessionHas('responseSuccess', 'Registrasi berhasil! Silahkan login.');
            $response->assertSessionHasNoErrors();
            $this->assertGuest('web');
            $this->assertDatabaseHas('user', [
                'username' => $username,
                'email' => $username.'@'.$domainStored,
            ]);
        }
    }

    public function test_legacy_register_rejects_disallowed_email_domains(): void
    {
        $controller = app(LegacyAuthAjaxController::class);

        foreach (self::DISALLOWED_DOMAINS as $domain) {
            $username = 'zzdlbad'.Str::lower(Str::random(4));
            $email = $username.'@'.$domain;
            $whatsapp = '62'.random_int(1000000000, 9999999999);

            $response = $controller->register(
                $this->legacyRequest($this->legacyPayload($username, $email, $whatsapp))
            );

            $this->assertSame(200, $response->getStatusCode());
            $data = $response->getData(true);
            $this->assertFalse($data['result']);
            $this->assertSame('form-validation', $data['type']);
            $this->assertSame(self::EXPECTED_ERROR, $data['msg']['email'] ?? null);
            $this->assertDatabaseMissing('user', ['username' => $username]);
            $this->assertDatabaseMissing('user', ['email' => strtolower($email)]);
        }
    }

    public function test_legacy_register_accepts_allowed_email_domains(): void
    {
        $controller = app(LegacyAuthAjaxController::class);

        foreach (['gmail.com', 'yahoo.com', 'outlook.com', 'OUTLOOK.COM'] as $domainInput) {
            $username = 'zzdlok'.Str::lower(Str::random(4));
            $email = $username.'@'.$domainInput;
            $whatsapp = '62'.random_int(1000000000, 9999999999);

            $response = $controller->register(
                $this->legacyRequest($this->legacyPayload($username, $email, $whatsapp))
            );

            $data = $response->getData(true);
            $this->assertTrue($data['result'], (string) $response->getContent());
            $this->assertSame('alert', $data['type']);
            $this->assertDatabaseHas('user', [
                'username' => $username,
                'email' => $username.'@'.strtolower($domainInput),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function webPayload(string $username, string $email): array
    {
        return [
            'email' => $email,
            'full_name' => 'Domain Rule Web',
            'username' => $username,
            'whatsapp_number' => '62'.random_int(1000000000, 9999999999),
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyPayload(string $username, string $email, string $whatsapp): array
    {
        return [
            'email' => $email,
            'full_name' => 'Domain Rule Legacy',
            'username' => $username,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'whatsapp_number' => $whatsapp,
            'terms' => '1',
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function legacyRequest(array $parameters): Request
    {
        $request = Request::create('/request/auth/register', 'POST', $parameters);

        $session = $this->app['session.store'];

        if (! $session->isStarted()) {
            $session->start();
        }

        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        return $request;
    }
}
