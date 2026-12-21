<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\WebsiteConfigController;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji halaman admin website-config (parity 13 seksi CI + seksi CDN + upload + smtp-test).
 *
 * WAJIB DB_DATABASE=fp_test_dev. Snapshot nilai website_config yang
 * disentuh test disimpan dan dikembalikan persis di tearDown; file upload
 * disposable (zz_webconfig_old_* dan hasil upload 32-hex) ikut dibersihkan.
 * Nilai secret asli tidak pernah dicetak.
 */
class AdminWebsiteConfigTest extends TestCase
{
    private const TEST_USERNAME = 'zz_admin_webconfig';

    private const UPLOAD_RELATIVE_PREFIX = 'assets/upload/';

    /** @var list<string> */
    private const SECRET_KEYS = [
        'smtp_password',
        'tripay_private_key',
        'tripay_api_key',
        'flazpay_client_secret',
        'flazpay_client_id',
        'recaptcha_secret_key',
        'turnstile_secret_key',
        'cekmutasi_token',
        'borneo_gateway_token',
        'gopay_callback_secret',
        'waysender_api_key',
        'cdn_secret_access_key',
    ];

    /** @var array<string, int> */
    private const EXPECTED_SECTION_COUNTS = [
        'profile' => 13,
        'landing_page' => 13,
        'social_media_contact' => 8,
        'information_page' => 4,
        'smtp' => 7,
        'tags' => 2,
        'register' => 3,
        'recaptcha' => 6,
        'tripay' => 3,
        'flazpay' => 3,
        'waysender' => 3,
        'others' => 11,
        'qrisneo' => 2,
        'cdn' => 6,
    ];

    /** @var list<string> */
    private const HIDDEN_KEYS = [
        'color_theme',
        'footer_website',
        'cekmutasi_token',
        'borneo_gateway_token',
    ];

    /**
     * Key website_config yang nilainya boleh disentuh test ini.
     *
     * @var list<string>
     */
    private const SNAPSHOT_KEYS = [
        'title',
        'short_title',
        'footer',
        'meta_tags_description',
        'meta_tags_keywords',
        'meta_tags_author',
        'logo',
        'color_theme',
        'footer_website',
        'is_website_under_maintenance',
        'landing_title',
        'landing_slogan_text',
        'landing_about_us',
        'landing_color_bg',
        'landing_widget_icon',
        'landing_widget_header',
        'landing_widget_body',
        'landing_faq_question',
        'landing_faq_answer',
        'register_show',
        'register_verif',
        'register_tos',
        'captcha_is_true',
        'recaptcha_site_key',
        'recaptcha_secret_key',
        'turnstile_is_true',
        'turnstile_site_key',
        'turnstile_secret_key',
        'contact_email',
        'smtp_from',
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'smtp_password',
        'smtp_auth',
        'tripay_api_key',
        'flazpay_client_secret',
        'flazpay_client_id',
        'flazpay_merchant_id',
        'cekmutasi_token',
        'borneo_gateway_token',
        'cdn_url',
        'cdn_endpoint',
        'cdn_bucket',
        'cdn_region',
        'cdn_access_key_id',
        'cdn_secret_access_key',
        'last_orders_marquee_show',
        'gopay_callback_secret',
    ];

    /** @var array<string, array{id: int, value: string|null}|null> */
    private array $snapshot = [];

    private bool $snapshotReady = false;

    private string $uploadDir = '';

    /** @var list<string> */
    private array $uploadBaseline = [];

    /** @var list<string> */
    private array $cleanupFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('AdminWebsiteConfigTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->uploadDir = public_path('assets/upload');
        File::ensureDirectoryExists($this->uploadDir);

        foreach (glob($this->uploadDir.DIRECTORY_SEPARATOR.'zz_webconfig_old_*') ?: [] as $stale) {
            @unlink($stale);
        }

        $this->uploadBaseline = $this->listUploadFiles();

        $this->cleanupTestAdmin();
        DB::table('website_config')->where('name', 'like', 'zz_webconfig_%')->delete();

        $this->snapshotWebsiteConfig();
        $this->snapshotReady = true;

        $this->makeTestAdmin();

        $admin = Admin::query()->where('username', self::TEST_USERNAME)->first();
        $this->assertNotNull($admin, 'Test admin must be created.');
        $this->actingAs($admin, 'admin');
        $this->assertTrue(auth('admin')->check());
    }

    protected function tearDown(): void
    {
        try {
            $this->restoreWebsiteConfig();
            DB::table('website_config')->where('name', 'like', 'zz_webconfig_%')->delete();
            $this->cleanupUploadFiles();
            $this->cleanupTestAdmin();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil assertion test.
        } finally {
            parent::tearDown();
        }
    }

    public function test_website_config_index_maps_13_sections_with_metadata_hidden_and_masked_secrets(): void
    {
        $this->assertTrue(Route::has('admin.website-config.index'));
        $this->assertTrue(Route::has('admin.website-config.update'));
        $this->assertTrue(Route::has('admin.website-config.smtp-test'));

        $request = $this->inertiaRequest('/admin/website-config');
        $inertia = app(WebsiteConfigController::class)->index();
        $this->assertInstanceOf(InertiaResponse::class, $inertia);

        $payload = $inertia->toResponse($request)->getData(true);
        $this->assertSame('admin/settings/index', $payload['component'] ?? null);

        $props = $payload['props'] ?? [];
        $this->assertArrayHasKey('tabs', $props);
        $tabs = $props['tabs'];
        $this->assertIsArray($tabs);

        $this->assertSame(array_keys(self::EXPECTED_SECTION_COUNTS), array_keys($tabs));

        $flat = [];
        foreach (self::EXPECTED_SECTION_COUNTS as $section => $minimumCount) {
            $this->assertIsArray($tabs[$section], "Tabs {$section} harus berupa array.");
            $this->assertGreaterThanOrEqual(
                $minimumCount,
                count($tabs[$section]),
                "Seksi {$section} harus memuat minimal {$minimumCount} item."
            );

            foreach ($tabs[$section] as $item) {
                $this->assertIsArray($item);
                foreach (['name', 'label', 'value', 'secret', 'filled', 'hidden', 'type'] as $field) {
                    $this->assertArrayHasKey($field, $item, "Item seksi {$section} harus punya field {$field}.");
                }

                $name = (string) $item['name'];
                $this->assertNotSame('', $name);
                $this->assertArrayNotHasKey($name, $flat, "Key {$name} tidak boleh terpetakan lebih dari sekali.");
                $flat[$name] = $item;

                $this->assertIsString($item['label']);
                $this->assertNotSame('', trim($item['label']));
                $this->assertIsBool($item['secret']);
                $this->assertIsBool($item['filled']);
                $this->assertIsBool($item['hidden']);
                $this->assertIsString($item['type']);
            }
        }

        $this->assertGreaterThanOrEqual(84, count($flat), '14 seksi harus memuat seluruh 84 key kanonis.');

        // Key hidden non-CI tetap ada di tabs dengan hidden=true.
        foreach (self::HIDDEN_KEYS as $hiddenKey) {
            $this->assertArrayHasKey($hiddenKey, $flat, "Key hidden {$hiddenKey} harus tetap ada di tabs.");
            $this->assertTrue($flat[$hiddenKey]['hidden'] ?? false, "{$hiddenKey} harus hidden=true.");
        }
        $this->assertFalse($flat['title']['hidden'] ?? true, 'title bukan key hidden.');

        // Metadata kontrol CI ikut terbawa.
        $this->assertSame('image', $flat['logo']['type'] ?? null);
        $this->assertArrayHasKey('preview_url', $flat['logo']);
        $this->assertSame('switch', $flat['smtp_auth']['type'] ?? null);
        $this->assertSame('select', $flat['smtp_encryption']['type'] ?? null);
        $this->assertSame(['0', 'ssl', 'tls'], array_map('strval', array_keys($flat['smtp_encryption']['options'] ?? [])));
        $this->assertSame('radio', $flat['order_info_type']['type'] ?? null);
        $this->assertSame(['modal', 'no-modal'], array_keys($flat['order_info_type']['options'] ?? []));

        // Semua SECRET_KEYS wajib secret=true, value kosong atau MASK.
        foreach (self::SECRET_KEYS as $secretKey) {
            $this->assertArrayHasKey($secretKey, $flat, "Secret key {$secretKey} harus terpetakan.");
            $item = $flat[$secretKey];
            $this->assertTrue($item['secret'] ?? false, "{$secretKey} harus secret=true.");

            $stored = DB::table('website_config')->where('name', $secretKey)->value('value');
            $hasValue = $stored !== null && (string) $stored !== '';

            if ($hasValue) {
                $this->assertTrue($item['filled'] ?? false, "{$secretKey} terisi harus filled=true.");
                $this->assertSame('••••••••', $item['value'] ?? null, "{$secretKey} harus di-mask.");
            } else {
                $this->assertFalse($item['filled'] ?? true, "{$secretKey} kosong harus filled=false.");
                $this->assertSame('', $item['value'] ?? null, "{$secretKey} kosong harus value kosong.");
            }
        }

        // Nilai secret asli tidak boleh muncul di props (tanpa mencetak nilainya).
        $serialized = (string) json_encode($props);
        foreach (self::SECRET_KEYS as $secretKey) {
            $stored = DB::table('website_config')->where('name', $secretKey)->value('value');
            if ($stored !== null && (string) $stored !== '') {
                $this->assertFalse(
                    str_contains($serialized, (string) $stored),
                    "Props tidak boleh memuat nilai asli {$secretKey}."
                );
            }
        }

        // Key ekstra di DB masuk tabs['others'] dengan hidden=true.
        $extraKey = 'zz_webconfig_extra_'.Str::lower(Str::random(6));
        DB::table('website_config')->insert(['name' => $extraKey, 'value' => 'extra-value']);

        try {
            $extraPayload = app(WebsiteConfigController::class)
                ->index()
                ->toResponse($request)
                ->getData(true);
            $extraTabs = $extraPayload['props']['tabs'] ?? [];

            $extraItem = null;
            foreach ($extraTabs['others'] ?? [] as $candidate) {
                if (($candidate['name'] ?? null) === $extraKey) {
                    $extraItem = $candidate;
                    break;
                }
            }

            $this->assertNotNull($extraItem, 'Key ekstra DB harus muncul di tabs others.');
            $this->assertTrue($extraItem['hidden'] ?? false, 'Key ekstra DB harus hidden=true.');
            $this->assertSame('extra-value', $extraItem['value'] ?? null);
        } finally {
            DB::table('website_config')->where('name', $extraKey)->delete();
        }
    }

