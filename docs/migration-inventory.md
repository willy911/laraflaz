# Migration Inventory — flazpedia CI3 → Laravel

Dokumen inventaris ini adalah peta migrasi untuk unit-unit porting berikutnya.
Sumber kebenaran: `flazpedia.com/` (CodeIgniter 3) dan database lokal `fp_test`
(XAMPP MySQL, hanya dibaca dengan `SELECT`/`SHOW`; tidak ada value secret yang
disalin ke dokumen ini — hanya nama variabel/key).

- CI3 routing: `application/config/routes.php` hanya berisi
  `default_controller = auth` dan `translate_uri_dashes = TRUE`. Artinya URL lama
  = `controller/method/param...` otomatis, termasuk folder `admin/`, `request/`,
  `cronjob/` (`admin_order` → `admin/order`, dst.). Karena itu **setiap
  `public function` adalah URL**.
- Database: `application/config/database.php` membaca `mainconfig.php`
  (nama key saja yang relevan; isinya tidak dicatat di sini).
- Target: Laravel 12 + Inertia di `flazpedia-laravel/`. Usulan grup route
  mengikuti pola `wuzzuser/routes/*.php` (file route per grup: `web.php`,
  `api.php`, `callback.php`, `user.php`, `ajax.php`, `auth.php`, dst.),
  controller di `App\Http\Controllers\{Guest,User,Admin,Api,Callback,Cronjob}`,
  halaman React di `resources/js/Pages/{guest,user,admin}`.
- Status istilah di dokumen ini:
  - **port** — dibangun ulang sebagai route/controller Laravel.
  - **frozen** — URL, nama parameter, dan bentuk respons **tidak boleh berubah**
    karena dipanggil pihak eksternal (API publik, gateway callback/notif,
    scheduler cron eksternal).
  - **redirect/alias** — URL lama di-redirect permanen, atau tetap dilayani
    sebagai alias sementara sampai pemanggil eksternal dipindah.

---

## 1. Controller CI per grup → controller Laravel usulan

### 1a. Publik (`application/controllers/`, 14 file)

Catatan: `Backup.php` seluruhnya kode yang dikomentari (skrip migrasi satu kali
dari tabel lama `services`/`service_cat`) — dikecualikan, lihat §5.

| Controller CI | Public methods (URL lama) | Controller Laravel usulan | Grup route target |
|---|---|---|---|
| `Auth` | `index` (default `/`), `login`, `pin`, `register($refferal)`, `verification($code)`, `forgot_password`, `reset_password($token)`, `logout`, `ip` | `Guest\AuthController` (+ `User\PinController` bila PIN dipakai pasca-login) | `routes/auth.php` (guest) + `routes/user.php` (logout/PIN) |
| `Page` | `not_found`, `site($i=false)`, `service_description($i)`, `price_list`, `info`, `service_log`, `hof($period=null)`, `monitoring`, `fav_service`, `unfav_service` | `Guest\PageController`, `Guest\ServiceDescriptionController`, `Guest\HallOfFameController`/`MonitoringController` | `routes/web.php` (guest) |
| `Order` | `single`, `massal`, `refill($i,$csrf)`, `cancel($i,$csrf)`, `history`, `refill_history`, `detail($i,$csrf)`, `graph` | `User\OrderController` | `routes/user.php` |
| `Deposit` | `new`, `history`, `invoice($i)`, `status($i)`, `detail($i)`, `confirm($i)`, `cancel($i)`, `graph` | `User\DepositController` — method CI `new` **harus diganti nama** (`create`/`store`, reserved keyword PHP) | `routes/user.php` |
| `Ticket` | `index`, `submit`, `reply($i,$csrf)` | `User\TicketController` | `routes/user.php` |
| `User` | `mode($mode)`, `layout($layout)`, `read_popup`, `log_login`, `log_balance_usage`, `setting` | `User\ProfileController` + aksi kecil (`mode/layout/read_popup`) sebagai `User\PreferenceController` | `routes/user.php` |
| `Staff` | `add_user`, `balance_transfer`, `refferal` | `User\StaffController` (fitur sub-akun staff/referral) | `routes/user.php` |
| `Childpanel` | `index` | `User\ChildPanelController` | `routes/user.php` |
| `Api` | `profile`, `services`, `order`, `status`, `cancel`, `refill`, `status_refill`, `deposit`, `deposit_methods`, `deposit_status`, `regenerate`, `documentation`, `documentationv2`, `v2` | `Api\*Controller` (`routes/api.php`), dipisah per aksi; `documentation*` boleh `Guest\ApiDocumentationController` | `routes/api.php` — **FROZEN** (§6) |
| `Callback` | `tripay`, `gopay` | `Callback\TripayController`, `Callback\GopayController` | `routes/callback.php` — **FROZEN** (§6) |
| `Paydisini` | `paydisini`, `callback` | `Callback\PaydisiniController` | `routes/callback.php` — **FROZEN** (§6) |
| `Notif` | `gomerchant`, `spay`, `dana`, `ovo`, `gopay`, `blubca`, `jago`, `neo`, `seabank`, `paydisini`, `flazpay`, `listener` | `Callback\NotifController` (satu controller, method per gateway) | `routes/callback.php` — **FROZEN** (§6) |
| `Mani` | `status` | Bukan halaman: polling status order ke provider API. Gabung ke `Cronjob\OrderStatusCommand` (§1d); URL lama dipertahankan sebagai alias frozen | `routes/console.php` (utama), alias di `routes/callback.php`/`web.php` sementara |
| `Backup` | — (seluruhnya dikomentari) | — dikecualikan (§5) | — |

