# UI Clone Inventory — Aset Tema (`assets-clone`)

Tanggal verifikasi: 2026-12-16

- Sumber (read-only, tidak ditulis): `C:\Users\ThinkPad\Downloads\CI TO LARAVEL\flazpedia.com\assets`
- Tujuan: `flazpedia-laravel/public/flaz/` — direferensikan sebagai `/flaz/admin/...`, `/flaz/new/...`, `/flaz/selfs/...`, `/flaz/landing/...`, `/flaz/template/...`
- Metode salin: PowerShell `Copy-Item` per file dengan struktur direktori dicerminkan. File `.php` dilewati; tidak ada file > 20 MB di folder sumber yang disalin (`admin`, `new`, `selfs`, `landing`); folder `upload` di dalam `admin` tidak ada (0 ditemukan, jadi tidak ada yang perlu di-exclude).

## Ringkasan hasil salinan

| Folder tujuan (`public/flaz/…`) | Sumber (`flazpedia.com/assets/…`) | File di tujuan | Ukuran (bytes) | Ukuran (MiB) | Keterangan |
|---|---|---:|---:|---:|---|
| `admin/` | `admin/` (3.446 file di sumber) | 3.445 | 59.388.181 | 56,637 | 1 file dilewati (lihat "File dilewati") |
| `new/` | `new/` | 291 | 29.698.986 | 28,323 | cermin penuh |
| `selfs/` | `selfs/` | 56 | 10.842.134 | 10,340 | cermin penuh |
| `landing/` | `landing/` (40 file di sumber) | 36 | 1.745.734 | 1,665 | 4 file `.php` dilewati |
| `template/` | *(tidak ada di sumber — dibuat via pemetaan, lihat tabel pemetaan template)* | 10 | 4.850.738 | 4,626 | 5 file JS/CSS terpetakan + 5 font MDI pendamping |
| **Total** | | **3.838** | **106.525.773** | **101,591** | ≈ 106,53 MB (desimal) |

Folder sumber lain tidak disalin sesuai brief (di luar scope): `assets/dz/`, `assets/public/`, `assets/upload/`, `assets/landing.zip`, `assets/index.html`. Fonts/images (woff/ttf/svg/png/webp/woff2/eot/otf/gif/jpg/ico) yang ada di dalam folder yang disalin ikut tercerminkan (cermin folder penuh, bukan salin satu-satu).

## Peta template → aset

| Template CI (sumber) | Prefix aset yang dirujuk | Tujuan di Laravel | Referensi terverifikasi |
|---|---|---|---|
| `application/views/public/vertical.php` | `assets/admin/` (`vertical/`, `plugins/`, `js/`, `images/svg-icon/`, `images/users/`) | `/flaz/admin/…` | 32 referensi — semua ADA |
| `application/views/public/horizontal.php` | `assets/admin/` (`horizontal/`, `plugins/`, `js/`, `images/svg-icon/`, `images/users/`) | `/flaz/admin/…` | 32 referensi — semua ADA |
| `application/views/public/auth_view.php` | `assets/new/` (+ `assets/admin/js/…`) | `/flaz/new/…`, `/flaz/admin/js/…` | 17 referensi — semua ADA |
| `application/views/public/landing.php` | `assets/selfs/…`, `assets/landing/images/…` via `href="assets/…"`, `src="assets/…"`, `url("assets/…")` | `/flaz/selfs/…`, `/flaz/landing/…` | 9 referensi — semua ADA |
| `application/views/admin/main_view.php` | `assets/template/…` | `/flaz/template/…` | 8 referensi — 5 ADA via pemetaan, 3 TIDAK DITEMUKAN (lihat di bawah) |

Total: 98 referensi unik per template terverifikasi ada/tidak di `public/flaz/` → 95 ADA, 3 tidak ditemukan.

## Pemetaan `assets/template/` (folder sumber TIDAK ADA → dibuat)

Bukti folder tidak ada: `Test-Path flazpedia.com\assets\template` = `False`. File berikut dibuat dengan menyalin file sumber setara ke path template (hash SHA-256 sumber = tujuan, terverifikasi sama untuk semua baris):