    public function test_update_landing_page_stores_json_arrays_and_normalizes_switches(): void
    {
        $widgetIcons = ['fa fa-star', 'fa fa-bolt'];
        $widgetHeaders = ['Cepat', 'Murah'];
        $widgetBodies = ['Proses cepat', 'Harga murah'];
        $faqQuestions = ['Bagaimana cara order?', 'Apakah bisa refund?'];
        $faqAnswers = ['Pilih layanan lalu isi target.', 'Bisa sesuai syarat.'];

        $response = $this->post('/admin/website-config', [
            'section' => 'landing_page',
            'values' => [
                'landing_page' => array_merge($this->landingRequiredValues(), [
                    'landing_widget_icon' => $widgetIcons,
                    'landing_widget_header' => $widgetHeaders,
                    'landing_widget_body' => $widgetBodies,
                    'landing_faq_question' => $faqQuestions,
                    'landing_faq_answer' => $faqAnswers,
                ]),
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess');

        foreach ([
            'landing_widget_icon' => $widgetIcons,
            'landing_widget_header' => $widgetHeaders,
            'landing_widget_body' => $widgetBodies,
            'landing_faq_question' => $faqQuestions,
            'landing_faq_answer' => $faqAnswers,
        ] as $key => $expected) {
            $stored = (string) DB::table('website_config')->where('name', $key)->value('value');
            $this->assertNotSame('', $stored, "{$key} harus tersimpan.");
            $this->assertSame($expected, json_decode($stored, true), "{$key} harus tersimpan sebagai JSON array.");
        }

        $this->assertSame(
            $this->landingRequiredValues()['landing_title'],
            (string) DB::table('website_config')->where('name', 'landing_title')->value('value')
        );

        // Switch profile: 'on' -> 'on', '' -> ''.
        $profileOn = $this->post('/admin/website-config', [
            'section' => 'profile',
            'values' => [
                'profile' => array_merge($this->profileRequiredValues(), [
                    'is_website_under_maintenance' => 'on',
                ]),
            ],
        ]);
        $profileOn->assertRedirect();
        $profileOn->assertSessionHas('responseSuccess');
        $this->assertSame(
            'on',
            (string) DB::table('website_config')->where('name', 'is_website_under_maintenance')->value('value')
        );

        $profileOff = $this->post('/admin/website-config', [
            'section' => 'profile',
            'values' => [
                'profile' => array_merge($this->profileRequiredValues(), [
                    'is_website_under_maintenance' => '',
                ]),
            ],
        ]);
        $profileOff->assertRedirect();
        $this->assertSame(
            '',
            (string) DB::table('website_config')->where('name', 'is_website_under_maintenance')->value('value')
        );

        // Nilai boolean longgar ('true'/'1'/'yes') dinormalisasi ke 'on', sisanya ''.
        $register = $this->post('/admin/website-config', [
            'section' => 'register',
            'values' => [
                'register' => [
                    'register_show' => 'true',
                    'register_verif' => '0',
                    'register_tos' => 'Syarat uji.',
                ],
            ],
        ]);
        $register->assertRedirect();
        $this->assertSame('on', (string) DB::table('website_config')->where('name', 'register_show')->value('value'));
        $this->assertSame('', (string) DB::table('website_config')->where('name', 'register_verif')->value('value'));
    }

    public function test_hidden_non_ci_keys_remain_whitelisted_for_update(): void
    {
        $response = $this->post('/admin/website-config', [
            'section' => 'profile',
            'values' => [
                'profile' => array_merge($this->profileRequiredValues(), [
                    'color_theme' => 'zz-theme-value',
                    'footer_website' => 'zz-footer-value',
                ]),
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess');
        $this->assertSame(
            'zz-theme-value',
            (string) DB::table('website_config')->where('name', 'color_theme')->value('value')
        );
        $this->assertSame(
            'zz-footer-value',
            (string) DB::table('website_config')->where('name', 'footer_website')->value('value')
        );

        $others = $this->post('/admin/website-config', [
            'section' => 'others',
            'values' => [
                'others' => [
                    'cekmutasi_token' => 'zz-cekmutasi-token-value',
                    'borneo_gateway_token' => 'zz-borneo-token-value',
                ],
            ],
        ]);
        $others->assertRedirect();
        $others->assertSessionHas('responseSuccess');
        $this->assertSame(
            'zz-cekmutasi-token-value',
            (string) DB::table('website_config')->where('name', 'cekmutasi_token')->value('value')
        );
        $this->assertSame(
            'zz-borneo-token-value',
            (string) DB::table('website_config')->where('name', 'borneo_gateway_token')->value('value')
        );
    }

    public function test_flazpay_section_saves_masks_secret_and_ignores_legacy_paydisini_key(): void
    {
        // Siapkan row legacy paydisini_api_key (bila sudah ada, snapshot dulu).
        $legacyRow = DB::table('website_config')
            ->where('name', 'paydisini_api_key')
            ->orderBy('id')
            ->first(['id', 'value']);
        $legacyExisted = $legacyRow !== null;
        $legacyOriginal = $legacyRow !== null && $legacyRow->value !== null ? (string) $legacyRow->value : null;

        if ($legacyExisted) {
            DB::table('website_config')->where('id', $legacyRow->id)->update(['value' => 'zz-legacy-paydisini-key']);
        } else {
            DB::table('website_config')->insert([
                'name' => 'paydisini_api_key',
                'value' => 'zz-legacy-paydisini-key',
            ]);
        }

        try {
            $response = $this->post('/admin/website-config', [
                'section' => 'flazpay',
                'values' => [
                    'flazpay' => [
                        'flazpay_client_id' => 'zz-flazpay-client-id',
                        'flazpay_merchant_id' => 'zz-flazpay-merchant-id',
                        'flazpay_client_secret' => 'zz-flazpay-client-secret',
                    ],
                ],
            ]);

            $response->assertRedirect();
            $response->assertSessionHas('responseSuccess');

            $this->assertSame(
                'zz-flazpay-client-id',
                (string) DB::table('website_config')->where('name', 'flazpay_client_id')->value('value')
            );
            $this->assertSame(
                'zz-flazpay-merchant-id',
                (string) DB::table('website_config')->where('name', 'flazpay_merchant_id')->value('value')
            );
            $this->assertSame(
                'zz-flazpay-client-secret',
                (string) DB::table('website_config')->where('name', 'flazpay_client_secret')->value('value')
            );

            // Index: seksi flazpay ada, secret ter-mask, dan legacy
            // paydisini_api_key tidak muncul di tabs maupun props.
            $request = $this->inertiaRequest('/admin/website-config');
            $payload = app(WebsiteConfigController::class)->index()->toResponse($request)->getData(true);
            $props = $payload['props'] ?? [];
            $serialized = (string) json_encode($props);

            $this->assertFalse(
                str_contains($serialized, 'zz-flazpay-client-secret'),
                'Props tidak boleh memuat nilai asli flazpay_client_secret.'
            );
            $this->assertFalse(
                str_contains($serialized, 'zz-flazpay-client-id'),
                'Props tidak boleh memuat nilai asli flazpay_client_id.'
            );
            $this->assertFalse(
                str_contains($serialized, 'zz-legacy-paydisini-key'),
                'Props tidak boleh memuat nilai lama paydisini_api_key.'
            );

            $flat = [];
            foreach ($props['tabs'] ?? [] as $items) {
                foreach ((array) $items as $item) {
                    if (isset($item['name'])) {
                        $flat[(string) $item['name']] = $item;
                    }
                }
            }

            $this->assertArrayNotHasKey('paydisini_api_key', $flat, 'Key legacy paydisini_api_key tidak boleh tampil di tabs.');
            foreach (['flazpay_client_id', 'flazpay_merchant_id', 'flazpay_client_secret'] as $key) {
                $this->assertArrayHasKey($key, $flat, "{$key} harus ada di tabs flazpay.");
            }
            foreach (['flazpay_client_id', 'flazpay_client_secret'] as $secretKey) {
                $this->assertTrue($flat[$secretKey]['secret'] ?? false, "{$secretKey} harus secret=true.");
                $this->assertTrue($flat[$secretKey]['filled'] ?? false, "{$secretKey} terisi harus filled=true.");
                $this->assertSame('••••••••', $flat[$secretKey]['value'] ?? null, "{$secretKey} harus di-mask.");
            }
            $this->assertSame('zz-flazpay-merchant-id', $flat['flazpay_merchant_id']['value'] ?? null);

            // Secret kosong / placeholder tidak menimpa nilai lama.
            foreach (['', '••••••••'] as $submittedSecret) {
                $preserve = $this->post('/admin/website-config', [
                    'section' => 'flazpay',
                    'values' => [
                        'flazpay' => [
                            'flazpay_merchant_id' => 'zz-flazpay-merchant-id-updated',
                            'flazpay_client_id' => $submittedSecret,
                            'flazpay_client_secret' => $submittedSecret,
                        ],
                    ],
                ]);
                $preserve->assertRedirect();
                $preserve->assertSessionHas('responseSuccess');
                $this->assertSame(
                    'zz-flazpay-merchant-id-updated',
                    (string) DB::table('website_config')->where('name', 'flazpay_merchant_id')->value('value')
                );
                $this->assertSame(
                    'zz-flazpay-client-id',
                    (string) DB::table('website_config')->where('name', 'flazpay_client_id')->value('value'),
                    'Secret kosong/placeholder harus mempertahankan flazpay_client_id.'
                );
                $this->assertSame(
                    'zz-flazpay-client-secret',
                    (string) DB::table('website_config')->where('name', 'flazpay_client_secret')->value('value'),
                    'Secret kosong/placeholder harus mempertahankan flazpay_client_secret.'
                );
            }

            // Nilai secret baru non-kosong mengganti nilai lama.
            $replace = $this->post('/admin/website-config', [
                'section' => 'flazpay',
                'values' => [
                    'flazpay' => [
                        'flazpay_client_secret' => 'zz-flazpay-client-secret-new',
                    ],
                ],
            ]);
            $replace->assertRedirect();
            $replace->assertSessionHas('responseSuccess');
            $this->assertSame(
                'zz-flazpay-client-secret-new',
                (string) DB::table('website_config')->where('name', 'flazpay_client_secret')->value('value')
            );

            // Seksi paydisini sudah tidak ada -> ditolak.
            $oldSection = $this->post('/admin/website-config', [
                'section' => 'paydisini',
                'values' => [
                    'paydisini' => [
                        'paydisini_api_key' => 'zz-should-not-save',
                    ],
                ],
            ]);
            $oldSection->assertRedirect();
            $this->assertSame('Seksi pengaturan tidak valid.', session('responseError'));

            // Key legacy paydisini_api_key tidak boleh diupdate via others
            // (IGNORED_LEGACY_KEYS) dan nilai lamanya tidak berubah.
            $others = $this->post('/admin/website-config', [
                'section' => 'others',
                'values' => [
                    'others' => [
                        'paydisini_api_key' => 'zz-should-not-save',
                    ],
                ],
            ]);
            $others->assertRedirect();
            $this->assertNotSame('', (string) session('responseError'));
            $this->assertSame(
                'zz-legacy-paydisini-key',
                (string) DB::table('website_config')->where('name', 'paydisini_api_key')->value('value'),
                'paydisini_api_key legacy tidak boleh berubah lewat seksi others.'
            );
        } finally {
            if ($legacyExisted) {
                DB::table('website_config')->where('id', $legacyRow->id)->update(['value' => $legacyOriginal]);
            } else {
                DB::table('website_config')->where('name', 'paydisini_api_key')->delete();
            }
        }
    }

    public function test_profile_logo_upload_stores_random_name_and_removes_old_file(): void
    {
        $oldName = 'zz_webconfig_old_'.Str::lower(Str::random(12)).'.png';
        $oldPath = $this->uploadDir.DIRECTORY_SEPARATOR.$oldName;
        file_put_contents($oldPath, 'disposable-old-image');
        $this->cleanupFiles[] = $oldPath;

        DB::table('website_config')->updateOrInsert(
            ['name' => 'logo'],
            ['value' => self::UPLOAD_RELATIVE_PREFIX.$oldName]
        );

        $file = UploadedFile::fake()->image('logo.png', 120, 120);

        $response = $this->post('/admin/website-config', [
            'section' => 'profile',
            'values' => [
                'profile' => $this->profileRequiredValues(),
            ],
            'logo' => $file,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess');

        $stored = (string) DB::table('website_config')->where('name', 'logo')->value('value');
        $this->assertMatchesRegularExpression(
            '#^assets/upload/[0-9a-f]{32}\.png$#',
            $stored,
            'Logo harus disimpan sebagai assets/upload/<32 hex>.<ext>.'
        );

        $newPath = $this->uploadDir.DIRECTORY_SEPARATOR.basename($stored);
        $this->cleanupFiles[] = $newPath;

        $this->assertFileExists($newPath, 'File logo baru harus ada di public/assets/upload.');
        $this->assertGreaterThan(0, filesize($newPath));
        $this->assertFileDoesNotExist($oldPath, 'File logo lama harus dihapus setelah update sukses.');
    }

    public function test_profile_invalid_logo_upload_returns_error_and_keeps_existing_value(): void
    {
        $oldName = 'zz_webconfig_old_'.Str::lower(Str::random(12)).'.png';
        $oldPath = $this->uploadDir.DIRECTORY_SEPARATOR.$oldName;
        file_put_contents($oldPath, 'disposable-old-image');
        $this->cleanupFiles[] = $oldPath;

        $before = self::UPLOAD_RELATIVE_PREFIX.$oldName;
        DB::table('website_config')->updateOrInsert(['name' => 'logo'], ['value' => $before]);

        $filesBefore = $this->listUploadFiles();

        $invalid = UploadedFile::fake()->create('logo.txt', 12, 'text/plain');

        $response = $this->post('/admin/website-config', [
            'section' => 'profile',
            'values' => [
                'profile' => $this->profileRequiredValues(),
            ],
            'logo' => $invalid,
        ]);

        $response->assertRedirect();

        $message = (string) session('responseError');
        $this->assertStringContainsString('logo', $message);
        $this->assertStringContainsString('tidak valid', $message);

        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertTrue($errors->has('logo'));

        $this->assertSame(
            $before,
            (string) DB::table('website_config')->where('name', 'logo')->value('value'),
            'Upload invalid tidak boleh mengubah nilai logo.'
        );
        $this->assertFileExists($oldPath);
        $this->assertSame($filesBefore, $this->listUploadFiles(), 'Upload invalid tidak boleh membuat file baru.');
    }

    public function test_smtp_test_endpoint_reports_success_and_failure(): void
    {
        Mail::fake();

        DB::table('website_config')->updateOrInsert(
            ['name' => 'contact_email'],
            ['value' => 'zz_webconfig_smtp@example.test']
        );
        DB::table('website_config')->updateOrInsert(
            ['name' => 'smtp_from'],
            ['value' => 'zz_webconfig_from@example.test']
        );

        $success = $this->post('/admin/website-config/smtp-test');
        $success->assertRedirect();
        $success->assertSessionHas('responseSuccess', 'Test kirim email berhasil !!.');

        // Fallback ke smtp_from saat contact_email kosong.
        DB::table('website_config')->updateOrInsert(['name' => 'contact_email'], ['value' => '']);
        DB::table('website_config')->updateOrInsert(
            ['name' => 'smtp_from'],
            ['value' => 'zz_webconfig_fallback@example.test']
        );

        $fallback = $this->post('/admin/website-config/smtp-test');
        $fallback->assertRedirect();
        $fallback->assertSessionHas('responseSuccess', 'Test kirim email berhasil !!.');

        // Keduanya kosong -> gagal tanpa throw.
        DB::table('website_config')->updateOrInsert(['name' => 'contact_email'], ['value' => '']);
        DB::table('website_config')->updateOrInsert(['name' => 'smtp_from'], ['value' => '']);

        $failure = $this->post('/admin/website-config/smtp-test');
        $failure->assertRedirect();
        $failure->assertSessionHas('responseError', 'Test kirim email gagal !!.');
    }

    public function test_landing_page_validation_rejects_widget_and_faq_outside_range_without_modifying_db(): void
    {
        $beforeTitle = (string) DB::table('website_config')->where('name', 'landing_title')->value('value');
        $beforeIcon = DB::table('website_config')->where('name', 'landing_widget_icon')->value('value');
        $beforeFaq = DB::table('website_config')->where('name', 'landing_faq_answer')->value('value');

        $validWidget = [
            'landing_widget_icon' => ['fa fa-star', 'fa fa-bolt'],
            'landing_widget_header' => ['Cepat', 'Murah'],
            'landing_widget_body' => ['Proses cepat', 'Harga murah'],
        ];
        $validFaq = [
            'landing_faq_question' => ['Q1?', 'Q2?'],
            'landing_faq_answer' => ['A1', 'A2'],
        ];

        $cases = [
            'Widget minimal 2' => [
                'landing_widget_icon' => ['fa fa-star'],
                'landing_widget_header' => ['Cepat'],
                'landing_widget_body' => ['Proses cepat'],
            ] + $validFaq,
            'Widget maksimal 4' => [
                'landing_widget_icon' => ['fa fa-star', 'fa fa-bolt', 'fa fa-heart', 'fa fa-clock', 'fa fa-check'],
                'landing_widget_header' => ['H1', 'H2', 'H3', 'H4', 'H5'],
                'landing_widget_body' => ['B1', 'B2', 'B3', 'B4', 'B5'],
            ] + $validFaq,
            'Pertanyaan Umum minimal 2' => $validWidget + [
                'landing_faq_question' => ['Q1?'],
                'landing_faq_answer' => ['A1'],
            ],
            'Pertanyaan Umum maksimal 4' => $validWidget + [
                'landing_faq_question' => ['Q1?', 'Q2?', 'Q3?', 'Q4?', 'Q5?'],
                'landing_faq_answer' => ['A1', 'A2', 'A3', 'A4', 'A5'],
            ],
        ];

        foreach ($cases as $expectedMessage => $overrides) {
            $response = $this->post('/admin/website-config', [
                'section' => 'landing_page',
                'values' => [
                    'landing_page' => array_merge($this->landingRequiredValues(), $overrides),
                ],
            ]);

            $response->assertRedirect();
            $this->assertSame($expectedMessage, session('responseError'), "Pesan validasi harus: {$expectedMessage}");

            $errors = session('errors');
            $this->assertNotNull($errors, 'Validation errors harus ada.');
            $errorKey = str_starts_with($expectedMessage, 'Widget') ? 'landing_widget_icon' : 'landing_faq_answer';
            $this->assertTrue($errors->has($errorKey), "Errors harus memuat key {$errorKey}.");
            $this->assertSame($expectedMessage, $errors->first($errorKey));

            $this->assertSame(
                $beforeTitle,
                (string) DB::table('website_config')->where('name', 'landing_title')->value('value'),
                'Validasi gagal tidak boleh mengubah landing_title.'
            );
            $this->assertSame(
                $beforeIcon,
                DB::table('website_config')->where('name', 'landing_widget_icon')->value('value'),
                'Validasi gagal tidak boleh mengubah landing_widget_icon.'
            );
            $this->assertSame(
                $beforeFaq,
                DB::table('website_config')->where('name', 'landing_faq_answer')->value('value'),
                'Validasi gagal tidak boleh mengubah landing_faq_answer.'
            );
        }
    }

    public function test_cdn_section_update_stores_non_secret_and_masks_secret(): void
    {
        $response = $this->post('/admin/website-config', [
            'section' => 'cdn',
            'values' => [
                'cdn' => [
                    'cdn_url' => 'https://cdn.example.test',
                    'cdn_endpoint' => 'https://endpoint.example.test',
                    'cdn_bucket' => 'zz-cdn-bucket',
                    'cdn_region' => 'auto',
                    'cdn_access_key_id' => 'ZZCDNACCESSKEY',
                    'cdn_secret_access_key' => 'zz-cdn-secret-initial',
                ],
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess');

        foreach ([
            'cdn_url' => 'https://cdn.example.test',
            'cdn_endpoint' => 'https://endpoint.example.test',
            'cdn_bucket' => 'zz-cdn-bucket',
            'cdn_region' => 'auto',
            'cdn_access_key_id' => 'ZZCDNACCESSKEY',
            'cdn_secret_access_key' => 'zz-cdn-secret-initial',
        ] as $key => $expected) {
            $this->assertSame(
                $expected,
                (string) DB::table('website_config')->where('name', $key)->value('value'),
                "{$key} harus tersimpan."
            );
        }

        // Index: secret CDN wajib dimasking dan tidak bocor di props.
        $request = $this->inertiaRequest('/admin/website-config');
        $payload = app(WebsiteConfigController::class)->index()->toResponse($request)->getData(true);
        $props = $payload['props'] ?? [];
        $serialized = (string) json_encode($props);
        $this->assertFalse(
            str_contains($serialized, 'zz-cdn-secret-initial'),
            'Props tidak boleh memuat nilai asli cdn_secret_access_key.'
        );

        $cdnItem = null;
        foreach ($props['tabs']['cdn'] ?? [] as $candidate) {
            if (($candidate['name'] ?? null) === 'cdn_secret_access_key') {
                $cdnItem = $candidate;
                break;
            }
        }
        $this->assertNotNull($cdnItem, 'cdn_secret_access_key harus ada di tabs cdn.');
        $this->assertTrue($cdnItem['secret'] ?? false);
        $this->assertTrue($cdnItem['filled'] ?? false);
        $this->assertSame('••••••••', $cdnItem['value'] ?? null);

        // Secret kosong / placeholder tidak menimpa nilai lama.
        foreach (['', '••••••••'] as $submittedSecret) {
            $preserve = $this->post('/admin/website-config', [
                'section' => 'cdn',
                'values' => [
                    'cdn' => [
                        'cdn_bucket' => 'zz-cdn-bucket-updated',
                        'cdn_secret_access_key' => $submittedSecret,
                    ],
                ],
            ]);
            $preserve->assertRedirect();
            $preserve->assertSessionHas('responseSuccess');
            $this->assertSame(
                'zz-cdn-bucket-updated',
                (string) DB::table('website_config')->where('name', 'cdn_bucket')->value('value')
            );
            $this->assertSame(
                'zz-cdn-secret-initial',
                (string) DB::table('website_config')->where('name', 'cdn_secret_access_key')->value('value'),
                'Secret kosong/placeholder harus mempertahankan nilai lama.'
            );
        }

        // Nilai secret baru non-kosong mengganti nilai lama.
        $replace = $this->post('/admin/website-config', [
            'section' => 'cdn',
            'values' => [
                'cdn' => [
                    'cdn_secret_access_key' => 'zz-cdn-secret-new',
                ],
            ],
        ]);
        $replace->assertRedirect();
        $this->assertSame(
            'zz-cdn-secret-new',
            (string) DB::table('website_config')->where('name', 'cdn_secret_access_key')->value('value')
        );
    }

    public function test_recaptcha_section_saves_turnstile_and_masks_secret(): void
    {
        $response = $this->post('/admin/website-config', [
            'section' => 'recaptcha',
            'values' => [
                'recaptcha' => [
                    'captcha_is_true' => '',
                    'turnstile_is_true' => 'yes',
                    'turnstile_site_key' => '0xZZTURNSTILESITE',
                    'turnstile_secret_key' => 'zz-turnstile-secret-initial',
                ],
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess');

        $this->assertSame('', (string) DB::table('website_config')->where('name', 'captcha_is_true')->value('value'));
        $this->assertSame('on', (string) DB::table('website_config')->where('name', 'turnstile_is_true')->value('value'));
        $this->assertSame('0xZZTURNSTILESITE', (string) DB::table('website_config')->where('name', 'turnstile_site_key')->value('value'));
        $this->assertSame('zz-turnstile-secret-initial', (string) DB::table('website_config')->where('name', 'turnstile_secret_key')->value('value'));

        $request = $this->inertiaRequest('/admin/website-config');
        $props = app(WebsiteConfigController::class)->index()->toResponse($request)->getData(true)['props'] ?? [];
        $serialized = (string) json_encode($props);
        $this->assertFalse(
            str_contains($serialized, 'zz-turnstile-secret-initial'),
            'Props tidak boleh memuat nilai asli turnstile_secret_key.'
        );

        $items = [];
        foreach ($props['tabs']['recaptcha'] ?? [] as $candidate) {
            if (isset($candidate['name'])) {
                $items[(string) $candidate['name']] = $candidate;
            }
        }

        foreach (['turnstile_is_true', 'turnstile_site_key', 'turnstile_secret_key'] as $key) {
            $this->assertArrayHasKey($key, $items, "{$key} harus ada di tabs recaptcha.");
        }

        $this->assertSame('switch', $items['turnstile_is_true']['type'] ?? null);

        $secret = $items['turnstile_secret_key'];
        $this->assertTrue($secret['secret'] ?? false);
        $this->assertTrue($secret['filled'] ?? false);
        $this->assertSame('••••••••', $secret['value'] ?? null);
        $this->assertSame('password', $secret['type'] ?? null);

        // Secret kosong / placeholder tidak menimpa nilai lama.
        foreach (['', '••••••••'] as $submittedSecret) {
            $preserve = $this->post('/admin/website-config', [
                'section' => 'recaptcha',
                'values' => [
                    'recaptcha' => [
                        'captcha_is_true' => '',
                        'turnstile_is_true' => 'on',
                        'turnstile_site_key' => '0xZZTURNSTILESITE2',
                        'turnstile_secret_key' => $submittedSecret,
                    ],
                ],
            ]);
            $preserve->assertRedirect();
            $preserve->assertSessionHas('responseSuccess');
            $this->assertSame(
                '0xZZTURNSTILESITE2',
                (string) DB::table('website_config')->where('name', 'turnstile_site_key')->value('value')
            );
            $this->assertSame(
                'zz-turnstile-secret-initial',
                (string) DB::table('website_config')->where('name', 'turnstile_secret_key')->value('value'),
                'Secret kosong/placeholder harus mempertahankan nilai lama.'
            );
        }

        // Nilai secret baru non-kosong mengganti nilai lama.
        $replace = $this->post('/admin/website-config', [
            'section' => 'recaptcha',
            'values' => [
                'recaptcha' => [
                    'captcha_is_true' => '',
                    'turnstile_is_true' => 'on',
                    'turnstile_secret_key' => 'zz-turnstile-secret-new',
                ],
            ],
        ]);
        $replace->assertRedirect();
        $this->assertSame(
            'zz-turnstile-secret-new',
            (string) DB::table('website_config')->where('name', 'turnstile_secret_key')->value('value')
        );
    }

    public function test_captcha_and_turnstile_cannot_be_enabled_together(): void
    {
        $setup = $this->post('/admin/website-config', [
            'section' => 'recaptcha',
            'values' => [
                'recaptcha' => [
                    'captcha_is_true' => 'on',
                    'turnstile_is_true' => '',
                    'turnstile_site_key' => 'zz-turnstile-site-keep',
                    'turnstile_secret_key' => 'zz-turnstile-secret-keep',
                ],
            ],
        ]);
        $setup->assertRedirect();
        $setup->assertSessionHas('responseSuccess');

        $both = $this->post('/admin/website-config', [
            'section' => 'recaptcha',
            'values' => [
                'recaptcha' => [
                    'captcha_is_true' => 'on',
                    'turnstile_is_true' => 'on',
                    'turnstile_site_key' => 'zz-turnstile-site-should-not-save',
                    'turnstile_secret_key' => 'zz-turnstile-secret-should-not-save',
                ],
            ],
        ]);

        $both->assertRedirect();
        $this->assertSame('Hanya satu layanan captcha yang dapat diaktifkan.', session('responseError'));

        $errors = session('errors');
        $this->assertNotNull($errors);
        $this->assertTrue($errors->has('values.recaptcha.turnstile_is_true'));
        $this->assertSame(
            'Hanya satu layanan captcha yang dapat diaktifkan.',
            $errors->first('values.recaptcha.turnstile_is_true')
        );

        // Request yang ditolak tidak boleh mengubah nilai apa pun.
        $this->assertSame('on', (string) DB::table('website_config')->where('name', 'captcha_is_true')->value('value'));
        $this->assertSame('', (string) DB::table('website_config')->where('name', 'turnstile_is_true')->value('value'));
        $this->assertSame(
            'zz-turnstile-site-keep',
            (string) DB::table('website_config')->where('name', 'turnstile_site_key')->value('value')
        );
        $this->assertSame(
            'zz-turnstile-secret-keep',
            (string) DB::table('website_config')->where('name', 'turnstile_secret_key')->value('value')
        );

        // Request seksi lain tanpa key captcha tetap diproses walau DB
        // sedang tidak konsisten (kedua switch on).
        DB::table('website_config')->where('name', 'turnstile_is_true')->update(['value' => 'on']);

        $other = $this->post('/admin/website-config', [
            'section' => 'register',
            'values' => [
                'register' => [
                    'register_tos' => 'ZZ syarat uji mutual exclusivity.',
                ],
            ],
        ]);
        $other->assertRedirect();
        $other->assertSessionHas('responseSuccess');
        $this->assertSame(
            'ZZ syarat uji mutual exclusivity.',
            (string) DB::table('website_config')->where('name', 'register_tos')->value('value')
        );
    }

    public function test_last_orders_marquee_toggle_is_switch_defaults_on_and_persists(): void
    {
        $request = $this->inertiaRequest('/admin/website-config');

        $findMarqueeItem = function () use ($request): ?array {
            $payload = app(WebsiteConfigController::class)->index()->toResponse($request)->getData(true);
            foreach ($payload['props']['tabs']['others'] ?? [] as $candidate) {
                if (($candidate['name'] ?? null) === 'last_orders_marquee_show') {
                    return $candidate;
                }
            }

            return null;
        };

        // Key belum ada di DB -> tampil di tabs others sebagai switch dengan default ON.
        DB::table('website_config')->where('name', 'last_orders_marquee_show')->delete();

        $defaultItem = $findMarqueeItem();
        $this->assertNotNull($defaultItem, 'last_orders_marquee_show harus ada di tabs others.');
        $this->assertSame('switch', $defaultItem['type'] ?? null);
        $this->assertSame('Tampilkan Marquee Pesanan Terbaru', $defaultItem['label'] ?? null);
        $this->assertFalse($defaultItem['secret'] ?? true);
        $this->assertFalse($defaultItem['hidden'] ?? true);
        $this->assertSame('on', $defaultItem['value'] ?? null, 'Key yang belum ada di DB harus default ON.');
        $this->assertStringContainsString('baru saja memesan', (string) ($defaultItem['help'] ?? ''));

        // Simpan 'on' lewat section others.
        $on = $this->post('/admin/website-config', [
            'section' => 'others',
            'values' => [
                'others' => [
                    'last_orders_marquee_show' => 'on',
                ],
            ],
        ]);
        $on->assertRedirect();
        $on->assertSessionHas('responseSuccess');
        $this->assertSame(
            'on',
            (string) DB::table('website_config')->where('name', 'last_orders_marquee_show')->value('value')
        );
        $this->assertSame('on', ($findMarqueeItem() ?? [])['value'] ?? null);

        // Simpan '' (off): key SUDAH ADA sehingga index tetap '' (bukan default ON).
        $off = $this->post('/admin/website-config', [
            'section' => 'others',
            'values' => [
                'others' => [
                    'last_orders_marquee_show' => '',
                ],
            ],
        ]);
        $off->assertRedirect();
        $off->assertSessionHas('responseSuccess');
        $this->assertSame(
            '',
            (string) DB::table('website_config')->where('name', 'last_orders_marquee_show')->value('value')
        );
        $this->assertSame('', ($findMarqueeItem() ?? [])['value'] ?? null, 'Key yang ada dengan value off harus tetap off.');

        // Nilai longgar 'yes' / 'true' dinormalisasi ke 'on'.
        foreach (['yes', 'true'] as $looseValue) {
            $loose = $this->post('/admin/website-config', [
                'section' => 'others',
                'values' => [
                    'others' => [
                        'last_orders_marquee_show' => $looseValue,
                    ],
                ],
            ]);
            $loose->assertRedirect();
            $loose->assertSessionHas('responseSuccess');
            $this->assertSame(
                'on',
                (string) DB::table('website_config')->where('name', 'last_orders_marquee_show')->value('value'),
                "Nilai {$looseValue} harus dinormalisasi ke 'on'."
            );
        }
    }

    public function test_others_section_saves_and_masks_gopay_callback_secret(): void
    {
        $response = $this->post('/admin/website-config', [
            'section' => 'others',
            'values' => [
                'others' => [
                    'gopay_callback_secret' => 'zz-gopay-callback-secret-initial',
                ],
            ],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('responseSuccess');
        $this->assertSame(
            'zz-gopay-callback-secret-initial',
            (string) DB::table('website_config')->where('name', 'gopay_callback_secret')->value('value')
        );

        // Index: secret GoPay wajib dimasking dan tidak bocor di props.
        $request = $this->inertiaRequest('/admin/website-config');
        $props = app(WebsiteConfigController::class)->index()->toResponse($request)->getData(true)['props'] ?? [];
        $serialized = (string) json_encode($props);
        $this->assertFalse(
            str_contains($serialized, 'zz-gopay-callback-secret-initial'),
            'Props tidak boleh memuat nilai asli gopay_callback_secret.'
        );

        $gopayItem = null;
        foreach ($props['tabs']['others'] ?? [] as $candidate) {
            if (($candidate['name'] ?? null) === 'gopay_callback_secret') {
                $gopayItem = $candidate;
                break;
            }
        }

        $this->assertNotNull($gopayItem, 'gopay_callback_secret harus ada di tabs others.');
        $this->assertTrue($gopayItem['secret'] ?? false);
        $this->assertTrue($gopayItem['filled'] ?? false);
        $this->assertFalse($gopayItem['hidden'] ?? true, 'gopay_callback_secret tidak boleh hidden.');
        $this->assertSame('password', $gopayItem['type'] ?? null);
        $this->assertSame('Secret Callback GoPay', $gopayItem['label'] ?? null);
        $this->assertSame('••••••••', $gopayItem['value'] ?? null);

        // Secret kosong / placeholder tidak menimpa nilai lama.
        foreach (['', '••••••••'] as $submittedSecret) {
            $preserve = $this->post('/admin/website-config', [
                'section' => 'others',
                'values' => [
                    'others' => [
                        'gopay_callback_secret' => $submittedSecret,
                    ],
                ],
            ]);
            $preserve->assertRedirect();
            $preserve->assertSessionHas('responseSuccess');
            $this->assertSame(
                'zz-gopay-callback-secret-initial',
                (string) DB::table('website_config')->where('name', 'gopay_callback_secret')->value('value'),
                'Secret kosong/placeholder harus mempertahankan nilai lama.'
            );
        }

        // Nilai secret baru non-kosong mengganti nilai lama.
        $replace = $this->post('/admin/website-config', [
            'section' => 'others',
            'values' => [
                'others' => [
                    'gopay_callback_secret' => 'zz-gopay-callback-secret-new',
                ],
            ],
        ]);
        $replace->assertRedirect();
        $this->assertSame(
            'zz-gopay-callback-secret-new',
            (string) DB::table('website_config')->where('name', 'gopay_callback_secret')->value('value')
        );
    }

    public function test_update_without_valid_section_is_rejected_and_does_not_modify_secrets(): void
    {
        $beforeHost = (string) DB::table('website_config')->where('name', 'smtp_host')->value('value');
        $beforePassword = (string) DB::table('website_config')->where('name', 'smtp_password')->value('value');
        $beforeCekmutasi = (string) DB::table('website_config')->where('name', 'cekmutasi_token')->value('value');

        $payloads = [
            'tanpa section' => [
                'values' => [
                    'smtp' => [
                        'smtp_host' => 'zz-evil-host',
                        'smtp_password' => 'zz-evil-password',
                    ],
                    'others' => [
                        'cekmutasi_token' => 'zz-evil-cekmutasi',
                    ],
                ],
            ],
            'section kosong' => [
                'section' => '',
                'values' => ['smtp' => ['smtp_host' => 'zz-evil-host-blank']],
            ],
            'section whitespace' => [
                'section' => '   ',
                'values' => ['smtp' => ['smtp_host' => 'zz-evil-host-space']],
            ],
            'section tidak dikenal' => [
                'section' => 'zz_unknown_section',
                'values' => ['smtp' => ['smtp_password' => 'zz-evil-password-unknown']],
            ],
            'section bukan string' => [
                'section' => ['smtp'],
                'values' => ['smtp' => ['smtp_password' => 'zz-evil-password-array']],
            ],
        ];

        foreach ($payloads as $label => $payload) {
            $response = $this->post('/admin/website-config', $payload);

            $response->assertRedirect();
            $this->assertSame(
                'Seksi pengaturan tidak valid.',
                session('responseError'),
                "Payload {$label} harus ditolak."
            );

            $errors = session('errors');
            $this->assertNotNull($errors, "Errors harus ada untuk payload {$label}.");
            $this->assertTrue($errors->has('section'), "Errors harus memuat key section untuk payload {$label}.");
        }

        $this->assertSame(
            $beforeHost,
            (string) DB::table('website_config')->where('name', 'smtp_host')->value('value'),
            'smtp_host tidak boleh berubah.'
        );
        $this->assertSame(
            $beforePassword,
            (string) DB::table('website_config')->where('name', 'smtp_password')->value('value'),
            'smtp_password tidak boleh berubah.'
        );
        $this->assertSame(
            $beforeCekmutasi,
            (string) DB::table('website_config')->where('name', 'cekmutasi_token')->value('value'),
            'cekmutasi_token tidak boleh berubah.'
        );
    }

    public function test_update_rejects_cross_section_and_unknown_keys_without_modifying_db(): void
    {
        $beforeRegisterTos = (string) DB::table('website_config')->where('name', 'register_tos')->value('value');
        $beforeSmtpPassword = (string) DB::table('website_config')->where('name', 'smtp_password')->value('value');
        $beforeCekmutasi = (string) DB::table('website_config')->where('name', 'cekmutasi_token')->value('value');
        $beforeTripayKey = (string) DB::table('website_config')->where('name', 'tripay_api_key')->value('value');

        $unknownKey = 'zz_webconfig_extra_lt_'.Str::lower(Str::random(6));
        DB::table('website_config')->where('name', $unknownKey)->delete();

        $cases = [
            'smtp_password lintas seksi' => [
                'section' => 'register',
                'values' => [
                    'register' => [
                        'register_tos' => 'ZZ seharusnya tidak tersimpan.',
                        'smtp_password' => 'zz-evil-cross-smtp',
                    ],
                ],
            ],
            'cekmutasi_token lintas seksi' => [
                'section' => 'register',
                'values' => [
                    'register' => [
                        'register_tos' => 'ZZ seharusnya tidak tersimpan 2.',
                        'cekmutasi_token' => 'zz-evil-cross-cekmutasi',
                    ],
                ],
            ],
            'tripay_api_key lintas seksi' => [
                'section' => 'register',
                'values' => [
                    'register' => [
                        'register_tos' => 'ZZ seharusnya tidak tersimpan 3.',
                        'tripay_api_key' => 'zz-evil-cross-tripay',
                    ],
                ],
            ],
            'key asing di seksi valid' => [
                'section' => 'register',
                'values' => [
                    'register' => [
                        'register_tos' => 'ZZ seharusnya tidak tersimpan 4.',
                        $unknownKey => 'zz-evil-unknown-key',
                    ],
                ],
            ],
        ];

        foreach ($cases as $label => $payload) {
            $response = $this->post('/admin/website-config', $payload);

            $response->assertRedirect();
            $this->assertNotSame('', (string) session('responseError'), "Payload {$label} harus ditolak.");

            $errors = session('errors');
            $this->assertNotNull($errors, "Errors harus ada untuk payload {$label}.");
            $this->assertGreaterThan(0, $errors->count(), "Errors harus tidak kosong untuk payload {$label}.");
        }

        $this->assertSame(
            $beforeRegisterTos,
            (string) DB::table('website_config')->where('name', 'register_tos')->value('value'),
            'register_tos tidak boleh berubah saat request ditolak.'
        );
        $this->assertSame(
            $beforeSmtpPassword,
            (string) DB::table('website_config')->where('name', 'smtp_password')->value('value'),
            'smtp_password tidak boleh berubah.'
        );
        $this->assertSame(
            $beforeCekmutasi,
            (string) DB::table('website_config')->where('name', 'cekmutasi_token')->value('value'),
            'cekmutasi_token tidak boleh berubah.'
        );
        $this->assertSame(
            $beforeTripayKey,
            (string) DB::table('website_config')->where('name', 'tripay_api_key')->value('value'),
            'tripay_api_key tidak boleh berubah.'
        );
        $this->assertFalse(
            DB::table('website_config')->where('name', $unknownKey)->exists(),
            'Key asing tidak boleh tersimpan.'
        );
    }

    public function test_others_section_accepts_extra_db_key_and_rejects_uploads_outside_section(): void
    {
        $extraKey = 'zz_webconfig_extra_'.Str::lower(Str::random(8));
        DB::table('website_config')->insert([
            'name' => $extraKey,
            'value' => 'zz-extra-initial',
        ]);

        $filesBefore = $this->listUploadFiles();

        try {
            $update = $this->post('/admin/website-config', [
                'section' => 'others',
                'values' => [
                    'others' => [
                        $extraKey => 'zz-extra-updated',
                    ],
                ],
            ]);

            $update->assertRedirect();
            $update->assertSessionHas('responseSuccess');
            $this->assertSame(
                'zz-extra-updated',
                (string) DB::table('website_config')->where('name', $extraKey)->value('value'),
                'Key ekstra DB harus tetap bisa disimpan lewat seksi others.'
            );

            // Key kanonis milik seksi lain tetap ditolak di others.
            $crossSection = $this->post('/admin/website-config', [
                'section' => 'others',
                'values' => [
                    'others' => [
                        $extraKey => 'zz-extra-should-not-save',
                        'smtp_password' => 'zz-evil-smtp',
                    ],
                ],
            ]);
            $crossSection->assertRedirect();
            $this->assertNotSame('', (string) session('responseError'));
            $this->assertSame(
                'zz-extra-updated',
                (string) DB::table('website_config')->where('name', $extraKey)->value('value'),
                'Request ditolak tidak boleh mengubah key ekstra.'
            );

            // Upload gambar hanya boleh di seksi pemilik key upload.
            $beforeRegisterTos = (string) DB::table('website_config')->where('name', 'register_tos')->value('value');
            $beforeLogo = (string) DB::table('website_config')->where('name', 'logo')->value('value');

            $upload = $this->post('/admin/website-config', [
                'section' => 'register',
                'values' => [
                    'register' => [
                        'register_tos' => 'ZZ seharusnya tidak tersimpan upload.',
                    ],
                ],
                'logo' => UploadedFile::fake()->image('logo.png', 120, 120),
            ]);

            $upload->assertRedirect();
            $this->assertNotSame('', (string) session('responseError'));
            $errors = session('errors');
            $this->assertNotNull($errors);
            $this->assertTrue($errors->has('logo'));
            $this->assertSame(
                $beforeRegisterTos,
                (string) DB::table('website_config')->where('name', 'register_tos')->value('value')
            );
            $this->assertSame(
                $beforeLogo,
                (string) DB::table('website_config')->where('name', 'logo')->value('value')
            );
            $this->assertSame($filesBefore, $this->listUploadFiles(), 'Upload lintas seksi tidak boleh membuat file baru.');

            // landing_header_img hanya boleh di landing_page.
            $landingUpload = $this->post('/admin/website-config', [
                'section' => 'profile',
                'values' => [
                    'profile' => $this->profileRequiredValues(),
                ],
                'landing_header_img' => UploadedFile::fake()->image('header.png', 120, 120),
            ]);
            $landingUpload->assertRedirect();
            $this->assertNotSame('', (string) session('responseError'));
            $this->assertSame($filesBefore, $this->listUploadFiles(), 'Upload lintas seksi tidak boleh membuat file baru.');
        } finally {
            DB::table('website_config')->where('name', $extraKey)->delete();
        }
    }

    public function test_update_rejects_array_values_for_non_json_fields_and_preserves_smtp_empty_secret(): void
    {
        $beforeRegisterTos = (string) DB::table('website_config')->where('name', 'register_tos')->value('value');
        $beforeRegisterShow = (string) DB::table('website_config')->where('name', 'register_show')->value('value');

        foreach (['register_tos', 'register_show'] as $key) {
            $response = $this->post('/admin/website-config', [
                'section' => 'register',
                'values' => [
                    'register' => [
                        'register_tos' => 'ZZ seharusnya tidak tersimpan shape.',
                        $key => ['tidak', 'valid'],
                    ],
                ],
            ]);

            $response->assertRedirect();
            $this->assertNotSame('', (string) session('responseError'));
            $errors = session('errors');
            $this->assertNotNull($errors);
            $this->assertTrue($errors->has($key), "Errors harus memuat key {$key}.");
        }

        $this->assertSame(
            $beforeRegisterTos,
            (string) DB::table('website_config')->where('name', 'register_tos')->value('value'),
            'register_tos tidak boleh berubah saat nilai berbentuk array ditolak.'
        );
        $this->assertSame(
            $beforeRegisterShow,
            (string) DB::table('website_config')->where('name', 'register_show')->value('value'),
            'register_show tidak boleh berubah saat nilai berbentuk array ditolak.'
        );

        DB::table('website_config')->updateOrInsert(
            ['name' => 'smtp_password'],
            ['value' => 'zz-smtp-secret-old']
        );

        $smtp = $this->post('/admin/website-config', [
            'section' => 'smtp',
            'values' => [
                'smtp' => [
                    'smtp_host' => 'smtp.zz-test.example',
                    'smtp_from' => 'zz-smtp@example.test',
                    'smtp_encryption' => 'tls',
                    'smtp_port' => '587',
                    'smtp_username' => 'zz-smtp-user',
                    'smtp_password' => '',
                ],
            ],
        ]);

        $smtp->assertRedirect();
        $smtp->assertSessionHas('responseSuccess');
        $this->assertSame(
            'smtp.zz-test.example',
            (string) DB::table('website_config')->where('name', 'smtp_host')->value('value')
        );
        $this->assertSame(
            'zz-smtp-secret-old',
            (string) DB::table('website_config')->where('name', 'smtp_password')->value('value'),
            'Secret kosong harus mempertahankan nilai lama.'
        );
    }

    private function inertiaRequest(string $uri): Request
    {
        return Request::create($uri, 'GET', server: ['HTTP_X_INERTIA' => 'true']);
    }

    /** @return array<string, string> */
    private function profileRequiredValues(): array
    {
        return [
            'title' => 'ZZ Website Config Test',
            'short_title' => 'ZZ Config',
            'footer' => 'Footer uji website config',
            'meta_tags_description' => 'Deskripsi uji website config untuk meta tags.',
            'meta_tags_keywords' => 'uji, website, config',
            'meta_tags_author' => 'ZZ Tester',
        ];
    }

    /** @return array<string, string> */
    private function landingRequiredValues(): array
    {
        return [
            'landing_title' => 'ZZ Landing Test',
            'landing_slogan_text' => 'Cepat, Murah',
            'landing_about_us' => 'Tentang kami untuk pengujian website config.',
            'landing_color_bg' => '#FF2D00',
        ];
    }

    private function snapshotWebsiteConfig(): void
    {
        $this->snapshot = [];

        foreach (self::SNAPSHOT_KEYS as $name) {
            $row = DB::table('website_config')
                ->where('name', $name)
                ->orderBy('id')
                ->first(['id', 'value']);

            $this->snapshot[$name] = $row === null
                ? null
                : ['id' => (int) $row->id, 'value' => $row->value === null ? null : (string) $row->value];
        }
    }

    private function restoreWebsiteConfig(): void
    {
        if (! $this->snapshotReady) {
            return;
        }

        foreach (self::SNAPSHOT_KEYS as $name) {
            $snap = $this->snapshot[$name] ?? null;

            if ($snap === null) {
                DB::table('website_config')->where('name', $name)->delete();

                continue;
            }

            $updated = DB::table('website_config')->where('name', $name)->update(['value' => $snap['value']]);

            if ($updated === 0 && ! DB::table('website_config')->where('name', $name)->exists()) {
                DB::table('website_config')->insert([
                    'id' => $snap['id'],
                    'name' => $name,
                    'value' => $snap['value'],
                ]);
            }
        }
    }

    /** @return list<string> */
    private function listUploadFiles(): array
    {
        $names = [];

        foreach (glob($this->uploadDir.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (is_file($path)) {
                $names[] = basename($path);
            }
        }

        sort($names);

        return $names;
    }

    private function cleanupUploadFiles(): void
    {
        foreach ($this->cleanupFiles as $path) {
            if (is_string($path) && $path !== '' && is_file($path)) {
                @unlink($path);
            }
        }

        // Fallback bila assertion gagal sebelum path baru sempat dicatat.
        foreach (glob($this->uploadDir.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (! is_file($path)) {
                continue;
            }

            $base = basename($path);
            if (in_array($base, $this->uploadBaseline, true)) {
                continue;
            }

            $isDisposableOld = str_starts_with($base, 'zz_webconfig_old_');
            $isRandomUpload = preg_match('/^[0-9a-f]{32}\.[a-z0-9]+$/', $base) === 1;

            if (! $isDisposableOld && ! $isRandomUpload) {
                continue;
            }

            $referenced = DB::table('website_config')
                ->where('value', self::UPLOAD_RELATIVE_PREFIX.$base)
                ->exists();

            if (! $referenced) {
                @unlink($path);
            }
        }

        $this->cleanupFiles = [];
    }

    private function makeTestAdmin(): void
    {
        DB::table('admin')->insert([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Webconfig Test',
            'level' => 'owner',
        ]);
    }

    private function cleanupTestAdmin(): void
    {
        DB::table('admin')->where('username', self::TEST_USERNAME)->delete();
    }
}
