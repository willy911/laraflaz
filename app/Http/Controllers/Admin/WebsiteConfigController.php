<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Services\Mail\WebsiteConfigSmtp;
use App\Services\Media\ImageUploadService;
use App\Support\SafeHtml;
use App\Support\SafeOutboundUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

/**
 * Pengaturan website (tabel website_config key-value).
 *
 * Port CI admin/Website_config: method lama profile, landing_page,
 * social_media_contact, information_page, smtp, tags, register, recaptcha,
 * tripay, flazpay, waysender, others, qrisneo, cdn digabung menjadi satu
 * halaman dengan menu 14 seksi (lihat resources/js/pages/admin/settings/index.jsx).
 * Pemetaan seksi -> key mengikuti method CI tersebut; key §4 inventory
 * yang tidak punya method CI khusus ditempatkan di seksi yang masuk akal:
 *  - color_theme & footer_website -> profile (hidden)
 *  - cekmutasi_token & borneo_gateway_token -> others (hidden)
 * Key legacy gateway lama yang sudah tidak dipakai (lihat
 * IGNORED_LEGACY_KEYS) tidak lagi dikelola maupun ditampilkan.
 * Seluruh 73 key §4 aktif terpetakan tepat satu kali, ditambah 3 key
 * Cloudflare Turnstile di seksi recaptcha, 6 key CDN, serta key operasional
 * last_orders_marquee_show dan gopay_callback_secret di seksi others
 * (total 84 key kanonis).
 *
 * Masking secret: daftar SECRET_KEYS tidak pernah dikirim nilainya ke
 * browser. Props hanya berisi '••••••••' bila terisi + filled=true.
 * Pada update, nilai secret kosong / placeholder / tidak dikirim =
 * pertahankan nilai lama; hanya nilai baru non-kosong yang disimpan.
 * Key non-secret ditampilkan dan disimpan apa adanya.
 *
 * Whitelist update: `section` wajib berisi salah satu kunci TABS. Hanya
 * key pada seksi tersebut yang boleh ditulis; khusus seksi `others`
 * ditambah key ekstra yang sudah ada di tabel website_config tetapi
 * bukan key kanonis TABS mana pun. Key lintas-seksi / asing / nilai
 * berbentuk array pada field non-json_array ditolak seluruhnya tanpa
 * menulis apa pun. Bentuk request: values[tab][key] = value (bentuk flat
 * values[key] juga diterima). Upsert per key.
 */
class WebsiteConfigController extends Controller
{
    use AuthorizesAdminOwner;

    /** Placeholder untuk secret yang terisi (bukan nilai asli). */
    private const MASK = '••••••••';

    /**
     * Nama key website_config yang sensitif. Nilai aslinya TIDAK boleh
     * muncul di props/log/respons mana pun.
     *
     * @var list<string>
     */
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

    /**
     * Key legacy gateway lama yang masih mungkin tersisa di tabel
     * website_config. Tidak dikelola, tidak ditampilkan, dan tidak boleh
     * ditulis lewat seksi mana pun (termasuk `others`).
     *
     * @var list<string>
     */
    private const IGNORED_LEGACY_KEYS = [
        'paydisini_api_key',
    ];

    /**
     * Key checkbox CI: nilainya disimpan 'on' bila aktif dan '' bila tidak.
     *
     * @var list<string>
     */
    private const SWITCH_KEYS = [
        'smtp_auth',
        'register_show',
        'register_verif',
        'captcha_is_true',
        'turnstile_is_true',
        'is_website_under_maintenance',
        'hall_of_fame_show',
        'monitoring_show',
        'last_orders_marquee_show',
    ];

    /**
     * Key switch yang default ON bila key belum ada di tabel website_config.
     * Bila key SUDAH ADA dengan value '' (off), nilainya tetap ''.
     *
     * @var list<string>
     */
    private const DEFAULT_ON_KEYS = [
        'last_orders_marquee_show',
    ];

    /**
     * Field upload gambar (name input file = key website_config).
     *
     * @var list<string>
     */
    private const IMAGE_UPLOAD_KEYS = [
        'logo',
        'logo_sm',
        'favicon',
        'meta_tags_image',
        'landing_header_img',
    ];

    /**
     * Field website_config berisi HTML yang dirender di frontend: wajib
     * disanitasi allowlist sebelum ditulis ke database.
     *
     * @var list<string>
     */
    private const HTML_CONTENT_KEYS = [
        'order_info',
        'deposit_info',
        'register_tos',
    ];

