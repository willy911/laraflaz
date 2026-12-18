# Status Migrasi Flazpedia: CodeIgniter 3 → Laravel 12 + Inertia/React

Terakhir diperbarui: 2026-12-16 (setelah batch 10).

Proyek baru: `flazpedia-laravel/` (folder sumber `flazpedia.com/` dan `wuzzuser/` tidak diubah).
Basis data produksi tidak pernah ditulis: semua test tulis berjalan di `fp_test_dev`
(clone `fp_test`) dengan guard `DB_DATABASE=fp_test_dev`.

## Ringkasan verifikasi terakhir

- Route terdaftar: **308**
- Test suite penuh di `fp_test_dev`: **141 passed, 4 skipped** (skip = guard database
  pada test tulis bila dijalankan tanpa `DB_DATABASE=fp_test_dev`)
- `npm run build`: hijau; seluruh komponen Inertia (89+ nama render) memiliki file JSX/JS-nya
- Smoke HTTP: halaman publik 200, area terproteksi redirect ke `/login` (user) dan
  `/admin/login` (admin), API legacy + callback + notif sesuai kontrak lama
- Kebersihan data: tidak ada sisa user/admin test `zz_*` di `fp_test_dev`
  (satu-satunya `zzura` adalah user legacy asli 2024); hitungan `fp_test` tidak berubah

## Yang sudah diporting

### Fondasi
- Skeleton Laravel 12 + Inertia React + Vite + Tailwind, layout Guest/User/Admin, branding Flazpedia
- 43 model Eloquent dipetakan 1:1 ke tabel legacy (singular, nama kolom/status dipertahankan)
- Guard `web` (tabel `user`) dan `admin` (tabel `admin`); password legacy `password_verify` kompatibel
- `LegacyCrypto` byte-compatible dengan `Lib::encrypt_decrypt()` CI → `secret_key` lama tetap valid

### Publik & akun user
- Landing dari `website_config` + statistik DB, katalog `/services` + detail + deskripsi kaya konten
- Dashboard user `/dashboard` (paritas CI `Auth::index` cabang login: alert penting, rekomendasi,
  terlaris bulan ini, carousel promosi banner, saldo, total pesanan, berita); `/` untuk user yang
  sudah login redirect ke `/dashboard`, tamu tetap melihat landing
- Price list (`/price-list`, alias `/page/price-list`), halaman statis `/page/{slug}`, info (login),
  hall of fame, monitoring, log layanan, favorit layanan
- Auth user/admin, register referral `/register/{username}`, forgot/reset password
  (anti-enumeration sama seperti CI; email dikirim via SMTP runtime dari `website_config`)
- Order single/massal, riwayat order + detail, riwayat refill, grafik order/deposit (JSON)
- Deposit buat/invoice/riwayat/detail, deposit manual (polling status + confirm bermutasi lokal),
  cancel deposit; pembuatan transaksi Paydisini terpisah (`POST /paydisini/create`)
- Tiket user (buat/balas), profil & preferensi (mode/layout/read-popup, log login & saldo),
  staff/sub-akun + transfer saldo + referral, childpanel (order DB + status admin owner-only)

### API eksternal (kontrak dibekukan)
- Legacy v1: `/api/profile|services|status|order|cancel|refill|status_refill|deposit|deposit_methods|deposit_status`
- `/api/v2` (key + action), `/api/regenerate`, dokumentasi `/api/documentation[/v2]` (Inertia)
- **REST API v1** (`/api/v1/...`, pelengkap non-breaking): auth `Bearer`/`X-Api-Key` dari
  `user.api_key`; resource profile, services (index/show), orders (index/store/show/cancel/refill),
  deposits (index/store/show); envelope `{"data":...}` (+`meta` di list), 201 untuk create,
  401/404/422 terstandar. Shared props Inertia juga disejajarkan bentuknya dengan `wuzzuser`
  (`configs`, `cdnURL`, `theme`, `locales`, `websiteNews`, `websiteSitemaps`, `summary`,
  `unreadTicketsCount[/Admin]`, flash top-level) secara aditif — key lama (`websiteConfig`,
  `info_popup`, `unread_ticket`, `more_pages`) tetap dipertahankan.
