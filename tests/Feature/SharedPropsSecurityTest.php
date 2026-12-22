<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji keamanan shared props Inertia: data admin dan data sensitif
 * website_config tidak boleh bocor ke halaman non-admin.
 *
 * Test ini READ-ONLY: tidak membuat/mengubah/menghapus baris apa pun.
 * User/admin diambil dari baris yang sudah ada (bila tidak ada, test
 * dilewati), hanya untuk actingAs.
 */
class SharedPropsSecurityTest extends TestCase
{
    /**
     * Whitelist key website_config publik yang boleh dikirim ke browser.
     *
     * @var list<string>
     */
    private const PUBLIC_WEBSITE_CONFIG_KEYS = [
        'title',
        'short_title',
        'logo',
        'logo_sm',
        'favicon',
        'meta_tags_author',
        'meta_tags_description',
        'meta_tags_image',
        'meta_tags_keywords',
        'footer',
        'footer_website',
        'landing_title',
        'landing_slogan_text',
        'landing_header_img',
        'landing_color_bg',
        'landing_about_us',
        'landing_faq_question',
        'landing_faq_answer',
        'landing_widget_header',
        'landing_widget_body',
        'landing_widget_icon',
        'landing_total_order',
        'landing_total_user',
        'landing_total_service',
        'social_media_facebook',
        'social_media_instagram',
        'social_media_twitter',
        'social_media_whatsapp',
        'social_media_youtube',
        'contact_address',
        'contact_email',
        'contact_phone_number',
        'order_info',
        'order_info_type',
        'deposit_info',
        'deposit_info_type',
        'register_show',
        'register_tos',
        'register_verif',
        'captcha_is_true',
        'recaptcha_site_key',
        'turnstile_is_true',
        'turnstile_site_key',
        'monitoring_show',
        'hall_of_fame_show',
        'last_orders_marquee_show',
    ];

    /**
     * Key internal yang tidak boleh muncul di websiteConfig/configs.website.
     *
     * @var list<string>
     */
    private const INTERNAL_WEBSITE_CONFIG_KEYS = [
        'smtp_host',
        'smtp_port',
        'smtp_username',
        'smtp_password',
        'smtp_auth',
        'smtp_encryption',
        'smtp_from',
        'qrisneo',
        'qrisdana',
        'flazpay_merchant_id',
        'flazpay_client_id',
        'flazpay_client_secret',
        'tripay_merchant_code',
        'tripay_api_key',
        'tripay_private_key',
        'waysender_sender',
        'waysender_endpoint',
        'waysender_api_key',
        'cekmutasi_token',
        'borneo_gateway_token',
        'cdn_url',
        'cdn_endpoint',
        'cdn_bucket',
        'cdn_region',
        'cdn_access_key_id',
        'cdn_secret_access_key',
        'kpi_target_order_monthly',
        'kpi_target_revenue_monthly',
        'kpi_target_profit_monthly',
        'bonus_refferal',
        'limit_order',
        'tags_header',
        'tags_body',
        'color_theme',
        'is_website_under_maintenance',
        'recaptcha_secret_key',
        'turnstile_secret_key',
    ];

    /**
     * Key sensitif yang tidak boleh ada di auth.user.
     *
     * @var list<string>
     */
    private const SENSITIVE_USER_KEYS = [
        'verification_key',
        'password',
        'pin',
        'api_key',
        'token',
        'remember_token',
        'log_token',
        'whitelist_ip',
    ];

    /**
     * Allowlist exact field auth.user yang boleh dikirim ke browser.
     *
     * @var list<string>
     */
    private const SHARED_USER_FIELDS = [
        'id',
        'username',
        'full_name',
        'email',
        'whatsapp_number',
        'balance',
        'level',
        'status',
        'is_verif',
        'is_read_popup',
        'mode',
        'layout',
        'created_at',
        'updated_at',
    ];

    /**
     * Allowlist exact field auth.admin yang boleh dikirim ke browser.
     *
     * @var list<string>
     */
    private const SHARED_ADMIN_FIELDS = [
        'id',
        'username',
        'full_name',
        'level',
    ];

    /**
     * Kolom admin yang tidak boleh ikut shared props.
     *
     * @var list<string>
     */
    private const SENSITIVE_ADMIN_KEYS = [
        'password',
        'access',
        'remember_token',
    ];