    /**
     * Tab (nama method CI Website_config) -> daftar key website_config.
     * Urutan tab mengikuti urutan method CI.
     *
     * @var array<string, list<string>>
     */
    private const TABS = [
        'profile' => [
            'title', 'short_title', 'logo', 'logo_sm', 'favicon', 'color_theme',
            'meta_tags_author', 'meta_tags_description', 'meta_tags_image',
            'meta_tags_keywords', 'footer', 'footer_website',
            'is_website_under_maintenance',
        ],
        'landing_page' => [
            'landing_title', 'landing_slogan_text', 'landing_header_img',
            'landing_color_bg', 'landing_about_us', 'landing_faq_question',
            'landing_faq_answer', 'landing_widget_header', 'landing_widget_body',
            'landing_widget_icon', 'landing_total_order', 'landing_total_user',
            'landing_total_service',
        ],
        'social_media_contact' => [
            'social_media_facebook', 'social_media_instagram',
            'social_media_twitter', 'social_media_whatsapp',
            'social_media_youtube', 'contact_address', 'contact_email',
            'contact_phone_number',
        ],
        'information_page' => [
            'order_info', 'order_info_type', 'deposit_info', 'deposit_info_type',
        ],
        'smtp' => [
            'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password',
            'smtp_auth', 'smtp_encryption', 'smtp_from',
        ],
        'tags' => [
            'tags_header', 'tags_body',
        ],
        'register' => [
            'register_show', 'register_tos', 'register_verif',
        ],
        'recaptcha' => [
            'captcha_is_true', 'recaptcha_site_key', 'recaptcha_secret_key',
            'turnstile_is_true', 'turnstile_site_key', 'turnstile_secret_key',
        ],
        'tripay' => [
            'tripay_api_key', 'tripay_merchant_code', 'tripay_private_key',
        ],
        'flazpay' => [
            'flazpay_client_id', 'flazpay_merchant_id', 'flazpay_client_secret',
        ],
        'waysender' => [
            'waysender_api_key', 'waysender_endpoint', 'waysender_sender',
        ],
        'others' => [
            'monitoring_show', 'hall_of_fame_show', 'last_orders_marquee_show',
            'bonus_refferal',
            'limit_order', 'kpi_target_order_monthly',
            'kpi_target_revenue_monthly', 'kpi_target_profit_monthly',
            'cekmutasi_token', 'borneo_gateway_token',
            'gopay_callback_secret',
        ],
        'qrisneo' => [
            'qrisneo', 'qrisdana',
        ],
        'cdn' => [
            'cdn_url', 'cdn_endpoint', 'cdn_bucket', 'cdn_region',
            'cdn_access_key_id', 'cdn_secret_access_key',
        ],
    ];

