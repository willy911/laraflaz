<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Aktifkan Route Callback GoPay
    |--------------------------------------------------------------------------
    |
    | Default false: route POST /callback/gopay tidak didaftarkan sama sekali
    | (404) karena server.js tidak ada di repo dan tidak ada deposit dengan
    | payment_gateway 'gopay'. Secret callback TIDAK dibaca dari env/config,
    | melainkan dari tabel website_config key 'gopay_callback_secret' (bisa
    | dikelola di halaman admin Website Config); kosong/tidak ada = fail-closed.
    |
    */

    'gopay_callback_enabled' => env('FLAZ_GOPAY_CALLBACK_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Allowlist Host Outbound (Provider/CDN)
    |--------------------------------------------------------------------------
    |
    | Daftar host (comma-separated di env) yang diizinkan sebagai tujuan
    | request outbound endpoint provider/CDN yang dapat dikonfigurasi admin.
    | Kosong = hanya validasi URL publik (tanpa pembatasan host tambahan).
    | Wildcard (* / **) tidak diizinkan; host harus exact atau subdomain.
    | Key ini tidak membaca secret apa pun.
    |
    */

    'outbound_allowed_hosts' => array_values(array_filter(
        array_map(
            static fn (string $host): string => trim($host),
            explode(',', (string) env('FLAZ_OUTBOUND_ALLOWED_HOSTS', ''))
        ),
        static fn (string $host): bool => $host !== ''
    )),

    /*
    |--------------------------------------------------------------------------
    | Bulk Scrape Deskripsi Layanan Provider
    |--------------------------------------------------------------------------
    |
    | Map JSON object keyed api_id provider (string/int), host end_point
    | (lowercase), atau end_point penuh. Field per entry:
    | - enabled (bool/string, default true)
    | - url (opsional; default `{scheme}://{host}[:port]/services` dari end_point)
    | - mode ('json' | 'html'; kosong => json bila data_key terisi, else html)
    | - data_key (nama variabel window.{data_key} = [...])
    | - id_field, description_field (mode json; default 'id'/'description')
    | - description_pattern, id_pattern (mode html; token {id}/{desc}/{*})
    |
    | Baris website_config name 'provider_description_scrape' berisi JSON
    | object map dengan format sama dan MENIMPA key di config file ini.
    | Contoh:
    | 'provider_description_scrape' => [
    |     '987654' => [
    |         'enabled' => true,
    |         'url' => 'https://provider.example/services',
    |         'mode' => 'json',
    |         'data_key' => 'SERVICES_DATA',
    |     ],
    | ],
    |
    */

    'provider_description_scrape' => [],

    /*
    |--------------------------------------------------------------------------
    | Secret LegacyCrypto (API v1)
    |--------------------------------------------------------------------------
    |
    | Wajib string acak minimal 32 byte untuk masing-masing nilai. Secret hanya
    | boleh berada di environment (jangan ditulis di kode maupun di-commit).
    | Nilai kosong/pendek = fail-closed: encrypt() melempar RuntimeException
    | dan decrypt() mengembalikan null.
    |
    */

    'legacy_secret_key' => env('FLAZ_LEGACY_SECRET_KEY'),

    'legacy_secret_iv' => env('FLAZ_LEGACY_SECRET_IV'),
];
