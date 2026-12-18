# Route Map — URL CI3 lama → URL Laravel target

Konvensi:

- **port** — dibangun sebagai route Laravel baru (biasanya RESTful/Inertia).
  URL lama boleh di-redirect permanen (301) atau dipatahkan setelah view lama mati.
- **redirect** — tidak ada handler baru; URL lama diarahkan permanen ke URL Laravel.
- **alias-frozen** — URL lama **tidak berubah**: path, nama parameter, dan
  (untuk API) bentuk respons dipertahankan persis karena dipanggil pihak
  eksternal. Berlaku untuk seluruh `/api/*` publik, `/callback/*`, `/notif/*`,
  dan `/cronjob/*` yang dipanggil scheduler eksternal.
- URL lama ditulis sebagaimana dihasilkan CI3 (`controller/method/param`,
  `translate_uri_dashes = TRUE`, default controller `auth`).
- File route target yang diusulkan: `routes/web.php` (guest+user Inertia),
  `routes/auth.php`, `routes/user.php`, `routes/admin.php`, `routes/api.php`,
  `routes/callback.php`, `routes/ajax.php`
  (mengikuti pola `wuzzuser/routes/*.php`).

---

## Publik — Guest & Auth (`Auth`, `Page`)

| URL lama CI resmi | URL Laravel target | Status usulan |
|---|---|---|
| `/` (default `auth/index`) | `/` (`Guest\HomeController`, Inertia `guest/Home`) | port |
| `/auth` | `/` | redirect |
| `/auth/index` | `/` | redirect |
| `/auth/login` | `/login` | port |
| `/auth/register[/{refferal}]` | `/register[/{refferal}]` | port |
| `/auth/verification/{code}` | `/verification/{code}` | port |
| `/auth/forgot_password` | `/forgot-password` | port |
| `/auth/reset_password/{token}` | `/reset-password/{token}` | port |
| `/auth/pin` | `/user/pin` | port |
| `/auth/logout` | `/logout` (POST) | port |
| `/auth/ip` | — (helper pengecekan IP, tanpa halaman) | port (diserap middleware/service) |
| `/page/not_found` | 404 Inertia (`guest/NotFound`) | port |
| `/page/site[/{i}]` | `/page/{slug}` / halaman statis via `/{slug}` | port |
| `/page/service_description/{i}` | `/services/{service}/description` | port |
| `/page/price_list` | `/price-list` | port |
| `/page/info` | `/info` | port |
| `/page/service_log` | `/service-log` | port |
| `/page/hof[/{period}]` | `/hall-of-fame[/{period}]` | port |
| `/page/monitoring` | `/monitoring` | port |
| `/page/fav_service/{id}` | `POST /services/{service}/favorite` | port |
| `/page/unfav_service/{id}` | `DELETE /services/{service}/favorite` | port |

## Publik — User (`Order`, `Deposit`, `Ticket`, `User`, `Staff`, `Childpanel`)