    /**
     * Metadata UI per key (label, tipe kontrol, bantuan, placeholder,
     * opsi, dsb) agar halaman Laravel setara view CI admin website-config.
     * Key yang tidak punya kontrol di UI CI ditandai hidden.
     *
     * @var array<string, array<string, mixed>>
     */
    private const ITEM_META = [
        // Profile
        'title' => ['label' => 'Nama Website'],
        'short_title' => ['label' => 'Nama Pendek Website'],
        'footer' => ['label' => 'Footer Website'],
        'logo' => [
            'label' => 'Logo',
            'type' => 'image',
            'accept' => '.png, .jpg, .jpeg, .webp',
            'tooltip' => 'Ukuran yang Disarankan: 150px x 150px',
        ],
        'logo_sm' => [
            'label' => 'Logo Small',
            'type' => 'image',
            'accept' => '.png, .jpg, .jpeg, .webp',
            'tooltip' => 'Ukuran yang Disarankan: 150px x 150px',
        ],
        'favicon' => [
            'label' => 'Favicon *',
            'type' => 'image',
            'accept' => '.ico, .webp',
            'tooltip' => 'Ukuran yang Disarankan minimal: 16px x 16px',
        ],
        'color_theme' => ['label' => 'Color Theme', 'hidden' => true],
        'meta_tags_author' => ['label' => 'Meta Tags Author'],
        'meta_tags_description' => [
            'label' => 'Meta Tags Description',
            'type' => 'textarea',
            'rows' => 5,
            'maxlength' => 255,
            'help' => '* Usahakan diantara 135 – 160 karakter',
        ],
        'meta_tags_image' => [
            'label' => 'Meta Tags Image',
            'type' => 'image',
            'accept' => '.png, .jpg, .jpeg, .webp',
            'tooltip' => 'Ukuran yang Disarankan: 300px x 300px',
        ],
        'meta_tags_keywords' => [
            'label' => 'Meta Tags Keywords',
            'type' => 'textarea',
            'rows' => 5,
        ],
        'footer_website' => ['label' => 'Footer Website (Footer)', 'hidden' => true],
        'is_website_under_maintenance' => [
            'label' => 'Situs web dalam pemeliharaan.',
            'type' => 'switch',
            'section_label' => 'Status Website',
        ],

        // Landing page
        'landing_title' => ['label' => 'Judul Halaman Depan Website'],
        'landing_slogan_text' => [
            'label' => 'Teks Slogan',
            'help' => 'Keterangan: Tiap kalimat dipisah koma. Contoh: Best SMM Indonesia,SMM Reseller.',
        ],
        'landing_header_img' => [
            'label' => 'Gambar Background Atas',
            'type' => 'image',
            'accept' => '.png, .jpg, .jpeg, .webp',
            'tooltip' => 'Ukuran yang Disarankan: 150px x 150px',
        ],
        'landing_color_bg' => [
            'label' => 'Warna Background Atas',
            'help' => 'Mencari kode warna',
            'help_link' => 'https://htmlcolorcodes.com/',
            'help_link_text' => 'Klik Disini',
            'help_after' => 'Contoh: #FF2D00',
        ],
        'landing_about_us' => [
            'label' => 'Tentang Kami',
            'type' => 'textarea',
            'rows' => 10,
        ],
        'landing_faq_question' => ['label' => 'Pertanyaan', 'type' => 'json_array'],
        'landing_faq_answer' => ['label' => 'Jawaban', 'type' => 'json_array'],
        'landing_widget_header' => ['label' => 'Header', 'type' => 'json_array'],
        'landing_widget_body' => ['label' => 'Body', 'type' => 'json_array'],
        'landing_widget_icon' => [
            'label' => 'Icon (Font Awesome)',
            'type' => 'json_array',
            'placeholder' => 'Example: fa fa-star',
        ],
        'landing_total_order' => [
            'label' => 'Total Pesanan Dikerjakan',
            'help' => 'Keterangan: Jika dikosongkan akan menampilkan data asli dari basis data website.',
        ],
        'landing_total_user' => [
            'label' => 'Total Pengguna',
            'help' => 'Keterangan: Jika dikosongkan akan menampilkan data asli dari basis data website.',
        ],
        'landing_total_service' => [
            'label' => 'Total Layanan',
            'help' => 'Keterangan: Jika dikosongkan akan menampilkan data asli dari basis data website.',
        ],

        // Sosial media & kontak
        'social_media_facebook' => ['label' => 'Facebook'],
        'social_media_instagram' => ['label' => 'Instagram'],
        'social_media_twitter' => ['label' => 'Twitter'],
        'social_media_whatsapp' => ['label' => 'Whatsapp'],
        'social_media_youtube' => ['label' => 'Youtube'],
        'contact_address' => ['label' => 'Alamat Lengkap', 'type' => 'textarea', 'rows' => 3],
        'contact_email' => ['label' => 'Email'],
        'contact_phone_number' => ['label' => 'Nomor Telepon'],

        // Informasi halaman
        'order_info' => [
            'label' => 'Konten Informasi Halaman Pemesanan',
            'type' => 'textarea',
            'rows' => 8,
        ],
        'order_info_type' => [
            'label' => 'Tipe Informasi Halaman Pemesanan',
            'type' => 'radio',
            'options' => ['modal' => 'MODAL', 'no-modal' => 'TANPA MODAL'],
        ],
        'deposit_info' => [
            'label' => 'Konten Informasi Halaman Deposit',
            'type' => 'textarea',
            'rows' => 8,
        ],
        'deposit_info_type' => [
            'label' => 'Tipe Informasi Halaman Deposit',
            'type' => 'radio',
            'options' => ['modal' => 'MODAL', 'no-modal' => 'TANPA MODAL'],
        ],

        // SMTP
        'smtp_host' => ['label' => 'Host'],
        'smtp_port' => ['label' => 'Port'],
        'smtp_username' => ['label' => 'Username'],
        'smtp_password' => ['label' => 'Password', 'type' => 'password'],
        'smtp_auth' => ['label' => 'Autentikasi', 'type' => 'switch'],
        'smtp_encryption' => [
            'label' => 'Enkripsi',
            'type' => 'select',
            'options' => ['0' => 'Tidak ada', 'ssl' => 'SSL', 'tls' => 'TLS'],
        ],
        'smtp_from' => ['label' => 'Email Dari', 'type' => 'email'],

        // Tag tambahan
        'tags_header' => [
            'label' => 'Di atas </head>',
            'type' => 'textarea',
            'rows' => 8,
            'monospace' => true,
        ],
        'tags_body' => [
            'label' => 'Di bawah <body>',
            'type' => 'textarea',
            'rows' => 8,
            'monospace' => true,
        ],

        // Register
        'register_show' => ['label' => 'Tampilkan Halaman Registrasi.', 'type' => 'switch'],
        'register_tos' => [
            'label' => 'Syarat & Ketentuan Layanan',
            'type' => 'textarea',
            'rows' => 8,
        ],
        'register_verif' => ['label' => 'Verifikasi Email.', 'type' => 'switch'],

        // ReCaptcha & Cloudflare Turnstile (hanya satu yang boleh aktif)
        'captcha_is_true' => ['label' => 'ReCaptcha Aktif', 'type' => 'switch'],
        'recaptcha_site_key' => ['label' => 'ReCaptcha Site Key'],
        'recaptcha_secret_key' => ['label' => 'ReCaptcha Secret Key', 'type' => 'password'],
        'turnstile_is_true' => ['label' => 'Aktifkan Cloudflare Turnstile', 'type' => 'switch'],
        'turnstile_site_key' => [
            'label' => 'Turnstile Site Key',
            'placeholder' => 'Turnstile Site Key',
        ],
        'turnstile_secret_key' => [
            'label' => 'Turnstile Secret Key',
            'type' => 'password',
            'placeholder' => 'Turnstile Secret Key',
        ],

        // Tripay
        'tripay_api_key' => [
            'label' => 'Tripay API KEY',
            'type' => 'password',
            'placeholder' => 'Tripay API KEY',
        ],
        'tripay_merchant_code' => [
            'label' => 'Tripay MERCHANT CODE',
            'placeholder' => 'Tripay MERCHANT CODE',
        ],
        'tripay_private_key' => [
            'label' => 'Tripay PRIVATE KEY',
            'type' => 'password',
            'placeholder' => 'Tripay PRIVATE KEY',
        ],

        // FlazPay
        'flazpay_client_id' => [
            'label' => 'FlazPay Client Id',
            'type' => 'password',
            'placeholder' => 'FlazPay Client Id',
        ],
        'flazpay_merchant_id' => [
            'label' => 'FlazPay Merchant Id',
            'placeholder' => 'FlazPay Merchant Id',
        ],
        'flazpay_client_secret' => [
            'label' => 'FlazPay Client Secret',
            'type' => 'password',
            'placeholder' => 'FlazPay Client Secret',
        ],

        // Waysender
        'waysender_api_key' => [
            'label' => 'Waysender API KEY',
            'type' => 'password',
            'placeholder' => 'Waysender API KEY',
        ],
        'waysender_endpoint' => [
            'label' => 'Waysender End Point',
            'placeholder' => 'Waysender End Point',
        ],
        'waysender_sender' => [
            'label' => 'Waysender Sender',
            'placeholder' => 'Waysender Sender (62xxxx)',
        ],

        // Lainnya
        'monitoring_show' => ['label' => 'Tampilkan Monitoring', 'type' => 'switch'],
        'hall_of_fame_show' => ['label' => 'Tampilkan Top Pengguna', 'type' => 'switch'],
        'last_orders_marquee_show' => [
            'label' => 'Tampilkan Marquee Pesanan Terbaru',
            'type' => 'switch',
            'help' => 'Menampilkan marquee "baru saja memesan" di dashboard pengguna.',
        ],
        'bonus_refferal' => [
            'label' => 'Bonus Refferal',
            'placeholder' => 'Bonus Refferal',
            'help' => 'Hitungan persen harap input angka saja',
            'default' => '1',
        ],
        'limit_order' => [
            'label' => 'Limit Pesanan',
            'placeholder' => 'Limit Order',
            'help' => 'Limit order pada target yang sama',
            'default' => '0',
        ],
        'kpi_target_order_monthly' => [
            'label' => 'Target Order Bulanan',
            'type' => 'number',
            'min' => 0,
            'placeholder' => 'Contoh: 50000',
            'default' => '50000',
        ],
        'kpi_target_revenue_monthly' => [
            'label' => 'Target Revenue Bulanan',
            'type' => 'number',
            'min' => 0,
            'placeholder' => 'Contoh: 50000000',
            'default' => '50000000',
        ],
        'kpi_target_profit_monthly' => [
            'label' => 'Target Profit Bulanan',
            'type' => 'number',
            'min' => 0,
            'placeholder' => 'Contoh: 10000000',
            'default' => '10000000',
        ],
        'cekmutasi_token' => [
            'label' => 'Cekmutasi Token',
            'type' => 'password',
            'hidden' => true,
        ],
        'borneo_gateway_token' => [
            'label' => 'Borneo Gateway Token',
            'type' => 'password',
            'hidden' => true,
        ],
        'gopay_callback_secret' => [
            'label' => 'Secret Callback GoPay',
            'type' => 'password',
            'placeholder' => 'Secret Callback GoPay',
            'help' => 'Secret HMAC-SHA256 raw body untuk POST /callback/gopay. Kosongkan untuk mempertahankan nilai lama.',
        ],

        // Qris
        'qrisneo' => ['label' => 'Qris Code', 'placeholder' => 'Qris code'],
        'qrisdana' => ['label' => 'Qris Code', 'placeholder' => 'Qris code'],

        // CDN (S3-compatible / Cloudflare R2)
        'cdn_url' => [
            'label' => 'CDN URL',
            'placeholder' => 'https://cdn.domain.com',
            'help' => 'URL publik CDN. Kosongkan untuk fallback ke storage lokal.',
        ],
        'cdn_endpoint' => [
            'label' => 'CDN Endpoint (S3/R2)',
            'placeholder' => 'https://<accountid>.r2.cloudflarestorage.com',
        ],
        'cdn_bucket' => [
            'label' => 'CDN Bucket',
            'placeholder' => 'nama-bucket',
        ],
        'cdn_region' => [
            'label' => 'CDN Region',
            'placeholder' => 'auto',
            'default' => 'auto',
            'help' => 'Isi auto untuk Cloudflare R2 atau us-east-1 untuk AWS S3.',
        ],
        'cdn_access_key_id' => [
            'label' => 'CDN Access Key ID',
            'placeholder' => 'Access Key ID',
        ],
        'cdn_secret_access_key' => [
            'label' => 'CDN Secret Access Key',
            'type' => 'password',
            'placeholder' => 'Secret Access Key',
        ],
    ];