| Referensi di `main_view.php` | File sumber (`flazpedia.com/assets/…`) | Tujuan (`public/flaz/…`) | Hash sama? |
|---|---|---|---|
| `assets/template/css/app.min.css` | `selfs/app/css/app.min.css` | `template/css/app.min.css` | Ya |
| `assets/template/libs/%40mdi/font/css/materialdesignicons.min.css` (`%40` = `@`) | `admin/icons/material-design/css/materialdesignicons.min.css` | `template/libs/@mdi/font/css/materialdesignicons.min.css` | Ya |
| *(font yang dirujuk CSS MDI: `url("../fonts/materialdesignicons-webfont.*")`)* | `admin/icons/material-design/fonts/materialdesignicons-webfont.{eot,svg,ttf,woff,woff2}` | `template/libs/@mdi/font/fonts/materialdesignicons-webfont.{eot,svg,ttf,woff,woff2}` (5 file) | Ya (semua) |
| `assets/template/libs/jquery/jquery.min.js` | `selfs/app/libs/jquery/jquery.min.js` | `template/libs/jquery/jquery.min.js` | Ya |
| `assets/template/libs/bootstrap/js/bootstrap.bundle.min.js` | `selfs/app/libs/bootstrap/js/bootstrap.bundle.min.js` | `template/libs/bootstrap/js/bootstrap.bundle.min.js` | Ya |
| `assets/template/libs/jquery-slimscroll/jquery.slimscroll.min.js` | `admin/js/jquery.slimscroll.js` (satu-satunya slimscroll di sumber; disalin lalu memakai nama tujuan `.min.js`) | `template/libs/jquery-slimscroll/jquery.slimscroll.min.js` | Ya |

Catatan pilihan sumber jQuery/Bootstrap: diambil dari `selfs/app/libs/…` karena struktur path-nya persis mencerminkan `template/libs/…`; padanan di `admin/js/jquery.min.js` juga ada di sumber dan ikut tercermin di `/flaz/admin/js/jquery.min.js`, tetapi tidak dipakai untuk folder template.

## Referensi yang TIDAK ditemukan (jangan dikarang)

Ketiga referensi ini ada di `main_view.php`, tetapi file sumbernya **tidak ada** — pencarian rekursif `profile.png`, `jquery.core.js`, `jquery.app.js` di seluruh `flazpedia.com/assets/` membuktikan:

| Referensi (`assets/…`) | Diambil dari `main_view.php` baris | Bukti tidak ada di sumber | Tindakan |
|---|---|---|---|
| `assets/template/js/jquery.core.js` | 190 | Folder `assets/template/` tidak ada; pencarian nama file `jquery.core.js` di seluruh `assets/` = 0 hasil | **Tidak dibuat.** Dibiarkan 404 sampai mandor/integrator memutuskan pengganti (mis. menulis JS inti admin baru). |
| `assets/template/js/jquery.app.js` | 191 | Folder `assets/template/` tidak ada. Satu-satunya `jquery.app.js` di sumber adalah `assets/landing/js/jquery.app.js` (tema landing lain) — brief menyatakan file ini tidak ada padanannya dan melarang mengarang/memakai file yang bukan padanannya, jadi **tidak disalin** | **Tidak dibuat.** Dibiarkan 404; lihat catatan di bawah. |
| `assets/template/profile.png` | 50 (`<img src="<?= base_url() ?>assets/template/profile.png">`) | Folder `assets/template/` tidak ada; pencarian `profile.png` di seluruh `assets/` = 0 hasil | **Tidak dibuat.** Dibiarkan 404. Alternatif yang sudah ada di hasil cermin (bukan pengganti resmi untuk path ini): `admin/images/users/profile.svg` → `/flaz/admin/images/users/profile.svg` (dipakai vertical/horizontal). Integrator boleh memetakan ulang `<img>` tersebut ke SVG itu bila diinginkan. |

### Referensi sekunder hilang di dalam CSS yang dipetakan (bukan referensi langsung template)

`template/css/app.min.css` (sumber `selfs/app/css/app.min.css`) memuat `url(../images/…)` untuk `auth-bg.jpg`, `bg-auth.png`, `pattern-bg.jpg`, `profile-bg.jpg`. Di sumber aslinya path itu menunjuk `selfs/app/images/…` yang juga tidak ada, dan pencarian keempat nama file di seluruh `flazpedia.com/assets/` = 0 hasil. Jadi gambar latar itu memang hilang sejak di sumber (bukan hilang akibat pemindahan); di tujuan ia akan ter-resolve ke `/flaz/template/images/…` dan 404. Tidak dibuatkan pengganti.