- Callback gateway `/callback/tripay|gopay`, `/paydisini/callback`, `/notif/paydisini|flazpay`
- Notif mutasi bank/e-money (`/notif/gomerchant|spay|dana|ovo|gopay|blubca|jago|neo|seabank|listener`)
- Polling `/mani/status`
- AJAX legacy `/request/*` (auth, kategori, layanan, metode deposit, deposit, order, staff, tiket)
  dengan bentuk JSON CI `{result,msg,...}`; CSRF tetap berlaku dari grup web

### Admin
- Dashboard (metrik & target mengikuti definisi CI)
- CRUD: user (+verif/status/generate api key), admin, service, kategori, deposit method,
  banner, page, info, auto-desc, replace-keyword, service-recommended, custom price, bank account
- Order (status, force refill/cancel manual), deposit (confirm via completion service), tiket (reply/status)
- Provider upstream `api` + 7 tabel pemetaan (`api_cancel` … `api_status`, `api_request_param`)
- Log: balance usage, login admin/user, register, SMS (dimasking), mutasi bank; refill list; referral; request user
- Website config dengan masking secret; aksi bank (borneo/cek mutasi/gopay/ovo/bca) berjalan normal

### Cron
- 10 perintah terjadwal `flaz:cron-*` (deposit run, sync service/status/refill, refund, statistik, dll.)

## Disengaja dibatasi / ditunda (perlu keputusan/env server)

1. **Panggilan HTTP eksternal aktif normal** — gate `FLAZ_PROVIDER_CALLS` / `FLAZ_PAYMENT_CALLS`
   sudah dihapus; provider & gateway selalu dipanggil (perilaku CI), termasuk pada cron, order,
   deposit, dan aksi bank.
2. **Captcha** pada endpoint AJAX auth legacy tidak ditegakkan (verifikasi captcha butuh HTTP eksternal).
3. **Provisioning childpanel eksternal** (domain) tidak diporting — hanya order DB + aktivasi status.
4. **Modul stub** `Access`, `SmsGateway`, `LocationUser`: tabelnya tidak ada di skema legacy
   (terverifikasi `SHOW TABLES`) sehingga controller me-redirect + flash “Modul belum tersedia”,
   bukan mengarang skema.
5. **Email konfirmasi register** ala CI tidak dikirim; user baru langsung bisa login (sama seperti porting awal).
6. Pengecekan `is_ajax_request` CI pada `/request/*` tidak ditegakkan (kontrak JSON + CSRF dipertahankan);
   helper internal CI `json_search_key` bukan endpoint sehingga tidak dibuatkan route.
7. Secret Paydisini lama yang ter-hardcode di CI **tidak** disalin; gunakan `FLAZ_PAYDISINI_CALLBACK_SECRET`
   (dan putar secret lama di panel gateway).

## UI/UX: clone persis `flazpedia.com` (2026-12-16)

Seluruh tampilan ditulis ulang mengikuti template CI asli dengan aset yang disalin dari
`flazpedia.com/assets` ke `public/flaz/` (3.838 file; inventaris & referensi hilang di
`docs/ui-clone-inventory.md`). Pengiriman CSS-nya kini ala `wuzzuser`: tema di-bundle Vite
per area (`resources/css/theme-*.css` dari salinan `resources/css/theme/**`, `url()` font/gambar
di-rewrite absolut ke `/flaz/...`) dan dimuat di `<head>` lewat `@vite` kondisional per path,
dengan font eksternal (Work Sans, Poppins) sebagai `<link>` server-side. `<link>` tema di
komponen React dipertahankan sebagai fallback navigasi client-side antar-area.

- Landing guest ← `public/landing.php` (tema `assets/selfs` + `landing.css` + flickity)
- Shell aplikasi user & halaman publik ← `public/new.php` (tema `assets/selfs`, sidebar metismenu,
  popup info, badge tiket; menu lebih_pages untuk sitemap)