### 1b. Admin (`application/controllers/admin/`, 45 file)

Semua dipetakan ke `App\Http\Controllers\Admin\*` dengan route group
`prefix=admin`, middleware admin, Inertia `Pages/admin/*`. Frontend lama:
213 file view, folder `views/admin/*` (45 folder) sejajar dengan daftar ini.

| Controller CI (`admin/`) | Methods | Controller Laravel usulan |
|---|---|---|
| `Access` | `index`, `form`, `delete` | `Admin\AccessController` |
| `Admin` | `index`, `form`, `delete` | `Admin\AdminUserController` |
| `Api` | `index`, `form`, `delete`, `detail`, `get_profile`, `status` | `Admin\ApiProviderController` (provider upstream) |
| `Apis` | `index`, `form` | `Admin\ApiProviderController` (tampilan ringkas; cek duplikasi dengan `Api`) |
| `Api_cancel` | `index`, `form`, `delete` | `Admin\ApiCancelController` |
| `Api_order` | `index`, `form`, `delete` | `Admin\ApiOrderController` |
| `Api_profile` | `index`, `form`, `delete` | `Admin\ApiProfileController` |
| `Api_refill` | `index`, `form`, `delete` | `Admin\ApiRefillController` |
| `Api_refill_status` | `index`, `form`, `delete` | `Admin\ApiRefillStatusController` |
| `Api_service` | `index`, `form`, `delete` | `Admin\ApiServiceController` |
| `Api_status` | `index`, `form`, `delete` | `Admin\ApiStatusController` |
| `Auth` | `index`, `setting`, `logout` | `Admin\AuthController`, `Admin\AuthSettingController` |
| `Auto_desc` | `index`, `form`, `delete` | `Admin\AutoDescController` |
| `Bank_account` | `index`, `borneo_gateway`, `cek_mutasi`, `ovo` | `Admin\BankAccountController` |
| `Banner` | `index`, `form`, `delete` | `Admin\BannerController` |
| `Childpanel` | `index`, `detail`, `status` | `Admin\ChildPanelController` |
| `Custom_price` | `index`, `form`, `delete` | `Admin\CustomPriceController` |
| `Deposit` | `report`, `direct`, `index`, `delete`, `confirm`, `detail`, `status`, `filter` | `Admin\DepositController` |
| `Deposit_method` | `index`, `form`, `delete`, `detail`, `status` | `Admin\DepositMethodController` |
| `Fetch_service_cat_on_cat` | `index`, `list_category`, `api` | `Admin\FetchServiceController@byCategory` |
| `Fetch_service_massal` | `index`, `api` | `Admin\FetchServiceController@massal` |
| `Fetch_service_massal_by_category` | `index`, `list_category`, `api` | `Admin\FetchServiceController@massalByCategory` |
| `Fetch_service_single` | `index`, `list_category`, `api`, `service`, `add` | `Admin\FetchServiceController@single` |
| `Get_services` | `index`, `ajax_services_update`, `ajax_services_add`, `ajax_services_last`, `ajax_services_addNow` | `Admin\FetchServiceController` (aksi AJAX di `routes/ajax` grup admin) |
| `Info` | `index`, `form`, `delete` | `Admin\InfoController` |
| `Location_user` | `index` | `Admin\LocationUserController` (cek tabel `location` — §2/§5) |
| `Log_balance_usage` | `index` | `Admin\LogBalanceUsageController` |
| `Log_bank_mutation` | `index` | `Admin\LogBankMutationController` |
| `Log_login_admin` | `index` | `Admin\LogLoginAdminController` |
| `Log_login_user` | `index` | `Admin\LogLoginUserController` |
| `Log_register_user` | `index` | `Admin\LogRegisterUserController` |
| `Log_sms` | `index` | `Admin\LogSmsController` |
| `Order` | `report`, `index`, `form`, `delete`, `detail`, `status`, `mass_edit`, `bulk_update`, `refill`, `force_refill`, `force_cancel`, `filter` | `Admin\OrderController` |
| `Page` | `index`, `form`, `delete` | `Admin\PageController` |
| `Refferal` | `index` | `Admin\ReferralController` (ejaan tabel `user_refferal` dipertahankan) |
| `Refill` | `index`, `delete`, `order`, `detail`, `status`, `filter` | `Admin\RefillController` |
| `Replace_keyword` | `index`, `form`, `delete` | `Admin\ReplaceKeywordController` |
| `Request` | `user` | `Admin\RequestUserController` (cek fungsi; nama generik) |
| `Service` | `index`, `form`, `delete`, `detail`, `status`, `update_service_by_api`, `service_off_by_api`, `filter`, `nonactive_all_data`, `active_all_data`, `delete_mass`, `nonaktif_massal`, `insight` | `Admin\ServiceController` |
| `Service_category` | `index`, `get_data`, `form`, `delete`, `empty`, `delete_mass` | `Admin\ServiceCategoryController` |
| `Service_recommended` | `index`, `service_list`, `form`, `delete` | `Admin\ServiceRecommendedController` |
| `Sms_gateway` | `index`, `form`, `delete` | `Admin\SmsGatewayController` (cek tabel `sms_gateway` — §2/§5) |
| `Ticket` | `index`, `delete`, `status`, `filter`, `submit`, `reply` | `Admin\TicketController` |
| `User` | `hof`, `index`, `form`, `delete`, `detail`, `status`, `verif`, `generate_api_key` | `Admin\UserController` |
| `Website_config` | `index`, `profile`, `landing_page`, `social_media_contact`, `information_page`, `smtp`, `tags`, `register`, `recaptcha`, `tripay`, `paydisini`, `waysender`, `others`, `qrisneo` | `Admin\WebsiteConfigController` (satu controller, tab per method; key di §4) |

