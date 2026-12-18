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
];