- Halaman auth ← `public/auth_view.php` + `public/auth/*.php` (tema `assets/new`)
- Panel admin ← `admin/main_tes.php` (tema `assets/admin/vertical`); seluruh halaman admin mengikuti
  view CI pasangannya (`admin/<modul>/*`)
- Halaman order/deposit/tiket/staff/profil/childpanel mengikuti view CI `public/order|deposit|ticket|user|staff|childpanel/*`

Catatan jujur: folder `assets/template` yang dirujuk `admin/main_view.php` lama tidak ada di
sumber CI (tema admin aktif memakai `main_tes.php`), jadi tidak ada yang perlu dipetakan dari sana.
Beberapa perilaku JS tema lama (jQuery/metismenu/slimscroll) tidak dimuat ulang — dropdown,
collapse, dan carousel digerakkan state React dengan markup & kelas yang sama. Captcha reCAPTCHA
CI tidak diporting (layanan eksternal; endpoint AJAX auth tetap tanpa captcha). Konten berita/info
tetap ditampilkan sebagai teks aman, bukan HTML mentah.



## Cara menjalankan lokal

```powershell
cd flazpedia-laravel
php artisan serve --port=8002     # .env menunjuk fp_test (baca saja untuk browse)
npm run build                     # sebelum serve bila aset belum dibangun
$env:DB_DATABASE='fp_test_dev'   # wajib untuk test tulis destruktif
php artisan test
```

## Pembaruan UI terakhir
- Menu API admin kini hanya berisi **Provider** (menu Khusus API V2 / Request * dihapus dari sidebar; route lama tetap).
- Dokumentasi API punya dua tab tingkat atas: **API Standar** (/api/documentation) dan **API V2** (/api/documentationv2).
- Semua aksi **Detail** di daftar admin (provider, pengguna, layanan, order, deposit, refill, tiket, child panel) dan riwayat user (order, deposit, refill) membuka **modal**; halaman detail lama tetap bisa diakses langsung. Endpoint show mengembalikan JSON bila request meminta JSON (Accept: application/json).
- Toast global (sonner), Switch status, dan 13 seksi Konfigurasi Website mengikuti pola wuzzuser; diverifikasi lewat build, 187 test lulus, dan pengecekan browser headless.


## Pembaruan terakhir (2026-12-18)
- Provider fetch: 6 halaman admin + endpoint JSON di `/admin/fetch-service/*`; menu API sidebar berisi Provider dan enam submenu fetch.
- Hall of Fame: `/hall-of-fame` dan `/monitoring` 404 saat fitur nonaktif; `/admin/hall-of-fame` (alias `/admin/user/hof`) khusus owner dengan rentang tanggal.
- Aksi massal: checkbox + toolbar copy ID / copy API service ID / nonaktifkan / hapus di `/admin/service`; checkbox + hapus massal di replace-keyword, auto-desc, service-recommended, service-category.
- Harga khusus: diskon persen dihitung schema-safe (`price = -(discount+1)`, profit tersimpan) dengan harga akhir `(api + profit) - diskon`; kalkulator bersama dipakai order/AJAX/legacy.
- Website config: `order_info`, `deposit_info`, `register_tos` memakai TinyMCE (CDN jsDelivr + fallback textarea); `/register` menampilkan Ketentuan Layanan dari `register_tos`; `/order` menampilkan kartu informasi sesuai `order_info_type`.
- Live search URL-preserving + overlay tabel diterapkan di 44 halaman admin/member (`useLiveFilterForm`), termasuk `/price-list`; tidak ada lagi `<form method="get">` di halaman React.
- `/user/settings` tidak lagi menampilkan kartu Tampilan.
- Verifikasi: full test suite `DB_DATABASE=fp_test_dev` lulus (232 passed, 4 skipped); production build sukses; smoke test route fetch/bulk/hall-of-fame lulus; headless check `/price-list` (URL tetap, request `?rows=20&search=premium`, overlay muncul), bulk service/kategori, fetch by ID, hall of fame admin, TinyMCE 2 editor (CDN termuat), register TOS, order info, settings, gate 404/200.
- Catatan: jalankan hard refresh (Ctrl+Shift+R) setelah build.