Pola CRUD admin sangat seragam (`index/form/delete`, kadang `detail/status`) →
target RESTful Laravel (`index/create/store/edit/update/destroy`) dengan URL
admin lama di-alias/redirect (lihat `route-map.md`). Aksi massal/fetcher
(`Get_services`, `Fetch_service_*`, `Service::nonaktif_massal` dst.) adalah
endpoint AJAX internal admin — di Laravel tetap POST admin terautentikasi, bukan route
publik.

### 1c. Request / AJAX (`application/controllers/request/`, 8 file)

Semua adalah endpoint AJAX untuk halaman user. Target Laravel: grup
`routes/ajax.php` (prefix `request` dipertahankan sebagai alias frozen selama
transisi, karena view lama memanggilnya), controller
`App\Http\Controllers\User\Ajax\*` atau `Guest\Ajax\*` untuk yang publik.

| Controller CI (`request/`) | Methods | Controller Laravel usulan |
|---|---|---|
| `Auth` | `login`, `pin`, `register`, `forgot_password`, `reset_password` | `Guest\Ajax\AuthController` (atau gabung ke flow Inertia auth) |
| `Category` | `list` | `Ajax\CategoryController` |
| `Deposit` | `new` | `User\Ajax\DepositController@store` (method `new` → `store`) |
| `Methode_deposit` | `list`, `detail`, `get_balance` | `User\Ajax\DepositMethodController` |
| `Order` | `single`, `massal` | `User\Ajax\OrderController` |
| `Service` | `search`, `price_list`, `service_description`, `list`, `detail`, `price` | `Ajax\ServiceController` |
| `Staff` | `add_user`, `balance_transfer` | `User\Ajax\StaffController` |
| `Ticket` | `new`, `reply` | `User\Ajax\TicketController` |

### 1d. Cronjob (`application/controllers/cronjob/`, 6 file aktif + 2 mati)

| Controller CI (`cronjob/`) | Methods | Target Laravel |
|---|---|---|
| `Dana` | `check_balance` | `app/Console/Commands/CheckDanaBalance` |
| `Deposit` | `run` | `app/Console/Commands/RunDepositConfirmation` |
| `Layanan` | `updates` | `app/Console/Commands/SyncServices` (+ helper `array_group_by` lokal di file itu) |
| `Mutation` | `mymutasi`, `cekmutasi` | `app/Console/Commands/SyncMutations` (token dari `website_config('cekmutasi_token')` — nama key saja) |
| `Order` | `status`, `refund`, `refill`, `status_refill` | `app/Console/Commands/{SyncOrderStatus,RefundOrders,RunRefills,SyncRefillStatus}` |
| `Stats` | `refresh`, `backfill` | `app/Console/Commands/{RefreshServiceStats,BackfillServiceStats}` |

Semua endpoint HTTP lama `cronjob/*` dipanggil scheduler eksternal → **frozen**
(§6): pertahankan URL-nya sebagai alias bertoken/IP-allowlist sampai scheduler
eksternal dipindah ke `php artisan schedule:run`, lalu jadwalkan command di
`routes/console.php`.

---

## 2. Model CI (48 file) → tabel `fp_test`

Semua model CI adalah pola generik yang sama (`public $table`, `get_rows`,
`get_single_row/get_by_id`, `insert/update/delete`) — ekuivalen Eloquent model.
`fp_test` hasil `SHOW TABLES` berisi 43 tabel domain + tabel sistem Laravel
(`cache`, `cache_locks`, `failed_jobs`, `job_batches`, `jobs`, `migrations`,
`password_reset_tokens`, `sessions`).