    /**
     * Field wajib CI per seksi. Karena `section` wajib valid, validasi ini
     * selalu dijalankan untuk seksi yang bersangkutan.
     * smtp_auth tidak diwajibkan non-kosong karena checkbox mati bernilai ''.
     *
     * @var array<string, list<string>>
     */
    private const SECTION_REQUIRED = [
        'profile' => [
            'title', 'short_title', 'footer', 'meta_tags_description',
            'meta_tags_keywords', 'meta_tags_author',
        ],
        'landing_page' => [
            'landing_title', 'landing_slogan_text', 'landing_about_us',
            'landing_color_bg',
        ],
        'social_media_contact' => [
            'social_media_facebook', 'social_media_instagram',
            'social_media_youtube', 'social_media_whatsapp',
            'social_media_twitter', 'contact_address',
            'contact_phone_number', 'contact_email',
        ],
        'information_page' => ['order_info', 'deposit_info'],
        'smtp' => [
            'smtp_host', 'smtp_from', 'smtp_encryption', 'smtp_port',
            'smtp_username', 'smtp_password',
        ],
    ];

    /**
     * Daftar key sensitif (dipakai juga oleh middleware shared props agar
     * websiteConfig yang dikirim ke browser tidak membocorkan secret).
     *
     * @return list<string>
     */
    public static function secretKeys(): array
    {
        return self::SECRET_KEYS;
    }

