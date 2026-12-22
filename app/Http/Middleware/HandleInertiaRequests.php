<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Admin\WebsiteConfigController;
use App\Models\Admin;
use App\Models\User;
use App\Support\LegacyText;
use App\Support\SafeHtml;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Key website_config yang aman dibagikan ke browser lewat shared props.
     * Key internal (smtp_*, payment gateway, qris, tags, kpi_target_*,
     * bonus_refferal, limit_order, cdn_*, color_theme, dll.) tidak boleh
     * ikut dikirim. captcha dan cdnURL tetap dihitung dari config mentah.
     *
     * @var list<string>
     */
    protected const PUBLIC_WEBSITE_CONFIG_KEYS = [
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
     * Allowlist field auth.user yang aman dibagikan ke browser.
     * Kolom sensitif/rahasia (password, pin, api_key, token, log_token,
     * verification_key, remember_token) dan whitelist_ip tidak pernah ikut.
     *
     * @var list<string>
     */
    protected const SHARED_USER_FIELDS = [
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
     * Allowlist field auth.admin: tanpa password, access, remember_token.
     *
     * @var list<string>
     */
    protected const SHARED_ADMIN_FIELDS = [
        'id',
        'username',
        'full_name',
        'level',
    ];

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * Key lama (name, auth, flash nested, websiteConfig, info_popup,
     * unread_ticket, more_pages) dipertahankan persis nilainya.
     * Key tambahan meniru bentuk wuzzuser HandleInertiaRequests::share()
     * secara aditif, dipetakan ke data Flazpedia nyata:
     * configs.website, cdnURL, theme, locales, websiteNews,
     * websiteSitemaps, unreadTicketsCount, unreadTicketsCountAdmin,
     * summary (hanya guest.landing), flash top-level + responseTime.
     *
     * Deviasi yang disengaja: deferred pageProps wuzzuser TIDAK
     * diimplementasikan (controller Flazpedia eager seperti CI).
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $websiteConfig = [];

        try {
            if (Schema::hasTable('website_config')) {
                $websiteConfig = DB::table('website_config')
                    ->pluck('value', 'name')
                    ->all();
            }
        } catch (\Throwable $e) {
            // DB belum bisa diakses: jangan sampai boot/halaman gagal.
            $websiteConfig = [];
        }

        // Secret tidak pernah dikirim ke browser lewat shared props.
        foreach (WebsiteConfigController::secretKeys() as $secretKey) {
            unset($websiteConfig[$secretKey]);
        }

        $captcha = $this->captchaConfig($websiteConfig);

        $cdnConfig = trim((string) ($websiteConfig['cdn_url'] ?? ''));
        $cdnURL = $cdnConfig !== ''
            ? $cdnConfig
            : (string) (config('app.cdn_url') ?: config('app.url'));

        // Hanya key publik yang boleh sampai ke browser. captcha dan cdnURL
        // di atas sudah dihitung dari konfigurasi mentah sebelum whitelist.
        $websiteConfig = array_intersect_key(
            $websiteConfig,
            array_flip(self::PUBLIC_WEBSITE_CONFIG_KEYS)
        );

        // Field HTML publik disanitasi sebelum dikirim ke browser.
        foreach (['order_info', 'deposit_info', 'register_tos'] as $htmlKey) {
            if (isset($websiteConfig[$htmlKey]) && is_string($websiteConfig[$htmlKey])) {
                $websiteConfig[$htmlKey] = SafeHtml::sanitize($websiteConfig[$htmlKey]);
            }
        }

        $onAdminArea = $request->is('admin') || $request->is('admin/*');

        $pageProps = [
            'name' => config('app.name'),
            'auth' => [
                'user' => $this->sharedUser($request->user('web')),
                'admin' => $onAdminArea ? $this->sharedAdmin($request->user('admin')) : null,
            ],
            'flash' => [
                'responseSuccess' => $request->session()->get('responseSuccess'),
                'responseError' => $request->session()->get('responseError'),
            ],
            'websiteConfig' => $websiteConfig,
            'captcha' => $captcha,
            'info_popup' => $this->infoPopup($request),
            'unread_ticket' => $this->unreadTicket($request),
            'more_pages' => $this->morePages(),
            // --- Aditif ala wuzzuser ---
            // wuzzuser: website_config(array_merge(grup...)) grouped JSON;
            // Flazpedia tidak punya sistem grup JSON, seluruh pluck flat
            // diletakkan di bawah grup 'website' (websiteConfig lama tetap).
            'configs' => [
                'website' => $websiteConfig,
            ],
            'cdnURL' => $cdnURL,
            // wuzzuser theme light/dark; primary diganti brand Flazpedia
            // hsl(258 92% 31%) dari #2f0997, sisanya netral sama persis.
            'theme' => [
                'light' => [
                    'primary' => 'hsl(258 92% 31%)',
                    'accent' => 'oklch(0.97 0 0)',
                    'background' => 'oklch(1 0 0)',
                    'foreground' => 'oklch(0.145 0 0)',
                ],
                'dark' => [
                    'primary' => 'hsl(258 92% 31%)',
                    'accent' => 'oklch(0.269 0 0)',
                    'background' => 'oklch(0.145 0 0)',
                    'foreground' => 'oklch(0.985 0 0)',
                ],
            ],
            'locales' => $this->locales(),
            'websiteNews' => $this->websiteNews(),
            'websiteSitemaps' => $this->websiteSitemaps(),
        ];

        // wuzzuser: hanya bila user login. Di sini guard web.
        // Definisi: ticket milik sendiri AND (is_read_user=0 OR
        // status='Responded') — padanan 'answered' wuzzuser ke status
        // legacy Flazpedia. Key TIDAK dikirim bila guest.
        $user = $request->user('web');
        if ($user) {
            $pageProps['unreadTicketsCount'] = $this->unreadTicketsCount($user->getKey());
        }

        // wuzzuser: hanya bila guard admin login.
        // Definisi: status IN ('Waiting','User Reply') AND is_read_admin=0
        // (padanan 'user_reply'/'waiting' wuzzuser ke status legacy).
        // Key TIDAK dikirim bila bukan admin.
        if ($onAdminArea && $request->user('admin')) {
            $pageProps['unreadTicketsCountAdmin'] = $this->unreadTicketsCountAdmin();
        }

        // wuzzuser: summary hanya di route dashboard terpilih bila enabled;
        // di sini hanya bila route name == 'guest.landing' (brief v2,
        // tanpa gate enabled). Cache 1 jam.
        if (Route::currentRouteName() === 'guest.landing') {
            $pageProps['summary'] = $this->summaryCounts();
        }

        // wuzzuser: flash top-level per tipe session + responseTime=YmdHis.
        // Urutan tipe mengikuti wuzzuser terbatas pada empat tipe respons
        // (orderData/orderDataMassal wuzzuser tidak diporting — brief v2).
        foreach (['responseInfo', 'responseWarning', 'responseError', 'responseSuccess'] as $type) {
            if ($request->session()->has($type)) {
                $pageProps[$type] = $request->session()->get($type);
                $pageProps['responseTime'] = date('YmdHis');
            }
        }

        return array_merge(parent::share($request), $pageProps);
    }

    /**
     * Bentuk auth.user sebagai array allowlist eksplisit (bukan model
     * penuh) agar kolom sensitif tidak ikut terserialisasi ke browser.
     *
     * @return array<string, mixed>|null
     */
    protected function sharedUser(mixed $user): ?array
    {
        if (! $user instanceof User) {
            return null;
        }

        return $user->only(self::SHARED_USER_FIELDS);
    }

    /**
     * Bentuk auth.admin sebagai array allowlist eksplisit (bukan model
     * penuh) tanpa password/access/remember_token.
     *
     * @return array<string, mixed>|null
     */
    protected function sharedAdmin(mixed $admin): ?array
    {
        if (! $admin instanceof Admin) {
            return null;
        }

        return $admin->only(self::SHARED_ADMIN_FIELDS);
    }

    /**
     * Konfigurasi captcha aktif untuk frontend auth. Bila DB tidak
     * konsisten (keduanya on) ReCaptcha diprioritaskan seperti verifikasi
     * server. enabled mengikuti switch walau site_key masih kosong.
     *
     * @param  array<string, mixed>  $websiteConfig
     * @return array{enabled: bool, type: 'recaptcha'|'turnstile'|null, site_key: string}
     */
    protected function captchaConfig(array $websiteConfig): array
    {
        $isOn = static fn (string $key): bool => (string) ($websiteConfig[$key] ?? '') === 'on';

        if ($isOn('captcha_is_true')) {
            return [
                'enabled' => true,
                'type' => 'recaptcha',
                'site_key' => (string) ($websiteConfig['recaptcha_site_key'] ?? ''),
            ];
        }

        if ($isOn('turnstile_is_true')) {
            return [
                'enabled' => true,
                'type' => 'turnstile',
                'site_key' => (string) ($websiteConfig['turnstile_site_key'] ?? ''),
            ];
        }

        return [
            'enabled' => false,
            'type' => null,
            'site_key' => '',
        ];
    }

    /**
     * Locale aktif ala wuzzuser: Locale::where('status','1')->get(),
     * cache 6 jam di bawah key 'locales'.
     *
     * Tabel locale Flazpedia belum tentu ada: bila tidak ada (atau kolom
     * status tidak ada) kembalikan [] secara defensif.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function locales(): array
    {
        try {
            if (! Schema::hasTable('locale')) {
                return [];
            }
        } catch (\Throwable $e) {
            return [];
        }

        try {
            return Cache::remember('locales', now()->addHours(6), function (): array {
                try {
                    if (! Schema::hasTable('locale') || ! Schema::hasColumn('locale', 'status')) {
                        return [];
                    }

                    return DB::table('locale')
                        ->where('status', 1)
                        ->get()
                        ->map(static fn ($row) => (array) $row)
                        ->all();
                } catch (\Throwable $e) {
                    return [];
                }
            });
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Berita website ala wuzzuser WebsiteNews (status=1, guest hanya
     * is_public, urut sort_number lalu id DESC, limit 5, cache 6 jam).
     *
     * Tabel info Flazpedia tidak punya status/title/slug/sort_number/
     * is_public, jadi hanya info terbaru: select id/category/content/
     * created_at, orderByDesc id, limit 5, cache 6 jam 'website_news'.
     * Defensif bila tabel/kolom hilang -> [].
     *
     * @return array<int, array{id: mixed, category: mixed, content: mixed, created_at: mixed}>
     */
    protected function websiteNews(): array
    {
        try {
            $rows = Cache::remember('website_news', now()->addHours(6), function (): array {
                try {
                    if (! Schema::hasTable('info')
                        || ! Schema::hasColumn('info', 'category')
                        || ! Schema::hasColumn('info', 'content')
                        || ! Schema::hasColumn('info', 'created_at')) {
                        return [];
                    }

                    return DB::table('info')
                        ->select(['id', 'category', 'content', 'created_at'])
                        ->orderByDesc('id')
                        ->limit(5)
                        ->get()
                        ->map(static fn ($row) => (array) $row)
                        ->all();
                } catch (\Throwable $e) {
                    return [];
                }
            });

            // Sanitasi di luar cache agar entri cache lama (HTML mentah)
            // ikut tersaring tanpa mengubah tipe field lain.
            return array_map(static function ($row): array {
                $data = is_array($row) ? $row : (array) $row;

                if (is_string($data['content'] ?? null)) {
                    $data['content'] = SafeHtml::sanitize($data['content']);
                }

                return $data;
            }, is_array($rows) ? $rows : []);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Sitemap website ala wuzzuser WebsiteSitemap (sama seperti
     * websiteNews tanpa limit, cache 6 jam 'website_sitemaps').
     *
     * Di Flazpedia sumbernya more_pages() yang sama (tabel page tanpa
     * where/order/limit, meniru CI page_model->get_rows()).
     *
     * @return array<int, array{id: mixed, title: mixed, slug: mixed}>
     */
    protected function websiteSitemaps(): array
    {
        try {
            return Cache::remember('website_sitemaps', now()->addHours(6), function (): array {
                return $this->morePages();
            });
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * unreadTicketsCount (wuzzuser): ticket milik user sendiri yang
     * belum dibaca user (is_read_user='0') ATAU berstatus 'answered'.
     *
     * Padanan Flazpedia: user_id=self AND (is_read_user=0 OR
     * status='Responded'). Defensif -> 0 bila tabel/kolom hilang;
     * pemanggil hanya mengirim key bila guard web terisi.
     */
    protected function unreadTicketsCount(mixed $userId): int
    {
        try {
            if (! Schema::hasTable('ticket')
                || ! Schema::hasColumn('ticket', 'user_id')
                || ! Schema::hasColumn('ticket', 'is_read_user')
                || ! Schema::hasColumn('ticket', 'status')) {
                return 0;
            }

            return (int) DB::table('ticket')
                ->where('user_id', $userId)
                ->where(function ($query): void {
                    $query->where('is_read_user', 0)
                        ->orWhere('status', 'Responded');
                })
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * unreadTicketsCountAdmin (wuzzuser): ticket berstatus
     * user_reply/waiting yang belum dibaca admin (is_read_admin='0').
     *
     * Padanan Flazpedia: status IN ('Waiting','User Reply') AND
     * is_read_admin=0. Defensif -> 0 bila tabel/kolom hilang;
     * pemanggil hanya mengirim key bila guard admin terisi.
     */
    protected function unreadTicketsCountAdmin(): int
    {
        try {
            if (! Schema::hasTable('ticket')
                || ! Schema::hasColumn('ticket', 'status')
                || ! Schema::hasColumn('ticket', 'is_read_admin')) {
                return 0;
            }

            return (int) DB::table('ticket')
                ->whereIn('status', ['Waiting', 'User Reply'])
                ->where('is_read_admin', 0)
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Ringkasan hitungan ala wuzzuser summary pada guest.dashboard:
     * {users, orders, services} count atas model masing-masing.
     *
     * Di sini via DB::table user/order_list/service (selaras tabel
     * legacy), cache 1 jam 'summary_counts'; defensif 0 bila tabel
     * hilang. Pemanggil hanya mengirim key pada route guest.landing.
     *
     * @return array{users: int, orders: int, services: int}
     */
    protected function summaryCounts(): array
    {
        try {
            return Cache::remember('summary_counts', now()->addHour(), function (): array {
                return [
                    'users' => $this->safeTableCount('user'),
                    'orders' => $this->safeTableCount('order_list'),
                    'services' => $this->safeTableCount('service'),
                ];
            });
        } catch (\Throwable $e) {
            return [
                'users' => $this->safeTableCount('user'),
                'orders' => $this->safeTableCount('order_list'),
                'services' => $this->safeTableCount('service'),
            ];
        }
    }

    /**
     * Count tabel secara defensif: 0 bila tabel tidak ada / DB gagal.
     */
    protected function safeTableCount(string $table): int
    {
        try {
            if (! Schema::hasTable($table)) {
                return 0;
            }

            return (int) DB::table($table)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Popup informasi untuk layout user hasil clone CI.
     *
     * CI: MY_Controller::render() memuat info_model is_popup='1',
     * order_by id DESC, limit 5, tetapi new.php/vertical.php hanya
     * menampilkannya bila user() ada dan is_read_popup == '0'
     * (modal itu sendiri yang digate layout). Di sini hanya request
     * user login (guard web) yang menerima daftarnya; tamu/admin
     * mendapat array kosong.
     *
     * Teks legacy di DB bisa tersimpan sebagai mojibake (mis. "â™»ï¸");
     * category dan content dipulihkan saat dibaca via
     * LegacyText::repairMojibake tanpa menulis balik ke database.
     *
     * @return array<int, array{id: mixed, category: mixed, content: mixed, created_at: mixed}>
     */
    protected function infoPopup(Request $request): array
    {
        if (! $request->user('web')) {
            return [];
        }

        try {
            if (! Schema::hasTable('info')
                || ! Schema::hasColumn('info', 'is_popup')
                || ! Schema::hasColumn('info', 'category')
                || ! Schema::hasColumn('info', 'content')
                || ! Schema::hasColumn('info', 'created_at')) {
                return [];
            }

            return DB::table('info')
                ->select(['id', 'category', 'content', 'created_at'])
                ->where('is_popup', 1)
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(static function ($row): array {
                    $data = (array) $row;

                    if (is_string($data['category'] ?? null)) {
                        $data['category'] = LegacyText::repairMojibake($data['category']);
                    }

                    if (is_string($data['content'] ?? null)) {
                        $data['content'] = SafeHtml::sanitize(
                            LegacyText::repairMojibake($data['content'])
                        );
                    }

                    return $data;
                })
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Jumlah tiket belum dibaca pihak lawan, meniru badge CI.
     *
     * CI: MY_Controller::render() menghitung ticket_model user_id=user()
     * dan is_read_user='0' untuk user; render_admin() menghitung
     * is_read_admin='0' untuk admin. Badge ditampilkan bila > 0.
     * Bila kedua guard terisi, area /admin memakai hitungan admin
     * (sejalan render_admin), selain itu hitungan user.
     */
    protected function unreadTicket(Request $request): int
    {
        try {
            if (! Schema::hasTable('ticket')) {
                return 0;
            }

            $user = $request->user('web');
            $admin = $request->user('admin');
            $onAdminArea = $request->is('admin') || $request->is('admin/*');

            if ($onAdminArea && $admin) {
                if (! Schema::hasColumn('ticket', 'is_read_admin')) {
                    return 0;
                }

                return (int) DB::table('ticket')
                    ->where('is_read_admin', 0)
                    ->count();
            }

            if ($user) {
                if (! Schema::hasColumn('ticket', 'user_id')
                    || ! Schema::hasColumn('ticket', 'is_read_user')) {
                    return 0;
                }

                return (int) DB::table('ticket')
                    ->where('user_id', $user->getKey())
                    ->where('is_read_user', 0)
                    ->count();
            }

            return 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Halaman statis untuk footer/sitemap, meniru CI.
     *
     * CI: MY_Controller::render() dan view landing.php memanggil
     * page_model->get_rows() tanpa where/order/limit. Hanya
     * id/title/slug yang dibagikan (view CI memakai slug+title);
     * content tidak ikut.
     *
     * @return array<int, array{id: mixed, title: mixed, slug: mixed}>
     */
    protected function morePages(): array
    {
        try {
            if (! Schema::hasTable('page')
                || ! Schema::hasColumn('page', 'title')
                || ! Schema::hasColumn('page', 'slug')) {
                return [];
            }

            return DB::table('page')
                ->select(['id', 'title', 'slug'])
                ->get()
                ->map(static fn ($row) => (array) $row)
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