| Model CI (`application/models/`) | `public $table` | Ada di `fp_test`? | Model Eloquent usulan |
|---|---|---|---|
| `Admin_model` | `admin` | ya | `App\Models\Admin` |
| `Api_cancel_model` | `api_cancel` | ya | `App\Models\ApiCancel` |
| `Api_model` | `api` | ya | `App\Models\Api` |
| `Api_order_model` | `api_order` | ya | `App\Models\ApiOrder` |
| `Api_profile_model` | `api_profile` | ya | `App\Models\ApiProfile` |
| `Api_refill_model` | `api_refill` | ya | `App\Models\ApiRefill` |
| `Api_refill_status_model` | `api_refill_status` | ya | `App\Models\ApiRefillStatus` |
| `Api_request_param_model` | `api_request_param` | ya | `App\Models\ApiRequestParam` |
| `Api_service_model` | `api_service` | ya | `App\Models\ApiService` |
| `Api_status_model` | `api_status` | ya | `App\Models\ApiStatus` |
| `Autoadd_desc_model` | `auto_desc` | ya | `App\Models\AutoDesc` |
| `Bank_account_model` | `bank_account` | ya | `App\Models\BankAccount` |
| `Bank_mutation_model` | `bank_mutation` | ya | `App\Models\BankMutation` |
| `Banner_model` | `banner` | ya | `App\Models\Banner` |
| `Cancel_model` | `cancel_list` | ya | `App\Models\CancelList` |
| `Child_model` | `child` | ya | `App\Models\Child` |
| `Cookie_model` | `cookie` | ya | `App\Models\Cookie` (legacy `smm_login` — §7) |
| `Custom_price_model` | `custom_price` | ya | `App\Models\CustomPrice` |
| `Deposit_method_model` | `deposit_method` | ya | `App\Models\DepositMethod` |
| `Deposit_methode_param_model` | `deposit_methode_param` | ya | `App\Models\DepositMethodeParam` |
| `Deposit_model` | `deposit` | ya | `App\Models\Deposit` |
| `Info_model` | `info` | ya | `App\Models\Info` |
| `Location_model` | `location` | **tidak** | verifikasi unit porting sebelum dibuat (§5) |
| `Log_balance_usage_model` | `log_balance_usage` | ya | `App\Models\LogBalanceUsage` |
| `Log_bank_mutation_model` | `bank_mutation` | ya (sama dgn `Bank_mutation_model`) | duplikat kandidat — gabung ke `BankMutation` |
| `Log_login_admin_model` | `log_login_admin` | ya | `App\Models\LogLoginAdmin` |
| `Log_login_user_model` | `log_login_user` | ya | `App\Models\LogLoginUser` |
| `Log_register_user_model` | `log_register_user` | ya | `App\Models\LogRegisterUser` |
| `Log_sms_model` | `log_sms` | ya | `App\Models\LogSms` |
| `Order_model` | `order_list` | ya | `App\Models\OrderList` |
| `Page_model` | `page` | ya | `App\Models\Page` |
| `Refill_model` | `refill_list` | ya | `App\Models\RefillList` |
| `Replace_keyword_model` | `replace_keyword` | ya | `App\Models\ReplaceKeyword` |
| `Service_category_model` | `service_category` | ya | `App\Models\ServiceCategory` |
| `Service_favorit_model` | `service_favorit` | ya | `App\Models\ServiceFavorit` |
| `Service_favorites_model` | `service_favorites` | **tidak** | kandidat duplikat `Service_favorit_model` (§5) |
| `Service_log_model` | `service_log` | ya | `App\Models\ServiceLog` |
| `Service_logs_model` | `service_logs` | **tidak** | kandidat duplikat `Service_log_model` (§5) |
| `Service_model` | `service` | ya | `App\Models\Service` |
| `Service_recommended_model` | `service_recommended` | ya | `App\Models\ServiceRecommended` |
| `Service_rekomendasi_model` | `service_rekomendasi` | **tidak** | kandidat duplikat `Service_recommended_model` (§5) |
| `Service_stats_cache_model` | `service_stats_cache` | ya | `App\Models\ServiceStatsCache` |
| `Sms_gateway_model` | `sms_gateway` | **tidak** | verifikasi unit porting sebelum dibuat (§5) |
| `Ticket_model` | `ticket` | ya | `App\Models\Ticket` |
| `Ticket_reply_model` | `ticket_reply` | ya | `App\Models\TicketReply` |
| `User_model` | `user` | ya | `App\Models\User` |
| `User_refferal_model` | `user_refferal` | ya | `App\Models\UserRefferal` (ejaan `refferal` dipertahankan) |
| `Website_config_model` | `website_config` | ya | `App\Models\WebsiteConfig` + service §3 |

Tabel `fp_test` tanpa model CI: `service_stats_meta` — dikelola langsung oleh
cronjob `Stats` (`get_meta`/`set_meta`/`create_table_if_not_exists` di file itu,
`SHOW COLUMNS` terkonfirmasi). Model Eloquent usulan: `ServiceStatsMeta`,
atau tetap dikelola service stats.

