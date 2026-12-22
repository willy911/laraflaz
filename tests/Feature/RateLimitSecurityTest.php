<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji keamanan rate limiting (S1): memastikan limiter bernama benar-benar
 * terpasang pada route auth, AJAX legacy /request/*, dan grup API, serta
 * membatasi per IP + identifier tanpa mengunci identifier lain dari IP sama.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Payload sengaja invalid/tidak dikenal agar
 * tidak membuat atau mengubah data; CACHE_STORE=array di phpunit membuat
 * hitungan limiter bersih di setiap test.
 */
class RateLimitSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Rate limit tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    private function unique(string $prefix): string
    {
        return $prefix.'_'.Str::lower(Str::random(10));
    }

    private function assertNotThrottled(int $status, string $context): void
    {
        $this->assertNotSame(429, $status, $context.' unexpectedly returned 429.');
    }

    public function test_user_login_throttles_same_username_but_not_other_username(): void
    {
        $username = $this->unique('rllogin');

        for ($i = 1; $i <= 5; $i++) {
            $response = $this->post('/login', [
                'username' => $username,
                'password' => 'wrong-password',
            ]);

            $this->assertNotThrottled($response->getStatusCode(), 'Login attempt '.$i);
        }

        $this->post('/login', [
            'username' => $username,
            'password' => 'wrong-password',
        ])->assertStatus(429);

        $otherUsername = $this->unique('rlother');
        $response = $this->post('/login', [
            'username' => $otherUsername,
            'password' => 'wrong-password',
        ]);

        $this->assertNotThrottled($response->getStatusCode(), 'Login with different username from same IP');
    }

    public function test_admin_login_is_throttled_after_five_attempts(): void
    {
        $username = $this->unique('rladmin');

        for ($i = 1; $i <= 5; $i++) {
            $response = $this->post('/admin/login', [
                'username' => $username,
                'password' => 'wrong-password',
            ]);

            $this->assertNotThrottled($response->getStatusCode(), 'Admin login attempt '.$i);
        }

        $this->post('/admin/login', [
            'username' => $username,
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_register_is_throttled_after_five_attempts(): void
    {
        $email = $this->unique('rlreg').'@example.test';

        for ($i = 1; $i <= 5; $i++) {
            // Payload tidak lengkap: gagal validasi sebelum captcha/insert.
            $response = $this->post('/register', ['email' => $email]);

            $this->assertNotThrottled($response->getStatusCode(), 'Register attempt '.$i);
        }

        $this->post('/register', ['email' => $email])->assertStatus(429);
    }

    public function test_forgot_password_is_throttled_after_five_attempts(): void
    {
        // Format email invalid: gagal validasi sebelum captcha/database.
        $email = 'not-an-email-'.$this->unique('rlforgot');

        for ($i = 1; $i <= 5; $i++) {
            $response = $this->post('/forgot-password', ['email' => $email]);

            $this->assertNotThrottled($response->getStatusCode(), 'Forgot password attempt '.$i);
        }

        $this->post('/forgot-password', ['email' => $email])->assertStatus(429);
    }

    public function test_reset_password_is_throttled_after_five_attempts(): void
    {
        $email = $this->unique('rlreset').'@example.test';

        for ($i = 1; $i <= 5; $i++) {
            // Tanpa token/password: gagal validasi sebelum captcha/reset.
            $response = $this->post('/reset-password', ['email' => $email]);

            $this->assertNotThrottled($response->getStatusCode(), 'Reset password attempt '.$i);
        }

        $this->post('/reset-password', ['email' => $email])->assertStatus(429);
    }

    public function test_legacy_ajax_login_is_throttled_after_five_attempts(): void
    {
        $username = $this->unique('rlajax');

        for ($i = 1; $i <= 5; $i++) {
            $response = $this->postJson('/request/auth/login', [
                'username' => $username,
                'password' => 'wrong-password',
            ]);

            $this->assertNotThrottled($response->getStatusCode(), 'Legacy AJAX login attempt '.$i);
        }

        $this->postJson('/request/auth/login', [
            'username' => $username,
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_legacy_ajax_pin_is_throttled_after_five_attempts(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            // Guest langsung ditolak controller tanpa menyentuh data user.
            $response = $this->postJson('/request/auth/pin', ['pin' => '1234']);

            $this->assertNotThrottled($response->getStatusCode(), 'Legacy AJAX pin attempt '.$i);
        }

        $this->postJson('/request/auth/pin', ['pin' => '1234'])->assertStatus(429);
    }

    public function test_api_read_requests_are_throttled_after_sixty_attempts(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $response = $this->getJson('/api/v1/profile');

            $this->assertNotThrottled($response->getStatusCode(), 'API read request '.$i);
        }

        $this->getJson('/api/v1/profile')->assertStatus(429);
    }

    public function test_api_write_requests_are_throttled_after_twenty_attempts(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            // Payload kosong: gagal validasi (HTTP 200 JSON), tanpa menulis data.
            $response = $this->postJson('/api/order', []);

            $this->assertNotThrottled($response->getStatusCode(), 'API write request '.$i);
        }

        $this->postJson('/api/order', [])->assertStatus(429);
    }

    public function test_legacy_request_group_is_throttled_after_sixty_attempts(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $response = $this->getJson('/request/category/list');

            $this->assertNotThrottled($response->getStatusCode(), 'Legacy read request '.$i);
        }

        $this->getJson('/request/category/list')->assertStatus(429);
    }

    public function test_legacy_write_endpoints_are_throttled_after_twenty_attempts(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            // Guest ditolak controller lebih dulu; tidak ada data ditulis.
            $response = $this->postJson('/request/order/single', []);

            $this->assertNotThrottled($response->getStatusCode(), 'Legacy write request '.$i);
        }

        $this->postJson('/request/order/single', [])->assertStatus(429);
    }
}