| URL lama CI resmi | URL Laravel target | Status usulan |
|---|---|---|
| `/order/single` | `/order/single` (`User\OrderController@create` → Inertia `user/order/Single`) | port |
| `/order/massal` | digabung ke `POST /order` (`order_mode=mass`) | port — route/menu `/order/massal` dihapus |
| `/order/refill/{id}/{csrf}` | `POST /orders/{order}/refill` | port — **GET+CSRF-in-URL lama dipensiunkan** (migration-inventory §7.1) |
| `/order/cancel/{id}/{csrf}` | `POST /orders/{order}/cancel` | port — idem |
| `/order/history` | `/orders/history` | port |
| `/order/refill_history` | `/orders/refill-history` | port |
| `/order/detail/{id}/{csrf}` | `/orders/{order}` (GET, tanpa token URL) | port |
| `/order/graph` | `/orders/graph` | port |
| `/deposit/new` | `/deposits/create` (method CI `new` → `store`) | port |
| `/deposit/history` | `/deposits/history` | port |
| `/deposit/invoice/{id}` | `/deposits/{deposit}/invoice` | port |
| `/deposit/status/{id}` | `/deposits/{deposit}/status` | port |
| `/deposit/detail/{id}` | `/deposits/{deposit}` | port |
| `/deposit/confirm/{id}` | `POST /deposits/{deposit}/confirm` | port |
| `/deposit/cancel/{id}` | `POST /deposits/{deposit}/cancel` | port |
| `/deposit/graph` | `/deposits/graph` | port |
| `/ticket` | `/tickets` (`User\TicketController@index`) | port |
| `/ticket/submit` | `POST /tickets` | port |
| `/ticket/reply/{id}/{csrf}` | `GET /tickets/{ticket}` + `POST /tickets/{ticket}/replies` | port — token URL dipensiunkan |
| `/user/mode/{mode}` | `PUT /user/preferences/mode` | port |
| `/user/layout/{layout}` | `PUT /user/preferences/layout` | port |
| `/user/read_popup` | `POST /user/read-popup` | port |
| `/user/log_login` | `/user/logs/login` | port |
| `/user/log_balance_usage` | `/user/logs/balance` | port |
| `/user/setting` | `/user/settings` | port |
| `/staff/add_user` | `/staff/users/create` | port |
| `/staff/balance_transfer` | `POST /staff/balance-transfer` | port |
| `/staff/refferal` | `/staff/referral` | port |
| `/childpanel` | `/childpanel` (`User\ChildPanelController@index`) | port |

## API publik — FROZEN (`Api`) → `routes/api.php`

> Dilarang merapikan path/nama field. Parameter v1: `key`/`api_key` + `secret_key`;
> v2: `key`. Semua POST form, CSRF-exempt, throttle per key.

| URL lama CI resmi | URL Laravel target | Status usulan |
|---|---|---|
| `/api/profile` | `/api/profile` (`Api\ProfileController`) | **alias-frozen** |
| `/api/services` | `/api/services` (`Api\ServiceController`) | **alias-frozen** |
| `/api/order` | `/api/order` (`Api\OrderController@store`) | **alias-frozen** |
| `/api/status` | `/api/status` (`Api\OrderController@status`) | **alias-frozen** |
| `/api/cancel` | `/api/cancel` (`Api\OrderCancelController@store`) | **alias-frozen** |
| `/api/refill` | `/api/refill` (`Api\OrderRefillController@store`) | **alias-frozen** |
| `/api/status_refill` | `/api/status_refill` (`Api\OrderRefillController@status`) | **alias-frozen** |
| `/api/deposit` | `/api/deposit` (`Api\DepositController@store`) | **alias-frozen** |
| `/api/deposit_methods` | `/api/deposit_methods` (`Api\DepositController@methods`) | **alias-frozen** |
| `/api/deposit_status` | `/api/deposit_status` (`Api\DepositController@status`) | **alias-frozen** |
| `/api/regenerate` | `/api/regenerate` (`Api\ApiKeyController@regenerate`) | **alias-frozen** |
| `/api/v2` | `/api/v2` (`Api\V2Controller`, dispatch per `action`) | **alias-frozen** |
| `/api/documentation` | `/api/documentation` (halaman tamu) | port (path dipertahankan) |
| `/api/documentationv2` | `/api/documentationv2` (halaman tamu) | port (path dipertahankan) |

## Callback & notif gateway — FROZEN → `routes/callback.php`

> Didaftarkan di dashboard gateway; path tidak boleh diganti. CSRF-exempt
> per route + verifikasi signature bawaan masing-masing gateway.