Hitung cek: 48 model − 1 tabel duplikat (`bank_mutation`) = 47 tabel dimaksud;
5 tidak ada di `fp_test` (`location`, `service_favorites`, `service_logs`,
`service_rekomendasi`, `sms_gateway`) → 42, + `service_stats_meta` = **43 tabel
domain**, cocok dengan `SHOW TABLES`.

---

## 3. Libraries & helpers CI → `App\Services` / `App\Support`

### `application/libraries/Lib.php` (class `Lib`)

| Fungsi CI | Tujuan | Target Laravel |
|---|---|---|
| `encrypt_decrypt($action,$string)` (±baris 529) | Enkripsi/dekripsi legacy: `AES-256-CBC` via `openssl_encrypt/decrypt`, key = `hash(...)` dari variabel `$secret_key`, IV = `substr(hash(...$secret_iv),0,16)`, output `base64`. Variabel `$secret_key`/`$secret_iv` **hardcoded di file** — nilainya tidak dicatat; wajib **byte-compatible** | `App\Support\LegacyCrypto::encrypt/decrypt` — salin algoritma persis, pindah secret ke `.env`. Data lama (mis. `secret_key` provider di tabel `api`) terdekripsi hanya bila key/IV sama |
| `generate_api_key()` | Generate key user/provider | `App\Services\ApiKeyService` |
| `dataicon`, `service_color`, `status_info`, `icon_status_info`, `status_info_bg`, `status_ticket`, `status_order`, `status_deposit`, `type_ticket` | Mapping label/ikon/warna status | `App\Support\StatusPresenter` (+ enum bila perlu) |
| `service_log($i)` | Ringkasan log layanan | `App\Support\StatusPresenter` / `ServiceLogPresenter` |
| `tanggal_indonesia`, `tgl_indo`, `waktu_indonesia`, `format_datetime`, `format_date`, `format_time`, `time_elapsed_string`, `diff_date`, `list_date_range`, `sum_date` | Format tanggal/waktu Indonesia | `App\Support\DateFormatter` (Carbon) |
| `format_chart` | Bentuk data grafik dashboard | `App\Support\ChartFormatter` |
| `hp`, `nohp` | Normalisasi nomor HP | `App\Support\PhoneNumber` |
| `connect` (private), `sendMessage($phone,$msg)`, `curl(...)` | Kirim WA/SMS + HTTP helper | `App\Services\NotificationService` (client gateway, kredensial dari `website_config` — lihat §4 waysender) |
| `convert($data)` (baris ±547) + `convertCRC16` | Ubah QRIS dinamis↔statis / hitung CRC16 — **duplikat** dengan `Qriss.php` | satu implementasi di `QrissService` (§3, `Qriss`) |

### `application/libraries/` lain

| Library CI | Fungsi publik utama | Target Laravel |
|---|---|---|
| `Tripay.php` | `open_payment`, `fee_calculator` (+ `request` protected) | `App\Services\Payment\TripayService`; kredensial dari key `tripay_*` (§4) |
| `Qriss.php` | `convert` (TLV parse/build, CRC16, generate invoice) | `App\Services\Payment\QrissService` |
| `Ovo.php` | `sendOtp`, `OTPVerify`, `getAuthToken`, `getPublicKeys`, `getLastTransactions`, `getTransactionDetails`, `getFavoriteTransfer`, `transactionHistory`, `walletInquiry`, `getEmail`, `generateUUIDV4/RandomSHA256` | `App\Services\Payment\OvoService` (client mutasi/OTP e-wallet) |
| `Gopay.php` | `loginRequest`, `getAuthToken`, `logout`, `getTransactionHistory`, `getBalance`, `getProfile`, `goClubMembership`, `paylaterProfile`, `kycStatus`, `isGojek`, `getQrid`, `transferGopay` | `App\Services\Payment\GopayService` |
| `BriMerchant.php` | `login`, `isLoggedIn/getSession`, `generateQris`, `generateQrisWithImage`, `checkQrisStatus`, `pollQrisStatus`, `getMutasiPage` | `App\Services\Payment\BriMerchantService`; file sesi `bri_session.json` → storage/cache Laravel |
| `Bca.php` | `instantiate`, `getBalance`, `getTransactions`, `cekSaldo` | `App\Services\Payment\BcaService` (dipakai jalur mutasi/`blubca`) |
| `Turnstile.php` | `verifyCaptcha` | `App\Services\Captcha\TurnstileVerifier` |
| `Recaptcha.php` | `verifyResponse`, `getScriptTag`, `getWidget` | `App\Services\Captcha\RecaptchaVerifier` (pilih satu: `website_config.captcha_is_true` + key `recaptcha_*` di §4) |
| `SMTP.php`, `PHPMailer.php` | Kirim email | **Tidak di-port** — pakai Laravel Mail (`App\Mail\*`, transporter SMTP dari key `smtp_*` §4) |
| `Phpqrcode.php` + folder `phpqrcode/` | Generate QR | Paket `simplesoftwareio/simple-qrcode` / `endroid/qr-code`; bundle lama + `cache/frame_*.dat` dikecualikan (§5) |

