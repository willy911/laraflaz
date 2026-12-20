<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Secret Callback Paydisini
    |--------------------------------------------------------------------------
    |
    | Kosong = fallback ke website_config 'paydisini_api_key' saat runtime
    | (jalur Notif CI lama). Isi dari env khusus endpoint /paydisini/callback
    | yang di CI lama memakai segmen secret terpisah — JANGAN hardcode.
    |
    */

    'paydisini_callback_secret' => env('FLAZ_PAYDISINI_CALLBACK_SECRET', ''),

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
];