| URL lama CI resmi | URL Laravel target | Status usulan |
|---|---|---|
| `/callback/tripay` (`Callback::tripay`) | `/callback/tripay` (`Callback\TripayController`) | **alias-frozen** |
| `/callback/gopay` (`Callback::gopay`) | `/callback/gopay` (`Callback\GopayController`) | **alias-frozen** |
| `/paydisini/paydisini` (`Paydisini::paydisini`) | `/callback/paydisini` (`Callback\PaydisiniController@create`) | port + alias legacy `/paydisini/paydisini` sementara |
| `/paydisini/callback` (`Paydisini::callback`) | `/paydisini/callback` (`Callback\PaydisiniController@callback`) | **alias-frozen** |
| `/notif/gomerchant` | `/notif/gomerchant` (`Callback\NotifController@gomerchant`) | **alias-frozen** |
| `/notif/spay` | `/notif/spay` | **alias-frozen** |
| `/notif/dana` | `/notif/dana` | **alias-frozen** |
| `/notif/ovo` | `/notif/ovo` | **alias-frozen** |
| `/notif/gopay` | `/notif/gopay` | **alias-frozen** |
| `/notif/blubca` | `/notif/blubca` | **alias-frozen** |
| `/notif/jago` | `/notif/jago` | **alias-frozen** |
| `/notif/neo` | `/notif/neo` | **alias-frozen** |
| `/notif/seabank` | `/notif/seabank` | **alias-frozen** |
| `/notif/paydisini` | `/notif/paydisini` | **alias-frozen** |
| `/notif/flazpay` | `/notif/flazpay` | **alias-frozen** |
| `/notif/listener` (`Notif::listener`, baca `$_GET`) | `/notif/listener` (GET+POST diterima) | **alias-frozen** |
| `/mani/status` (`Mani::status`, polling status order) | command terjadwal (utama) + `/mani/status` (alias bertoken sementara) | **alias-frozen** (sementara) |

## Admin (`admin/*`, 45 controller diringkas per grup) → `routes/admin.php`

> Prefix `admin/`, middleware admin, Inertia `Pages/admin/*`. Pola
> `index/form/delete` lama dipetakan RESTful (`index/create/store/edit/
> update/destroy`); URL `form/{id}` & `delete/{id}` lama di-redirect ke
> padanannya. Kecuali dinyatakan lain, seluruh baris di grup ini berstatus
> **port** (URL lama → redirect permanen setelah halaman React admin live).