### `application/helpers/codew_helper.php`

| Fungsi CI | Target Laravel |
|---|---|
| `user($i='id')`, `admin($i='id')` | `Auth::user()` / guard admin — jangan port sebagai global helper session |
| `check_cookie($i)` | Middleware `legacy-cookie auth` sementara (cookie `smm_login` — §7), lalu pensiun |
| `cekMutasi($saldo,$mutasi)` | `App\Services\Payment\MutationChecker` (cek kecocokan nominal mutasi deposit) |
| `get_service_average($service_id)`, `get_service_stats_html($service_id)`, `get_recent_success_html($service_id,$limit=3)` | `App\Services\ServiceStatsService` — HTML yang dibangun helper harus menjadi props/komponen React (Inertia), bukan string HTML dari PHP |
| `website_config($i='')`, `set_website_config($name,$value)` | `App\Services\WebsiteConfigService::get/set` (cache, tabel `website_config` §4) |
| `search_key($array,$search)`, `search_key_array_reverse(...)` | `App\Support\ArrayHelper::searchKey` — **perilaku asli quirks**: rekursi berhenti pada elemen pertama yang tidak cocok di beberapa jalur; unit porting wajib menulis test karakterisasi dulu, lalu putuskan preserve-vs-fix (§7) |
| `currency($value)` | `App\Support\Money::format` (format ribuan `id-ID`) |
| `convert_text`, `convert_percent` | `App\Support\TextConverter` |
| `remove_emoji($string)` | `App\Support\TextConverter::removeEmoji` |
| `switch_status`, `switch_verif` | `App\Support\StatusPresenter` |
| `protect($str)` (`htmlentities(..., ENT_QUOTES, 'UTF-8')`) | **Jangan di-port ke API/React** — escaping otomatis Inertia/React; hanya relevan bila ada output HTML lama yang dipertahankan |
| `ai($input)` | Verifikasi semantik oleh unit porting; mapping awal `App\Support\AiText` bila masih dipakai |

---

## 4. Key `website_config` (74 nama — hanya nama, tanpa value)

Hasil `SELECT name FROM website_config ORDER BY name` → 74 baris, kolom
`id/name(PK)/value`. Tabel ini adalah *single source* konfigurasi situs yang
diakses lewat helper `website_config()`.

### Identitas / landing / meta (bukan secret)

`title`, `short_title`, `logo`, `logo_sm`, `favicon`, `color_theme`,
`meta_tags_author`, `meta_tags_description`, `meta_tags_image`,
`meta_tags_keywords`, `tags_header`, `tags_body`, `footer`, `footer_website`,
`contact_address`, `contact_email`, `contact_phone_number`,
`is_website_under_maintenance`, `monitoring_show`, `hall_of_fame_show`,
`landing_title`, `landing_slogan_text`, `landing_header_img`,
`landing_color_bg`, `landing_about_us`, `landing_faq_question`,
`landing_faq_answer`, `landing_widget_header`, `landing_widget_body`,
`landing_widget_icon`, `landing_total_order`, `landing_total_user`,
`landing_total_service`

### SMTP (secret: `smtp_password` — nama saja)

`smtp_host`, `smtp_port`, `smtp_username`, `smtp_password`, `smtp_auth`,
`smtp_encryption`, `smtp_from`

### Payment & gateway eksternal (secret — nama saja)

`tripay_api_key`, `tripay_merchant_code`, `tripay_private_key`,
`paydisini_api_key`, `flazpay_client_id`, `flazpay_merchant_id`,
`flazpay_client_secret`, `qrisneo`, `qrisdana`, `waysender_api_key`,
`waysender_endpoint`, `waysender_sender`, `cekmutasi_token`,
`borneo_gateway_token`

### Social

`social_media_facebook`, `social_media_instagram`, `social_media_twitter`,
`social_media_whatsapp`, `social_media_youtube`

### Register / captcha / info / KPI

`captcha_is_true`, `recaptcha_site_key`, `recaptcha_secret_key`,
`register_show`, `register_tos`, `register_verif`, `bonus_refferal`,
`limit_order`, `deposit_info`, `deposit_info_type`, `order_info`,
`order_info_type`, `kpi_target_order_monthly`, `kpi_target_profit_monthly`,
`kpi_target_revenue_monthly`

Rekomendasi target: pindahkan secret (`smtp_*` sebagian, `tripay_*`,
`paydisini_api_key`, `flazpay_client_secret`, `recaptcha_secret_key`,
`*_token`, `waysender_api_key`) ke `.env`; sisanya tetap di tabel
`website_config` dan dibaca `WebsiteConfigService`. Mapping ini wajib
diputuskan unit porting config — tabel di atas adalah daftar lengkapnya.

---

## 5. File mati / dikecualikan