    public function __construct(private readonly ImageUploadService $imageUpload) {}

    public function index(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $rows = DB::table('website_config')->pluck('value', 'name');

        $tabs = [];
        $known = [];
        foreach (self::TABS as $tab => $keys) {
            $items = [];
            foreach ($keys as $key) {
                $known[$key] = true;
                $items[] = $this->item($key, $rows->get($key), $rows->has($key));
            }
            $tabs[$tab] = $items;
        }

        // Key yang ada di tabel tetapi tidak ada di daftar §4 (mis. key
        // operasional baru) tetap ditampilkan di tab others agar tidak
        // hilang dari halaman, dengan masking yang sama bila sensitif.
        $extraKeys = array_values(array_diff(
            array_keys($rows->all()),
            array_keys($known),
            self::IGNORED_LEGACY_KEYS
        ));
        sort($extraKeys);
        foreach ($extraKeys as $key) {
            $tabs['others'][] = $this->item($key, $rows->get($key), true, true);
        }

        return Inertia::render('admin/settings/index', [
            'tabs' => $tabs,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $values = $request->input('values', []);

        if (! is_array($values)) {
            $message = 'Format nilai pengaturan tidak valid.';

            return back()->with('responseError', $message)->withErrors(['values' => $message]);
        }

        $section = $request->input('section');

        if (! is_string($section) || $section === '' || ! array_key_exists($section, self::TABS)) {
            $message = 'Seksi pengaturan tidak valid.';

            return back()->with('responseError', $message)->withErrors(['section' => $message]);
        }

        $flat = $this->flattenValues($values);
        $allowed = $this->allowedKeysForSection($section);

        // Semua key wajib milik seksi yang diklaim; key lintas-seksi atau
        // key asing menolak seluruh request sebelum upload/DB.
        $keyErrors = $this->validateAllowedKeys($section, $flat, $allowed);
        if ($keyErrors !== []) {
            $message = (string) reset($keyErrors);

            return back()->with('responseError', $message)->withErrors($keyErrors);
        }

        // Hanya key bertipe json_array yang boleh berupa array; field biasa
        // wajib scalar/null.
        $shapeErrors = $this->validateValueShapes($flat);
        if ($shapeErrors !== []) {
            $message = (string) reset($shapeErrors);

            return back()->with('responseError', $message)->withErrors($shapeErrors);
        }

        $errors = $this->validateSection($section, $flat);
        if ($errors !== []) {
            $first = (string) reset($errors);

            return back()->with('responseError', $first)->withErrors($errors);
        }

        // ReCaptcha dan Cloudflare Turnstile saling eksklusif: bila request
        // menyentuh salah satu switch captcha dan hasil akhirnya keduanya
        // aktif, tolak seluruh request tanpa menulis apa pun ke DB.
        $captchaErrors = $this->validateCaptchaExclusivity($flat);
        if ($captchaErrors !== []) {
            $message = (string) reset($captchaErrors);

            return back()->with('responseError', $message)->withErrors($captchaErrors);
        }

        // File upload hanya boleh untuk key upload milik seksi yang diklaim.
        foreach (array_keys($request->allFiles()) as $fileKey) {
            $fileKey = (string) $fileKey;

            if (! isset($allowed[$fileKey]) || ! in_array($fileKey, self::IMAGE_UPLOAD_KEYS, true)) {
                $message = "File {$fileKey} tidak diizinkan untuk seksi {$section}.";

                return back()->with('responseError', $message)->withErrors([$fileKey => $message]);
            }
        }

        // Validasi file upload lebih dulu: bila ada yang invalid, jangan
        // menyimpan apa pun dan kembalikan pesan error yang jelas.
        $uploads = [];
        foreach (self::IMAGE_UPLOAD_KEYS as $fileKey) {
            if (! isset($allowed[$fileKey]) || ! $request->hasFile($fileKey)) {
                continue;
            }

            $file = $request->file($fileKey);

            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                $message = "File {$fileKey} tidak valid.";

                return back()->with('responseError', $message)->withErrors([$fileKey => $message]);
            }

            $validator = Validator::make(
                ['file' => $file],
                ['file' => ['required', 'file', 'mimes:jpg,jpeg,png,gif,ico,webp', 'max:10000']]
            );

            if ($validator->fails()) {
                $message = "File {$fileKey} tidak valid: ".$validator->errors()->first('file');

                return back()->with('responseError', $message)->withErrors([$fileKey => $message]);
            }

            $uploads[$fileKey] = $file;
        }

        $uploaded = [];

        try {
            $oldValues = $uploads === []
                ? collect()
                : DB::table('website_config')
                    ->whereIn('name', array_keys($uploads))
                    ->pluck('value', 'name');

            foreach ($uploads as $fileKey => $file) {
                $relative = $this->imageUpload->upload($file, 'assets/upload')
                    ?? $this->moveUploadedImage($file);

                if ($relative === null) {
                    foreach ($uploaded as $done) {
                        $this->deleteUploadedFile($done['new']);
                    }

                    $message = "Gagal menyimpan file {$fileKey}.";

                    return back()->with('responseError', $message)->withErrors([$fileKey => $message]);
                }

                $uploaded[$fileKey] = [
                    'new' => $relative,
                    'old' => $oldValues->get($fileKey),
                ];
            }

            DB::transaction(function () use ($flat, $allowed, $uploaded): void {
                foreach ($flat as $key => $value) {
                    if (! isset($allowed[$key])) {
                        continue;
                    }

                    // Field upload yang dikirim sebagai file ditulis dari
                    // hasil upload di bawah, bukan dari nilai teks request.
                    if (array_key_exists($key, $uploaded)) {
                        continue;
                    }

                    if (in_array($key, self::SWITCH_KEYS, true)) {
                        $value = $this->normalizeSwitch($value);
                    }

                    $stringValue = $this->stringify($value);

                    if ($stringValue === null) {
                        continue;
                    }

                    if (in_array($key, self::HTML_CONTENT_KEYS, true)) {
                        $stringValue = SafeHtml::sanitize($stringValue);
                    }

                    // Secret: kosong / placeholder / tidak berubah tidak
                    // pernah menimpa nilai lama.
                    if ($this->isSecret($key)
                        && ($stringValue === '' || $stringValue === self::MASK)) {
                        continue;
                    }

                    DB::table('website_config')->updateOrInsert(
                        ['name' => $key],
                        ['value' => $stringValue]
                    );
                }

                foreach ($uploaded as $key => $info) {
                    DB::table('website_config')->updateOrInsert(
                        ['name' => $key],
                        ['value' => $info['new']]
                    );
                }
            });
        } catch (Throwable) {
            foreach ($uploaded as $info) {
                $this->deleteUploadedFile($info['new']);
            }

            return back()->with('responseError', 'Pengaturan website gagal disimpan.');
        }

        // Hapus file lama hanya setelah DB berhasil diperbarui, dan hanya
        // bila path lama aman berada di public/assets/upload/.
        foreach ($uploaded as $info) {
            $old = $info['old'] === null ? null : (string) $info['old'];

            if ($old !== null && ltrim($old, '/') !== $info['new']) {
                $this->deleteUploadedFile($old);
            }
        }

        return back()->with('responseSuccess', 'Pengaturan website berhasil disimpan.');
    }

    /**
     * Kirim email percobaan memakai konfigurasi SMTP website_config
     * (CI admin/Website_config::smtp?test=true).
     */
    public function smtpTest(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        try {
            app(WebsiteConfigSmtp::class)->apply();

            $rows = DB::table('website_config')
                ->whereIn('name', ['contact_email', 'smtp_from', 'title'])
                ->pluck('value', 'name');

            $to = trim((string) ($rows->get('contact_email') ?? ''));

            if ($to === '') {
                $to = trim((string) ($rows->get('smtp_from') ?? ''));
            }

            if ($to === '') {
                return back()->with('responseError', 'Test kirim email gagal !!.');
            }

            $from = trim((string) ($rows->get('smtp_from') ?? ''));
            $title = trim((string) ($rows->get('title') ?? ''));

            Mail::raw('Ini adalah email percobaan dari konfigurasi SMTP website.', function ($message) use ($to, $from, $title): void {
                $message->to($to)->subject('TEST');

                if ($from !== '') {
                    $message->from($from, $title !== '' ? $title : (string) config('app.name'));
                }
            });

            return back()->with('responseSuccess', 'Test kirim email berhasil !!.');
        } catch (Throwable) {
            return back()->with('responseError', 'Test kirim email gagal !!.');
        }
    }

    /**
     * Uji koneksi CDN memakai nilai form seksi cdn (fallback ke secret
     * tersimpan di DB bila field secret dikosongkan). Secret tidak pernah
     * ditulis ke flash/log.
     */
    public function cdnTest(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        try {
            $values = $request->input('values', []);
            $flat = is_array($values) ? $this->flattenValues($values) : [];

            $overrides = [];
            foreach (self::TABS['cdn'] as $key) {
                if (array_key_exists($key, $flat) && ! is_array($flat[$key])) {
                    $overrides[$key] = $flat[$key] === null ? '' : (string) $flat[$key];
                }
            }

            $result = $this->imageUpload->testConnection($overrides);
            $message = (string) ($result['message'] ?? '');

            if (($result['ok'] ?? false) === true) {
                return back()->with('responseSuccess', $message !== '' ? $message : 'Koneksi CDN berhasil.');
            }

            return back()->with('responseError', $message !== '' ? $message : 'Koneksi CDN gagal.');
        } catch (Throwable) {
            return back()->with('responseError', 'Koneksi CDN gagal diuji.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $key, mixed $stored, bool $exists, bool $hiddenExtra = false): array
    {
        $secret = $this->isSecret($key);
        $rawValue = $exists && $stored !== null ? (string) $stored : '';

        // Key yang belum ada di DB memakai default ON; key yang sudah ada
        // dengan value '' (off) tetap ''.
        if (! $exists && in_array($key, self::DEFAULT_ON_KEYS, true)) {
            $rawValue = 'on';
        }

        $filled = $rawValue !== '';
        $meta = self::ITEM_META[$key] ?? [];

        $type = (string) ($meta['type'] ?? ($secret ? 'password' : 'text'));

        if (in_array($key, self::IMAGE_UPLOAD_KEYS, true)) {
            $type = 'image';
        }

        $item = [
            'name' => $key,
            'label' => (string) ($meta['label'] ?? ucfirst(str_replace('_', ' ', $key))),
            'value' => $secret ? ($filled ? self::MASK : '') : $rawValue,
            'secret' => $secret,
            'filled' => $filled,
            'hidden' => $hiddenExtra || (bool) ($meta['hidden'] ?? false),
            'type' => $type,
        ];

        foreach ([
            'help', 'help_link', 'help_link_text', 'help_after', 'placeholder',
            'options', 'accept', 'tooltip', 'default', 'maxlength', 'rows',
            'min', 'monospace', 'section_label',
        ] as $field) {
            if (array_key_exists($field, $meta)) {
                $item[$field] = $meta[$field];
            }
        }

        if (in_array($key, self::IMAGE_UPLOAD_KEYS, true)) {
            $item['preview_url'] = $filled ? $this->previewUrl($rawValue) : null;
        }

        return $item;
    }

    private function previewUrl(string $value): string
    {
        if (preg_match('#^(https?:)?//#i', $value) === 1 || str_starts_with($value, '/') || str_starts_with($value, 'data:')) {
            return $value;
        }

        return '/'.ltrim($value, '/');
    }

    private function isSecret(string $key): bool
    {
        return in_array($key, self::SECRET_KEYS, true);
    }

    /**
     * Seluruh key kanonis yang terpetakan di TABS.
     *
     * @return array<string, true>
     */
    private function canonicalKeys(): array
    {
        $canonical = [];
        foreach (self::TABS as $keys) {
            foreach ($keys as $key) {
                $canonical[$key] = true;
            }
        }

        return $canonical;
    }

    /**
     * Whitelist key untuk satu seksi valid: key TABS seksi tersebut, dan
     * khusus `others` ditambah key ekstra DB yang bukan key kanonis TABS.
     *
     * @return array<string, true>
     */
    private function allowedKeysForSection(string $section): array
    {
        $allowed = [];
        foreach (self::TABS[$section] as $key) {
            $allowed[$key] = true;
        }

        if ($section === 'others') {
            $canonical = $this->canonicalKeys();

            foreach (DB::table('website_config')->pluck('name') as $name) {
                $name = (string) $name;

                if (in_array($name, self::IGNORED_LEGACY_KEYS, true)) {
                    continue;
                }

                if (! isset($canonical[$name])) {
                    $allowed[$name] = true;
                }
            }
        }

        return $allowed;
    }

    /**
     * Tolak seluruh request bila ada key di luar whitelist seksi.
     *
     * @param  array<string, mixed>  $flat
     * @param  array<string, true>  $allowed
     * @return array<string, string>
     */
    private function validateAllowedKeys(string $section, array $flat, array $allowed): array
    {
        $errors = [];

        foreach (array_keys($flat) as $key) {
            $key = (string) $key;

            if (! isset($allowed[$key])) {
                $errors[$key] = "Pengaturan {$key} tidak diizinkan untuk seksi {$section}.";
            }
        }

        return $errors;
    }

    /**
     * Field biasa hanya boleh scalar/null; hanya key bertipe json_array yang
     * boleh berupa array.
     *
     * @param  array<string, mixed>  $flat
     * @return array<string, string>
     */
    private function validateValueShapes(array $flat): array
    {
        $errors = [];

        foreach ($flat as $key => $value) {
            $key = (string) $key;
            $isJsonArray = (self::ITEM_META[$key]['type'] ?? null) === 'json_array';

            if (is_array($value)) {
                if (! $isJsonArray) {
                    $errors[$key] = "Nilai {$key} tidak valid: harus berupa teks atau angka.";
                }

                continue;
            }

            if (! is_scalar($value) && $value !== null) {
                $errors[$key] = "Nilai {$key} tidak valid: harus berupa teks atau angka.";
            }
        }

        return $errors;
    }

    /**
     * Terima values[tab][key] maupun values[key] secara konsisten:
     * hasil akhir selalu map key => value mentah.
     *
     * @param  array<mixed>  $values
     * @return array<string, mixed>
     */
    private function flattenValues(array $values): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                foreach ($value as $innerKey => $innerValue) {
                    $flat[(string) $innerKey] = $innerValue;
                }
            } else {
                $flat[(string) $key] = $value;
            }
        }

        return $flat;
    }

    /** Nilai non-scalar kompleks (array) disimpan sebagai JSON seperti CI. */
    private function stringify(mixed $value): ?string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            return json_encode($value);
        }