| URL lama CI resmi (grup controller) | URL Laravel target | Status usulan |
|---|---|---|
| `/admin/access` (+`form`,`delete`) | `/admin/access` (`Admin\AccessController`) | port |
| `/admin/admin` (+`form`,`delete`) | `/admin/admins` (`Admin\AdminUserController`) | port |
| `/admin/api` (+`form`,`delete`,`detail`,`get_profile`,`status`) | `/admin/api-providers` (+`/{provider}/profile`, `/{provider}/status`) | port |
| `/admin/apis` (+`index`,`form`) | `/admin/api-providers` (digabung; cek duplikasi) | redirect |
| `/admin/api_cancel` (+`form`,`delete`) | `/admin/api-cancels` | port |
| `/admin/api_order` (+`form`,`delete`) | `/admin/api-orders` | port |
| `/admin/api_profile` (+`form`,`delete`) | `/admin/api-profiles` | port |
| `/admin/api_refill` (+`form`,`delete`) | `/admin/api-refills` | port |
| `/admin/api_refill_status` (+`form`,`delete`) | `/admin/api-refill-statuses` | port |
| `/admin/api_service` (+`form`,`delete`) | `/admin/api-services` | port |
| `/admin/api_status` (+`form`,`delete`) | `/admin/api-statuses` | port |
| `/admin/auth` (+`setting`,`logout`) | `/admin/login`, `/admin/settings` | port |
| `/admin/auto_desc` (+`form`,`delete`) | `/admin/auto-descriptions` | port |
| `/admin/bank_account` (+`borneo_gateway`,`cek_mutasi`,`ovo`) | `/admin/bank-accounts` (+`/borneo-gateway`, `/cek-mutasi`, `/ovo`) | port |
| `/admin/banner` (+`form`,`delete`) | `/admin/banners` | port |
| `/admin/childpanel` (+`detail`,`status`) | `/admin/childpanels` | port |
| `/admin/custom_price` (+`form`,`delete`) | `/admin/custom-prices` | port |
| `/admin/deposit` (+`report`,`direct`,`delete`,`confirm`,`detail`,`status`,`filter`) | `/admin/deposits` (+`/report`, `/direct`, `/filter`) | port |
| `/admin/deposit_method` (+`form`,`delete`,`detail`,`status`) | `/admin/deposit-methods` | port |
| `/admin/fetch_service_cat_on_cat` (+`list_category`,`api`) | `POST /admin/fetch-services/by-category` (AJAX) | port |
| `/admin/fetch_service_massal` (+`api`) | `POST /admin/fetch-services/massal` (AJAX) | port |
| `/admin/fetch_service_massal_by_category` (+`list_category`,`api`) | `POST /admin/fetch-services/massal-by-category` (AJAX) | port |
| `/admin/fetch_service_single` (+`list_category`,`api`,`service`,`add`) | `POST /admin/fetch-services/single` (AJAX) | port |
| `/admin/get_services` (+`ajax_services_update`,`ajax_services_add`,`ajax_services_last`,`ajax_services_addNow`) | `POST /admin/fetch-services/*` (AJAX); `ajax_services_last` → `GET /admin/fetch-services/last` | port |
| `/admin/info` (+`form`,`delete`) | `/admin/infos` | port |
| `/admin/location_user` (+`index`) | `/admin/location-users` (setelah verifikasi tabel `location`) | port (bersyarat) |
| `/admin/log_balance_usage` | `/admin/logs/balance-usage` | port |
| `/admin/log_bank_mutation` | `/admin/logs/bank-mutations` | port |
| `/admin/log_login_admin` | `/admin/logs/login-admin` | port |
| `/admin/log_login_user` | `/admin/logs/login-user` | port |
| `/admin/log_register_user` | `/admin/logs/register-user` | port |
| `/admin/log_sms` | `/admin/logs/sms` | port |
| `/admin/order` (+`report`,`form`,`delete`,`detail`,`status`,`mass_edit`,`bulk_update`,`refill`,`force_refill`,`force_cancel`,`filter`) | `/admin/orders` (+`/report`, `/bulk-update`, `/{order}/refill`, `/{order}/force-refill`, `/{order}/force-cancel`) | port |
| `/admin/page` (+`form`,`delete`) | `/admin/pages` | port |
| `/admin/refferal` | `/admin/referrals` | port |
| `/admin/refill` (+`delete`,`order`,`detail`,`status`,`filter`) | `/admin/refills` (+`/filter`) | port |
| `/admin/replace_keyword` (+`form`,`delete`) | `/admin/replace-keywords` | port |
| `/admin/request/user` | `/admin/requests/users` (verifikasi fungsi oleh unit porting) | port (bersyarat) |
| `/admin/service` (+`form`,`delete`,`detail`,`status`,`update_service_by_api`,`service_off_by_api`,`filter`,`nonactive_all_data`,`active_all_data`,`delete_mass`,`nonaktif_massal`,`insight`) | `/admin/services` (+`/insight`, `POST /admin/services/bulk-status`, `/{service}/sync`, `/{service}/deactivate`) | port |
| `/admin/service_category` (+`get_data`,`form`,`delete`,`empty`,`delete_mass`) | `/admin/service-categories` (`get_data` → `GET /admin/service-categories/data`) | port |
| `/admin/service_recommended` (+`service_list`,`form`,`delete`) | `/admin/service-recommended` (+`/services`) | port |
| `/admin/sms_gateway` (+`form`,`delete`) | `/admin/sms-gateways` (setelah verifikasi tabel `sms_gateway`) | port (bersyarat) |
| `/admin/ticket` (+`delete`,`status`,`filter`,`submit`,`reply`) | `/admin/tickets` (+`/{ticket}/reply`, `/filter`) | port |
| `/admin/user` (+`hof`,`form`,`delete`,`detail`,`status`,`verif`,`generate_api_key`) | `/admin/users` (+`/hall-of-fame`, `/{user}/verify`, `/{user}/generate-api-key`) | port |
| `/admin/website_config` (+`profile`,`landing_page`,`social_media_contact`,`information_page`,`smtp`,`tags`,`register`,`recaptcha`,`tripay`,`paydisini`,`waysender`,`others`,`qrisneo`) | `/admin/website-config` (tab per method lama; path tab dipertahankan) | port |

## Request / AJAX (`request/*`, 8 controller) → `routes/ajax.php`