| Path | Alasan |
|---|---|
| `flazpedia.com/application/controllers/Api.phpp` | Duplikat mati `Api.php` (ekstensi `.phpp`, tidak ter-route CI) |
| `flazpedia.com/application/controllers/cronjob/Service.phpp` | Mati (`.phpp`); cron layanan aktif adalah `cronjob/Layanan.php::updates` |
| `flazpedia.com/application/controllers/cronjob/Updates.phpp` | Mati (`.phpp`); fungsi yang hidup di `Layanan::updates` |
| `flazpedia.com/application/controllers/Backup.php` | Seluruh class dikomentari; skrip migrasi satu kali dari tabel lama `services`/`service_cat` (tidak ada di `fp_test`) |
| `flazpedia.com/application/views/errorsss/` (13 file) | Duplikat mati dari `views/errors/` aktif |
| `flazpedia.com/application/libraries/phpqrcode/` (termasuk `cache/frame_*.dat`, `tools/merged_*`, `phpqrcode.zip`) | Bundle vendor QR lama; diganti paket Composer |
| `flazpedia.com/application/libraries/cookiejar` | Artefak sesi library eksternal tertinggal |
| Seluruh `index.html` penjaga direktori (`models/`, `libraries/`, `config/`, view folders, dsb.) | Bukan kode aplikasi |

Kandidat duplikat model (**jangan di-port dua-duanya** sebelum diverifikasi
pemakaiannya): `Service_favorites_model` vs `Service_favorit_model`
(tabel `service_favorites` tidak ada di `fp_test`),
`Service_logs_model` vs `Service_log_model` (`service_logs` tidak ada),
`Service_rekomendasi_model` vs `Service_recommended_model`
(`service_rekomendasi` tidak ada), `Log_bank_mutation_model` vs
`Bank_mutation_model` (tabel sama `bank_mutation`).
Model tanpa tabel di `fp_test` yang harus diverifikasi pemakaiannya sebelum
dibuat: `Location_model` (`location`), `Sms_gateway_model` (`sms_gateway`).

---

## 6. Integrasi eksternal yang dibekukan URL-nya (FROZEN)

Prinsip: URL persis sama, nama parameter request persis sama, nama field
respons persis sama. CSRF dikecualikan per route (lihat §7 untuk daftar CI).

### API publik (`Api` controller) — `POST /api/*`

Di CI tidak ada prefix `/api` dari framework REST; URL efektifnya adalah
`api/<method>` karena `translate_uri_dashes`. Parameter request v1 memakai
`key`/`api_key` + `secret_key` (form), v2 memakai `key` saja. Semua:
**alias-frozen**.

`POST /api/profile` · `POST /api/services` · `POST /api/order` ·
`POST /api/status` · `POST /api/cancel` · `POST /api/refill` ·
`POST /api/status_refill` · `POST /api/deposit` · `POST /api/deposit_methods` ·
`POST /api/deposit_status` · `POST /api/regenerate` · `POST /api/v2`

Halaman dokumentasi (boleh dirapikan, redirect bila dipindah):
`GET /api/documentation`, `GET /api/documentationv2`.

### Callback & notif gateway (nama method saja) — FROZEN

- `Callback::tripay`, `Callback::gopay` → `POST /callback/tripay`, `POST /callback/gopay`
  (Tripay memvalidasi header signature HMAC dari `website_config('tripay_private_key')`).
- `Paydisini::callback` → `POST /paydisini/callback`; `Paydisini::paydisini`
  adalah jalur pembuatan transaksi.
- `Notif::*` (semua `POST`, kecuali `listener` yang membaca `$_GET`):
  `gomerchant`, `spay`, `dana`, `ovo`, `gopay`, `blubca`, `jago`, `neo`,
  `seabank`, `paydisini`, `flazpay`, `listener`
  → `POST /notif/<method>` dan `GET|POST /notif/listener`
  (`listener` memverifikasi signature terhadap properti `private_sign` milik
  controller — nama variabel saja, valuenya tidak dicatat).

URL callback didaftarkan di dashboard masing-masing gateway; mengganti path
salah satu endpoint di atas = pembayaran nyangkut. Jangan rapikan
(`/notif/gopay` ≠ `/callback/gopay`).

### Cronjob yang dipanggil scheduler eksternal — FROZEN (HTTP)

`cronjob/order/status` · `cronjob/order/refund` · `cronjob/order/refill` ·
`cronjob/order/status_refill` · `cronjob/deposit/run` ·
`cronjob/layanan/updates` · `cronjob/mutation/mymutasi` ·
`cronjob/mutation/cekmutasi` · `cronjob/dana/check_balance` ·
`cronjob/stats/refresh` · `cronjob/stats/backfill`, termasuk
`mani/status` (polling status order yang fungsinya tumpang tindih dengan
`cronjob/order/status` di controller `Mani`).

Target akhir berupa Artisan command terjadwal (§1d), tetapi URL HTTP di atas
tetap hidup sebagai alias (token/IP-allowlist) sampai scheduler eksternal
dimatikan/dipindah secara sadar.

---

## 7. Risiko khusus

