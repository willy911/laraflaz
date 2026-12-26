<?php

namespace Tests\Feature;

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * Uji login/daftar dengan akun Google (Laravel Socialite).
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua perubahan data di-rollback lewat
 * DatabaseTransactions (tabel InnoDB); tidak memakai RefreshDatabase/migrate.
 * Tabel `social_accounts` harus sudah dibuat lebih dulu di fp_test_dev.
 */
class GoogleAuthTest extends TestCase
{
    use DatabaseTransactions;

    private const CLIENT_ID = 'zz-google-client-id';

    private const CLIENT_SECRET = 'zz-google-client-secret';

    private const REDIRECT_URI = 'https://example.test/auth/google/callback';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('GoogleAuthTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'user_refferal', 'social_accounts'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('GoogleAuthTest requires the fp_test_dev '.$table.' table.');
            }
        }

        config([
            'services.google.client_id' => self::CLIENT_ID,
            'services.google.client_secret' => self::CLIENT_SECRET,
            'services.google.redirect' => self::REDIRECT_URI,
        ]);
    }

    public function test_login_and_register_pages_pass_google_auth_enabled_prop(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/login')
                ->where('googleAuthEnabled', true)
                ->etc());

        $this->get('/register')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/register')
                ->where('referrer', null)
                ->where('googleAuthEnabled', true)
                ->etc());
    }

    public function test_login_and_register_pages_disable_google_auth_when_config_incomplete(): void
    {
        config([
            'services.google.client_id' => '',
            'services.google.client_secret' => '',
            'services.google.redirect' => '',
        ]);

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/login')
                ->where('googleAuthEnabled', false)
                ->etc());

        $this->get('/register')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/register')
                ->where('referrer', null)
                ->where('googleAuthEnabled', false)
                ->etc());
    }

    public function test_redirect_stores_referral_and_redirects_to_google(): void
    {
        $driver = $this->mockGoogleDriver();
        $driver->shouldReceive('with')
            ->once()
            ->with(['prompt' => 'select_account'])
            ->andReturnSelf();
        $driver->shouldReceive('redirect')
            ->once()
            ->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth?state=zz-state'));

        $this->get('/auth/google/redirect?refferal='.urlencode('  zzga_reff  '))
            ->assertRedirect('https://accounts.google.com/o/oauth2/auth?state=zz-state')
            ->assertSessionHas('google_oauth_referral', 'zzga_reff');
    }

    public function test_redirect_without_referral_clears_previous_session_referral(): void
    {
        $driver = $this->mockGoogleDriver();
        $driver->shouldReceive('with')
            ->once()
            ->with(['prompt' => 'select_account'])
            ->andReturnSelf();
        $driver->shouldReceive('redirect')
            ->once()
            ->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth?state=zz-state'));

        $this->withSession(['google_oauth_referral' => 'zzga_old'])
            ->get('/auth/google/redirect')
            ->assertRedirect('https://accounts.google.com/o/oauth2/auth?state=zz-state')
            ->assertSessionMissing('google_oauth_referral');
    }

    public function test_callback_creates_user_social_account_and_referral_then_logs_in(): void
    {
        $referralUsername = 'zzgaref'.Str::lower(Str::random(5));
        $referrer = $this->createLegacyUser([
            'username' => $referralUsername,
            'status' => 1,
        ]);

        $googleId = 'zz-google-'.Str::lower(Str::random(12));
        $email = 'zzganew'.Str::lower(Str::random(6)).'@example.test';

        $driver = $this->mockGoogleDriver();
        $driver->shouldReceive('user')
            ->once()
            ->andReturn($this->googleUser($googleId, $email, 'Google New User', true));

        $response = $this->withSession(['google_oauth_referral' => $referralUsername])
            ->get('/auth/google/callback?state=zz-state&code=zz-code');

        $response->assertRedirect('/');
        $response->assertSessionHas('responseSuccess', 'Login berhasil !!.');
        $response->assertSessionMissing('google_oauth_referral');
        $this->assertAuthenticated('web');

        $user = User::query()->where('email', $email)->first();
        $this->assertNotNull($user);
        $this->assertSame('Google New User', $user->full_name);
        $this->assertSame('Member', $user->level);
        $this->assertSame(1, (int) $user->status);
        $this->assertSame(0.0, (float) $user->balance);
        $this->assertSame(1, (int) $user->is_verif);
        $this->assertSame('', $user->whitelist_ip);
        $this->assertNull($user->whatsapp_number);
        $this->assertNotEmpty($user->api_key);
        $this->assertNotEmpty($user->password);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]{5,12}$/', (string) $user->username);
        $this->assertSame($user->id, (int) SocialAccount::query()
            ->where('provider', 'google')
            ->where('provider_user_id', $googleId)
            ->value('user_id'));

        $this->assertDatabaseHas('social_accounts', [
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => $googleId,
            'email' => $email,
        ]);

        $this->assertDatabaseHas('user_refferal', [
            'user_id' => $referrer->id,
            'user_refferal_id' => $user->id,
        ]);
    }

    public function test_callback_generates_unique_username_when_local_part_collides(): void
    {
        $localPart = 'zzgataken'.Str::lower(Str::random(2));
        $existing = $this->createLegacyUser([
            'username' => $localPart,
            'email' => $localPart.'-existing@example.test',
        ]);

        $googleId = 'zz-google-'.Str::lower(Str::random(12));
        $email = $localPart.'@example.test';

        $driver = $this->mockGoogleDriver();
        $driver->shouldReceive('user')
            ->once()
            ->andReturn($this->googleUser($googleId, $email, 'Collision User', true));

        $this->get('/auth/google/callback')
            ->assertRedirect('/')
            ->assertSessionHas('responseSuccess', 'Login berhasil !!.');

        $user = User::query()->where('email', $email)->first();
        $this->assertNotNull($user);
        $this->assertNotSame($existing->id, $user->id);
        $this->assertNotSame($existing->username, $user->username);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]{5,12}$/', (string) $user->username);
    }

    public function test_callback_rejects_unverified_google_email(): void
    {
        $googleId = 'zz-google-'.Str::lower(Str::random(12));
        $email = 'zzgaunv'.Str::lower(Str::random(6)).'@example.test';

        $driver = $this->mockGoogleDriver();
        $driver->shouldReceive('user')
            ->once()
            ->andReturn($this->googleUser($googleId, $email, 'Unverified User', false));

        $this->get('/auth/google/callback?state=zz-state&code=zz-code')
            ->assertRedirect('/login')
            ->assertSessionHas('responseError', 'Email akun Google belum terverifikasi.');

        $this->assertGuest('web');
        $this->assertDatabaseMissing('user', ['email' => $email]);
        $this->assertDatabaseMissing('social_accounts', [
            'provider' => 'google',
            'provider_user_id' => $googleId,
        ]);
    }

    public function test_callback_rejects_inactive_user_matched_by_email(): void
    {
        $email = 'zzgadown'.Str::lower(Str::random(6)).'@example.test';
        $inactive = $this->createLegacyUser([
            'email' => $email,
            'status' => 0,
        ]);
        $googleId = 'zz-google-'.Str::lower(Str::random(12));

        $driver = $this->mockGoogleDriver();
        $driver->shouldReceive('user')
            ->once()
            ->andReturn($this->googleUser($googleId, $email, 'Inactive User', true));

        $this->get('/auth/google/callback?state=zz-state&code=zz-code')
            ->assertRedirect('/login')
            ->assertSessionHas('responseError', 'Akun anda telah di nonaktifkan !!.');

        $this->assertGuest('web');
        $this->assertDatabaseMissing('social_accounts', [
            'provider' => 'google',
            'provider_user_id' => $googleId,
        ]);
        $this->assertDatabaseMissing('social_accounts', [
            'user_id' => $inactive->id,
            'provider' => 'google',
        ]);
    }

    public function test_callback_rejects_existing_social_account_with_inactive_user(): void
    {
        $googleId = 'zz-google-'.Str::lower(Str::random(12));
        $inactive = $this->createLegacyUser(['status' => 0]);

        SocialAccount::query()->create([
            'user_id' => $inactive->id,
            'provider' => 'google',
            'provider_user_id' => $googleId,
            'email' => $inactive->email,
        ]);

        $driver = $this->mockGoogleDriver();
        $driver->shouldReceive('user')
            ->once()
            ->andReturn($this->googleUser($googleId, $inactive->email, 'Inactive Social User', true));

        $this->get('/auth/google/callback?state=zz-state&code=zz-code')
            ->assertRedirect('/login')
            ->assertSessionHas('responseError', 'Akun anda telah di nonaktifkan !!.');

        $this->assertGuest('web');
    }

    public function test_callback_existing_social_account_logs_in_without_creating_user(): void
    {
        $googleId = 'zz-google-'.Str::lower(Str::random(12));
        $existing = $this->createLegacyUser(['status' => 1]);

        SocialAccount::query()->create([
            'user_id' => $existing->id,
            'provider' => 'google',
            'provider_user_id' => $googleId,
            'email' => $existing->email,
        ]);

        $userCountBefore = User::query()->count();
        $socialCountBefore = SocialAccount::query()->count();

        $driver = $this->mockGoogleDriver();
        $driver->shouldReceive('user')
            ->once()
            ->andReturn($this->googleUser($googleId, $existing->email, 'Existing Social User', true));

        $response = $this->withSession(['google_oauth_referral' => 'zzga_referrer_ignored'])
            ->get('/auth/google/callback?state=zz-state&code=zz-code');

        $response->assertRedirect('/');
        $response->assertSessionHas('responseSuccess', 'Login berhasil !!.');
        $this->assertAuthenticatedAs($existing, 'web');
        $this->assertSame($userCountBefore, User::query()->count());
        $this->assertSame($socialCountBefore, SocialAccount::query()->count());
        $this->assertDatabaseMissing('user_refferal', [
            'user_refferal_id' => $existing->id,
        ]);
    }

    public function test_callback_with_error_query_redirects_to_login_with_flash_error(): void
    {
        Socialite::shouldReceive('driver')->never()->with('google');

        $this->get('/auth/google/callback?error=access_denied')
            ->assertRedirect('/login')
            ->assertSessionHas('responseError', 'Login dengan Google dibatalkan.');

        $this->assertGuest('web');
    }

    public function test_redirect_without_config_redirects_to_login_with_error(): void
    {
        config([
            'services.google.client_id' => '',
            'services.google.client_secret' => '',
            'services.google.redirect' => '',
        ]);
        Socialite::shouldReceive('driver')->never()->with('google');

        $this->get('/auth/google/redirect')
            ->assertRedirect('/login')
            ->assertSessionHas('responseError', 'Login dengan Google belum dikonfigurasi.');
    }

    private function mockGoogleDriver(): Mockery\MockInterface
    {
        $driver = Mockery::mock();

        Socialite::shouldReceive('driver')
            ->with('google')
            ->andReturn($driver);

        return $driver;
    }

    private function googleUser(
        string $id,
        string $email,
        string $name,
        bool $emailVerified
    ): SocialiteUser {
        return SocialiteUser::fake([
            'id' => $id,
            'nickname' => null,
            'name' => $name,
            'email' => $email,
            'avatar' => 'https://example.test/avatar.png',
            'email_verified' => $emailVerified,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createLegacyUser(array $overrides = []): User
    {
        $username = $overrides['username'] ?? 'zzga'.Str::lower(Str::random(8));
        $email = $overrides['email'] ?? $username.'@example.test';

        return User::query()->create(array_merge([
            'username' => $username,
            'password' => Hash::make('GoogleTest!2026'),
            'full_name' => 'Google Test User',
            'email' => $email,
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(60),
            'whatsapp_number' => null,
            'whitelist_ip' => '',
            'is_verif' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }
}