    /**
     * Contoh key publik yang wajib tetap ada bila memang ada di DB.
     *
     * @var list<string>
     */
    private const REQUIRED_PUBLIC_KEYS = [
        'title',
        'landing_color_bg',
        'order_info',
        'deposit_info',
        'social_media_whatsapp',
        'last_orders_marquee_show',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('SharedPropsSecurityTest requires DB_DATABASE=fp_test_dev.');
        }
    }

    public function test_user_dashboard_does_not_leak_admin_or_sensitive_config_with_admin_guard_active(): void
    {
        $user = User::query()->orderBy('id')->first();
        $admin = Admin::query()->orderBy('id')->first();

        if (! $user) {
            $this->markTestSkipped('Tidak ada baris user di database untuk actingAs read-only.');
        }

        if (! $admin) {
            $this->markTestSkipped('Tidak ada baris admin di database untuk actingAs read-only.');
        }

        $rawConfig = DB::table('website_config')->pluck('value', 'name')->all();
        $expectedPresent = $this->expectedRequiredKeys($rawConfig);

        $rawUser = DB::table('user')->where('id', $user->getKey())->first();

        // Kedua guard aktif sekaligus (skenario admin juga membuka /dashboard).
        // actingAs(..., 'admin') memindahkan default guard ke admin; kembalikan
        // ke web agar request berjalan seperti produksi (default guard web).
        $this->actingAs($user, 'web');
        $this->actingAs($admin, 'admin');
        $this->app['auth']->shouldUse('web');

        $response = $this->get('/dashboard');
        $response->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->component('user/dashboard')
            ->where('auth.admin', null)
            ->where('auth.user', function ($authUser) use ($user): bool {
                $authUser = $this->normalize($authUser);
                $this->assertIsArray($authUser);
                $this->assertSame((int) $user->getKey(), (int) ($authUser['id'] ?? 0));
                $this->assertSame(
                    $this->sortedKeys(self::SHARED_USER_FIELDS),
                    $this->sortedKeys(array_keys($authUser)),
                    'auth.user harus berupa array allowlist exact (bukan model penuh).'
                );

                foreach (self::SENSITIVE_USER_KEYS as $sensitiveKey) {
                    $this->assertArrayNotHasKey(
                        $sensitiveKey,
                        $authUser,
                        "auth.user tidak boleh memuat key sensitif {$sensitiveKey}."
                    );
                }

                $this->assertArrayNotHasKey('whitelist_ip', $authUser, 'whitelist_ip tidak boleh bocor lewat auth.user.');

                return true;
            })
            ->missing('unreadTicketsCountAdmin')
            ->whereType('captcha', 'array')
            ->whereType('cdnURL', 'string')
            ->where('websiteConfig', function ($config) use ($expectedPresent): bool {
                return $this->assertSafeWebsiteConfig($config, $expectedPresent);
            })
            ->where('configs.website', function ($config) use ($expectedPresent): bool {
                return $this->assertSafeWebsiteConfig($config, $expectedPresent);
            })
            ->etc());

        $content = (string) $response->getContent();

        $this->assertStringNotContainsString(
            'whitelist_ip',
            $content,
            'Response tidak boleh memuat key whitelist_ip.'
        );
        $this->assertResponseDoesNotContain((string) $admin->username, $content, 'username admin');

        if ($rawUser !== null
            && is_string($rawUser->verification_key ?? null)
            && strlen($rawUser->verification_key) >= 8) {
            $this->assertResponseDoesNotContain(
                $rawUser->verification_key,
                $content,
                'verification_key user'
            );
        }
    }

    public function test_guest_landing_does_not_leak_admin_when_admin_guard_active(): void
    {
        $admin = Admin::query()->orderBy('id')->first();

        if (! $admin) {
            $this->markTestSkipped('Tidak ada baris admin di database untuk actingAs read-only.');
        }

        // Sesi admin aktif, tetapi default guard tetap web seperti produksi
        // saat admin membuka halaman publik (bukan /admin).
        $this->actingAs($admin, 'admin');
        $this->app['auth']->shouldUse('web');

        $response = $this->get('/');
        $response->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->component('guest/Landing')
            ->where('auth.user', null)
            ->where('auth.admin', null)
            ->missing('unreadTicketsCountAdmin')
            ->whereType('unread_ticket', 'integer')
            ->where('unread_ticket', 0)
            ->etc());

        $this->assertResponseDoesNotContain(
            (string) $admin->username,
            (string) $response->getContent(),
            'username admin'
        );
    }

    public function test_admin_area_still_receives_admin_auth_and_unread_tickets_count_admin(): void
    {
        $admin = Admin::query()->orderBy('id')->first();

        if (! $admin) {
            $this->markTestSkipped('Tidak ada baris admin di database untuk actingAs read-only.');
        }

        $this->actingAs($admin, 'admin');

        $this->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Dashboard')
                ->where('auth.user', null)
                ->where('auth.admin', function ($authAdmin) use ($admin): bool {
                    $authAdmin = $this->normalize($authAdmin);
                    $this->assertIsArray($authAdmin);
                    $this->assertSame((int) $admin->getKey(), (int) ($authAdmin['id'] ?? 0));
                    $this->assertSame((string) $admin->username, (string) ($authAdmin['username'] ?? ''));
                    $this->assertSame(
                        $this->sortedKeys(self::SHARED_ADMIN_FIELDS),
                        $this->sortedKeys(array_keys($authAdmin)),
                        'auth.admin harus berupa array allowlist exact (bukan model penuh).'
                    );

                    foreach (self::SENSITIVE_ADMIN_KEYS as $sensitiveKey) {
                        $this->assertArrayNotHasKey(
                            $sensitiveKey,
                            $authAdmin,
                            "auth.admin tidak boleh memuat key sensitif {$sensitiveKey}."
                        );
                    }

                    return true;
                })
                ->whereType('unreadTicketsCountAdmin', 'integer')
                ->where(
                    'unreadTicketsCountAdmin',
                    fn ($count): bool => is_int($count) && $count >= 0
                )
                ->etc());
    }

    public function test_user_and_admin_models_hide_whitelist_ip_and_use_fillable_allowlists(): void
    {
        $user = new User;
        $this->assertContains('whitelist_ip', $user->getHidden(), 'User::$hidden harus memuat whitelist_ip.');

        $expectedUserFillable = [
            'username',
            'password',
            'full_name',
            'email',
            'balance',
            'level',
            'status',
            'api_key',
            'whatsapp_number',
            'pin',
            'verification_key',
            'is_verif',
            'log_token',
            'token',
            'created_at',
            'updated_at',
            'is_read_popup',
            'mode',
            'layout',
            'whitelist_ip',
        ];

        $userFillable = $user->getFillable();
        $this->assertNotContains('id', $userFillable, 'id tidak boleh mass-assignable.');
        $this->assertNotContains('remember_token', $userFillable, 'remember_token tidak boleh mass-assignable.');
        $this->assertSame(
            $this->sortedKeys($expectedUserFillable),
            $this->sortedKeys($userFillable),
            'User::$fillable harus allowlist kolom nyata.'
        );

        // Kolom di luar allowlist dibuang saat mass assignment.
        $probeUser = new User(['id' => 999999, 'remember_token' => 'zz-probe-token']);
        $this->assertNull($probeUser->getKey());
        $this->assertNull($probeUser->getAttribute('remember_token'));

        $admin = new Admin;
        $this->assertContains('password', $admin->getHidden());
        $this->assertContains('remember_token', $admin->getHidden());

        $expectedAdminFillable = [
            'username',
            'password',
            'full_name',
            'level',
            'access',
        ];

        $adminFillable = $admin->getFillable();
        $this->assertNotContains('id', $adminFillable, 'id tidak boleh mass-assignable.');
        $this->assertNotContains('remember_token', $adminFillable, 'remember_token tidak boleh mass-assignable.');
        $this->assertSame(
            $this->sortedKeys($expectedAdminFillable),
            $this->sortedKeys($adminFillable),
            'Admin::$fillable harus allowlist kolom nyata.'
        );

        $probeAdmin = new Admin(['id' => 999999, 'remember_token' => 'zz-probe-token']);
        $this->assertNull($probeAdmin->getKey());
        $this->assertNull($probeAdmin->getAttribute('remember_token'));
    }

    /**
     * Urutkan key secara deterministik untuk perbandingan allowlist exact.
     *
     * @param  array<int, int|string>  $keys
     * @return list<string>
     */
    private function sortedKeys(array $keys): array
    {
        $normalized = array_map('strval', array_values($keys));
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * Key publik contoh yang benar-benar ada di DB beserta nilainya.
     *
     * @param  array<string, mixed>  $rawConfig
     * @return array<string, string>
     */
    private function expectedRequiredKeys(array $rawConfig): array
    {
        $expected = [];

        foreach (self::REQUIRED_PUBLIC_KEYS as $key) {
            if (array_key_exists($key, $rawConfig)) {
                $expected[$key] = (string) ($rawConfig[$key] ?? '');
            }
        }

        return $expected;
    }

    /**
     * Pastikan websiteConfig/configs.website hanya berisi key whitelist
     * publik dan tidak memuat key internal.
     *
     * @param  array<string, string>  $expectedPresent
     */
    private function assertSafeWebsiteConfig(mixed $config, array $expectedPresent): bool
    {
        $config = $this->normalize($config);
        $this->assertIsArray($config);

        $keys = array_map('strval', array_keys($config));

        $internalFound = array_values(array_intersect($keys, self::INTERNAL_WEBSITE_CONFIG_KEYS));
        $this->assertSame(
            [],
            $internalFound,
            'websiteConfig tidak boleh memuat key internal: '.implode(', ', $internalFound)
        );

        $notWhitelisted = array_values(array_diff($keys, self::PUBLIC_WEBSITE_CONFIG_KEYS));
        $this->assertSame(
            [],
            $notWhitelisted,
            'websiteConfig hanya boleh memuat key whitelist publik, ditemukan: '.implode(', ', $notWhitelisted)
        );

        foreach ($expectedPresent as $key => $value) {
            $this->assertArrayHasKey($key, $config, "Key publik {$key} harus tetap ada bila ada di DB.");
            $this->assertSame($value, (string) ($config[$key] ?? ''), "Nilai key publik {$key} harus dipertahankan.");
        }

        return true;
    }

    private function assertResponseDoesNotContain(string $needle, string $content, string $label): void
    {
        if ($needle === '') {
            return;
        }

        $this->assertStringNotContainsString($needle, $content, "Response tidak boleh memuat {$label}.");

        $escaped = substr((string) json_encode($needle), 1, -1);

        if ($escaped !== '' && $escaped !== $needle) {
            $this->assertStringNotContainsString($escaped, $content, "Response tidak boleh memuat {$label} (escaped).");
        }
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalize($item);
            }

            return $normalized;
        }

        return $value;
    }
}