## File dilewati (dan alasannya)

| File sumber | Alasan dilewati |
|---|---|
| `assets/landing/css/index.php` | Ekstensi `.php` (penjaga direktori CI) — dilarang disalin per brief |
| `assets/landing/fonts/index.php` | Ekstensi `.php` |
| `assets/landing/images/index.php` | Ekstensi `.php` |
| `assets/landing/js/index.php` | Ekstensi `.php` |
| `assets/admin/plugins/slick/config.rb` | Nama file mencurigakan (`config*`) — sesuai larangan menyalin file/config ber-kredensial, file ini **dilewati dan hanya dilaporkan namanya**. Isinya tidak disalin dan tidak dikutip. (Sebagai konteks: ini satu-satunya kandidat bernama `config` di folder yang disalin; `admin/icons/feather/icons/database.svg` adalah ikon SVG biasa bernama "database", bukan file kredensial, dan ikut disalin.) |

Tidak ada file > 20 MB di `admin/new/selfs/landing`, dan tidak ada folder `upload` di dalam `admin`, jadi dua aturan exclude lain tidak memicu pengecualian apa pun.

## Deviasi dari brief

1. **Font MDI pendamping ikut disalin ke folder template** (5 file di `template/libs/@mdi/font/fonts/`). Ini bukan file yang dirujuk langsung `main_view.php`, tetapi dirujuk relatif oleh `materialdesignicons.min.css` (`../fonts/…`); tanpa ini ikon MDI di halaman admin akan 404. Sumbernya persis folder fonts milik CSS tersebut.
2. **`jquery.app.js` versi landing tidak dipakai** sebagai pengganti `template/js/jquery.app.js`. Ada file bernama sama di `assets/landing/js/`, tetapi brief eksplisit menyatakan `js/jquery.app.js` tidak ada padanannya dan melarang mengarang file — jadi dipatuhi (lihat tabel referensi hilang).
3. **Suffix nama slimscroll**: sumber `admin/js/jquery.slimscroll.js` disalin sebagai `template/libs/jquery-slimscroll/jquery.slimscroll.min.js` (nama tujuan sesuai referensi `main_view.php`); isi/ hash identik dengan sumbernya.
4. Selain itu tidak ada deviasi: semua folder lain dicerminkan penuh 1:1.

## Verifikasi yang dijalankan

- Ekstraksi semua URL aset relatif dari kelima template (`base_url('assets/…') ?>…`, `base_url() ?>assets/…`, `href="assets/…"`, `src="assets/…"`, `url("assets/…")`, `%40` dinormalisasi ke `@`) lalu `Test-Path` satu per satu di `public/flaz/`: **98 referensi — 95 OK, 3 hilang** (vertical 32/32 OK, horizontal 32/32 OK, auth_view 17/17 OK, landing 9/9 OK, main_view 5/8 OK + 3 hilang di atas).
- SHA-256 sumber vs tujuan untuk ke-10 file template: semua sama.
- Di tujuan: file `.php` = 0, `admin/plugins/slick/config.rb` tidak ada, folder bernama `upload` = 0.
- Total akhir: **3.838 file, 106.525.773 bytes (101,591 MiB)** di `public/flaz/`.

## Tindak lanjut untuk integrator/mandor

- Peta URL untuk Blade/Laravel: ganti prefiks `assets/` (CI) → `/flaz/` (Laravel), mis. `asset('flaz/admin/vertical/style.css')`, `asset('flaz/new/css/style.css')`, `asset('flaz/selfs/app/css/bootstrap.min.css')`, `asset('flaz/template/css/app.min.css')`.
- Tiga referensi admin hilang (`template/js/jquery.core.js`, `template/js/jquery.app.js`, `template/profile.png`) akan 404 bila template admin diporting apa adanya — perlu keputusan: tulis pengganti baru, petakan ulang ke aset yang ada (`/flaz/admin/images/users/profile.svg`), atau hapus dari layout.
- Empat gambar latar `app.min.css` (`../images/auth-bg.jpg` dst.) juga hilang sejak sumber; hanya berdampak bila kelas CSS terkait dipakai di layout admin hasil porting.
