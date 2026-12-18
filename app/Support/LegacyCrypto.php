<?php

namespace App\Support;

class LegacyCrypto
{
    /**
     * Byte-compatible transliteration of the legacy CI encrypt_decrypt().
     *
     * The legacy secrets live only in the environment
     * (FLAZ_LEGACY_SECRET_KEY / FLAZ_LEGACY_SECRET_IV), never in code.
     */
    public static function encrypt(string $plain): string
    {
        $encryptMethod = 'AES-256-CBC';
        $key = hash('sha256', self::secretKey());
        $iv = substr(hash('sha256', self::secretIv()), 0, 16);

        $output = openssl_encrypt($plain, $encryptMethod, $key, 0, $iv);
        if ($output === false) {
            return '';
        }

        return base64_encode($output);
    }

    public static function decrypt(string $cipher): ?string
    {
        $encryptMethod = 'AES-256-CBC';
        $key = hash('sha256', self::secretKey());
        $iv = substr(hash('sha256', self::secretIv()), 0, 16);

        $output = openssl_decrypt(base64_decode($cipher), $encryptMethod, $key, 0, $iv);

        return $output === false ? null : $output;
    }

    private static function secretKey(): string
    {
        return (string) env('FLAZ_LEGACY_SECRET_KEY', '');
    }

    private static function secretIv(): string
    {
        return (string) env('FLAZ_LEGACY_SECRET_IV', '');
    }
}