1. **CSRF token di URL GET (mutasi via GET).** View lama menanam hash CSRF ke
   dalam `href`: `views/public/order/history.php` (`order/refill/<id>/<hash>`,
   `order/cancel/<id>/<hash>`, `order/detail/<id>/<hash>`),
   `views/public/order/refill_history.php` (`order/detail/...`), dan
   `views/public/ticket/index.php` (`ticket/reply/<id>/<hash>`). Signature
   controller mengonfirmasi: `Order::refill($i,$csrf)`, `Order::cancel($i,$csrf)`,
   `Order::detail($i,$csrf)`, `Ticket::reply($i,$csrf)`. Efek: token bocor di
   history browser/log/referer, refill/cancel berjalan sebagai GET, dan
   `csrf_regenerate = FALSE` di `config.php` membuat hash berumur panjang.
   Di Laravel: detail tetap GET (tanpa token URL), refill/cancel/reply dibuat
   POST (Inertia `router.post`) — URL lama hanya di-alias selama transisi.
2. **`utf8_encode` di `Api::services`.** `Api.php` (±baris 139–144, dan jalur
   v2 ±1333–1338) menjalankan `utf8_encode()` pada field `price/min/max/
   description/status` padahal DB sudah UTF-8 → double-encoding/mojibake, dan
   fungsi ini deprecated di PHP 8.2+. Di Laravel: buang, pastikan koneksi
   `utf8mb4`, uji regresi nama layanan non-ASCII.
3. **`escape_str` manual di mana-mana.** `Api.php` saja puluhan kali
   (`$this->db->escape_str($this->input->post(...))` untuk `api_key`,
   `secret_key`, `service`, `target`, `quantity`, dst.). Fungsinya hanya
   escape untuk SQL lama — bukan sanitasi output. Laravel menggantinya dengan
   Eloquent/parameter binding; semantik `strip_tags()` pada `target`/
   `comments`/`custom_link` (Api order) harus dipertahankan secara eksplisit
   di layer validasi. Jangan port `escape_str` apa adanya.
4. **Sesi `ci_session` + cookie `smm_login`.** `config.php`: `sess_driver=files`,
   `sess_cookie_name=ci_session`, `cookie_secure=FALSE`,
   `cookie_httponly=FALSE`. Seluruh controller publik memanggil
   `check_cookie(get_cookie('smm_login'))` di `__construct` (helper
   `codew_helper.php`, dibandingkan ke tabel `cookie` via `Cookie_model`;
   `Auth::logout` menghapus cookie + barisnya). Migrasi: sesi CI lama tidak
   bisa dipakai Laravel → pengguna login ulang; cookie `smm_login` harus
   di-invalidate (jangan dipercaya sebagai auth Laravel) dan diganti
   session+remember Laravel.
5. **Hardcoded secret di kode sumber** (nilai tidak dicatat di dokumen ini):
   - `libraries/Lib.php` `encrypt_decrypt` (±baris 532–533): variabel
     `$secret_key`/`$secret_iv` literal — dipakai men-dekripsi data lama.
     Rotasi wajib: simpan di `.env`, dekripsi data lama sekali jalan, re-encrypt.
   - `controllers/Paydisini.php` fungsi `callback` (±baris 93): segmen string
     literal dalam konkatenasi md5 signature (jalur `paydisini()` ±baris 23
     memakai `website_config(...)`). Semua literal kredensial di file itu
     wajib dirotasi dan dipindah ke config.
   - `controllers/Notif.php`: properti `$private_sign` untuk `listener`.
   - `config/database.php` membaca `mainconfig.php` yang berisi kredensial DB
     (hanya dirujuk, tidak disalin).
6. **Daftar CSRF-exclude CI besar tidak otomatis terbawa.** `config.php`
   `csrf_exclude_uris` berisi ±27 URI: seluruh `api/*` publik & `api/v2`,
   `callback/*`, `notif/paydisini`, `notif/flazpay`, `page/fav_service`,
   `page/unfav_service`, `location`, dan endpoint AJAX admin/fetch
   (`admin/service/fetch_data`, `admin/service/nonaktif_massal`,
   `admin/fetch_service_single/add`, `admin/service_category/get_data`,
   `admin/service_category/delete-mass`, `admin/order/get_data`,
   `admin/get_services/ajax_services_*`). `flazpedia-laravel/bootstrap/app.php`
   hari ini baru mengecualikan `/callback/*` — unit porting wajib memetakan
   daftar ini per grup route (API/callback/cronjob/fetcher), kalau tidak
   integrasi frozen akan membalas 419.
7. **Quirks yang harus diputuskan sadar, bukan disalin membabi-buta:**
   method bernama `new` (`Deposit::new`, `request\Deposit::new` — reserved
   keyword, wajib rename); `search_key()` yang rekursinya berhenti pada
   elemen pertama yang tak cocok di sebagian jalur; duplikasi model/tabel
   (§2, §5); `Mani::status` yang menumpang tindih dengan `cronjob/order/status`;
   dan `protect()` (`htmlentities`) yang bertentangan dengan escaping React.