        return null;
    }

    /**
     * Checkbox CI: 'on' bila aktif, '' bila tidak.
     */
    private function normalizeSwitch(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'on' : '';
        }

        if ($value === null) {
            return '';
        }

        if (is_scalar($value)) {
            $normalized = strtolower(trim((string) $value));

            return in_array($normalized, ['on', '1', 'true', 'yes'], true) ? 'on' : '';
        }

        return '';
    }

    /**
     * Tolak kombinasi ReCaptcha + Turnstile yang sama-sama aktif. Hanya
     * berlaku bila request mengirim salah satu switch captcha; request
     * seksi lain yang tidak menyertakan captcha tidak terpengaruh.
     *
     * @param  array<string, mixed>  $flat
     * @return array<string, string>
     */
    private function validateCaptchaExclusivity(array $flat): array
    {
        $keys = ['captcha_is_true', 'turnstile_is_true'];

        if (! array_key_exists($keys[0], $flat) && ! array_key_exists($keys[1], $flat)) {
            return [];
        }

        $effective = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $flat)) {
                $effective[$key] = $this->normalizeSwitch($flat[$key]);
            } else {
                $effective[$key] = $this->normalizeSwitch(
                    DB::table('website_config')->where('name', $key)->value('value')
                );
            }
        }

        if ($effective['captcha_is_true'] === 'on' && $effective['turnstile_is_true'] === 'on') {
            $message = 'Hanya satu layanan captcha yang dapat diaktifkan.';

            return ['values.recaptcha.turnstile_is_true' => $message];
        }

        return [];
    }

    /**
     * Validasi aturan seksi (rules CI). Seksi sudah dipastikan valid oleh
     * update() sebelum helper ini dipanggil.
     *
     * @param  array<string, mixed>  $flat
     * @return array<string, string>
     */
    private function validateSection(string $section, array $flat): array
    {
        $errors = [];

        if ($section === 'landing_page') {
            $widgetCount = $this->arrayCount($flat['landing_widget_icon'] ?? null);

            if ($widgetCount < 2) {
                $errors['landing_widget_icon'] = 'Widget minimal 2';
            } elseif ($widgetCount > 4) {
                $errors['landing_widget_icon'] = 'Widget maksimal 4';
            }

            $faqCount = $this->arrayCount($flat['landing_faq_answer'] ?? null);

            if ($faqCount < 2) {
                $errors['landing_faq_answer'] = 'Pertanyaan Umum minimal 2';
            } elseif ($faqCount > 4) {
                $errors['landing_faq_answer'] = 'Pertanyaan Umum maksimal 4';
            }
        }

        foreach (self::SECTION_REQUIRED[$section] ?? [] as $key) {
            $value = $flat[$key] ?? null;

            if (is_array($value)) {
                continue;
            }

            if ($value === null || trim((string) $value) === '') {
                // Secret yang sudah terisi di DB boleh dibiarkan kosong
                // (berarti pertahankan nilai lama).
                if ($this->isSecret($key)) {
                    $existing = DB::table('website_config')->where('name', $key)->value('value');

                    if ($existing !== null && (string) $existing !== '' && (string) $existing !== self::MASK) {
                        continue;
                    }
                }

                if (! isset($errors[$key])) {
                    $label = (string) (self::ITEM_META[$key]['label'] ?? $key);
                    $errors[$key] = trim(str_replace('*', '', $label)).' wajib diisi.';
                }
            }
        }

        if ($section === 'social_media_contact'
            && isset($flat['contact_email'])
            && is_string($flat['contact_email'])
            && trim($flat['contact_email']) !== ''
            && ! filter_var(trim($flat['contact_email']), FILTER_VALIDATE_EMAIL)) {
            $errors['contact_email'] = 'Email tidak valid.';
        }

        if ($section === 'cdn') {
            $cdnEndpoint = $flat['cdn_endpoint'] ?? null;

            if (is_scalar($cdnEndpoint) && trim((string) $cdnEndpoint) !== '') {
                try {
                    SafeOutboundUrl::assertSafe((string) $cdnEndpoint);
                } catch (\InvalidArgumentException) {
                    $errors['cdn_endpoint'] = 'Endpoint CDN tidak valid atau tidak diizinkan.';
                }
            }

            $cdnUrl = $flat['cdn_url'] ?? null;

            if (is_scalar($cdnUrl) && trim((string) $cdnUrl) !== '') {
                try {
                    SafeOutboundUrl::assertSafe((string) $cdnUrl);
                } catch (\InvalidArgumentException) {
                    $errors['cdn_url'] = 'URL CDN tidak valid atau tidak diizinkan.';
                }
            }
        }

        return $errors;
    }

    private function arrayCount(mixed $value): int
    {
        if (is_array($value)) {
            return count($value);
        }

        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return count($decoded);
            }
        }

        return 0;
    }

    /**
     * Simpan file upload ke public/assets/upload/ dengan nama acak
     * 32 hex + ekstensi asli. Mengembalikan path relatif untuk DB.
     */
    private function moveUploadedImage(UploadedFile $file): ?string
    {
        try {
            $dir = $this->uploadDirectory();

            $ext = strtolower((string) $file->getClientOriginalExtension());

            if ($ext === '' || preg_match('/^[a-z0-9]+$/', $ext) !== 1) {
                $ext = strtolower((string) $file->extension());
            }

            if ($ext === '' || preg_match('/^[a-z0-9]+$/', $ext) !== 1) {
                $ext = 'img';
            }

            $name = bin2hex(random_bytes(16)).'.'.$ext;
            $file->move($dir, $name);

            if (! is_file($dir.DIRECTORY_SEPARATOR.$name)) {
                return null;
            }

            return 'assets/upload/'.$name;
        } catch (Throwable) {
            return null;
        }
    }

    private function uploadDirectory(): string
    {
        $dir = public_path('assets/upload');

        if (! is_dir($dir)) {
            File::ensureDirectoryExists($dir, 0755, true);
        }

        return $dir;
    }

    /**
     * Hapus file hanya bila path relatif menunjuk langsung ke dalam
     * public/assets/upload/ (tanpa traversal / subdirektori).
     */
    private function deleteUploadedFile(?string $oldValue): void
    {
        if ($oldValue === null) {
            return;
        }

        $relative = ltrim(trim($oldValue), '/');

        if (preg_match('#^assets/upload/[A-Za-z0-9._-]+$#', $relative) !== 1) {
            return;
        }

        $base = basename($relative);

        if ($base === '' || $base === '.' || $base === '..') {
            return;
        }

        $path = public_path('assets/upload/'.$base);

        if (is_file($path)) {
            @unlink($path);
        }
    }
}