> Dipanggil JavaScript view lama. Path `request/...` dipertahankan sebagai
> alias selama transisi (view lama masih hidup berdampingan), target bersihnya
> prefix `/ajax/...`. Respons JSON tidak berubah bentuk selama transisi.

| URL lama CI resmi | URL Laravel target | Status usulan |
|---|---|---|
| `/request/auth/login` | `/ajax/auth/login` | alias-frozen (sementara) → port |
| `/request/auth/pin` | `/ajax/auth/pin` | alias-frozen (sementara) → port |
| `/request/auth/register` | `/ajax/auth/register` | alias-frozen (sementara) → port |
| `/request/auth/forgot_password` | `/ajax/auth/forgot-password` | alias-frozen (sementara) → port |
| `/request/auth/reset_password` | `/ajax/auth/reset-password` | alias-frozen (sementara) → port |
| `/request/category/list` | `/ajax/categories` | alias-frozen (sementara) → port |
| `/request/deposit/new` | `/ajax/deposits` (POST) | alias-frozen (sementara) → port |
| `/request/methode_deposit/list` | `/ajax/deposit-methods` | alias-frozen (sementara) → port |
| `/request/methode_deposit/detail` | `/ajax/deposit-methods/{method}` | alias-frozen (sementara) → port |
| `/request/methode_deposit/get_balance` | `/ajax/deposit-methods/{method}/balance` | alias-frozen (sementara) → port |
| `/request/order/single` | `/ajax/orders/single` | alias-frozen (sementara) → port |
| `/request/order/massal` | `/ajax/orders/massal` | alias-frozen (sementara) → port |
| `/request/service/search` | `/ajax/services/search` | alias-frozen (sementara) → port |
| `/request/service/price_list` | `/ajax/services/price-list` | alias-frozen (sementara) → port |
| `/request/service/service_description` | `/ajax/services/{service}/description` | alias-frozen (sementara) → port |
| `/request/service/list` | `/ajax/services` | alias-frozen (sementara) → port |
| `/request/service/detail` | `/ajax/services/{service}` | alias-frozen (sementara) → port |
| `/request/service/price` | `/ajax/services/{service}/price` | alias-frozen (sementara) → port |
| `/request/staff/add_user` | `/ajax/staff/users` | alias-frozen (sementara) → port |
| `/request/staff/balance_transfer` | `/ajax/staff/balance-transfer` | alias-frozen (sementara) → port |
| `/request/ticket/new` | `/ajax/tickets` (POST) | alias-frozen (sementara) → port |
| `/request/ticket/reply` | `/ajax/tickets/{ticket}/replies` | alias-frozen (sementara) → port |

## Cronjob (`cronjob/*`, 6 controller aktif) — FROZEN → `routes/console.php`

> Target akhir: Artisan command terjadwal. URL HTTP lama tetap dilayani
> sebagai alias (token/IP-allowlist) sampai scheduler eksternal dipindah.
> File `.phpp` (`cronjob/Service.phpp`, `cronjob/Updates.phpp`) tidak ter-route
> dan tidak dipetakan (migration-inventory §5).

| URL lama CI resmi | URL Laravel target | Status usulan |
|---|---|---|
| `/cronjob/dana/check_balance` | `dana:check-balance` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/deposit/run` | `deposit:run` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/layanan/updates` | `services:sync` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/mutation/mymutasi` | `mutations:sync` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/mutation/cekmutasi` | `mutations:check` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/order/status` | `orders:sync-status` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/order/refund` | `orders:refund` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/order/refill` | `orders:run-refills` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/order/status_refill` | `refills:sync-status` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/stats/refresh` | `stats:refresh` (command) + alias HTTP | **alias-frozen** |
| `/cronjob/stats/backfill` | `stats:backfill` (command) + alias HTTP | **alias-frozen** |

## Yang sengaja tidak dipetakan

| URL lama CI resmi | URL Laravel target | Status usulan |
|---|---|---|
| `/backup/*` (`Backup.php`, seluruhnya terkomentari) | — | tidak di-port (migration-inventory §5) |
| Cron `.phpp` (`/cronjob/service/*`, `/cronjob/updates/*` dari file `.phpp`) | — | tidak di-port (tidak pernah ter-route) |
