<?php

namespace App\Support;

use RuntimeException;

/**
 * Enkripsi terautentikasi (AES-256-CBC + HMAC-SHA256) untuk secret_key API legacy.
 *
 * Format ciphertext: "v2:" . base64(iv . ciphertext . mac)
 * - IV 16 byte acak per enkripsi (ciphertext tidak deterministik).
 * - MAC HMAC-SHA256 atas "v2:" . iv . ciphertext dengan kunci MAC turunan.
 * - Secret dibaca dari config('flazpedia.legacy_secret_key'/'legacy_secret_iv'),
 *   bukan dari environment langsung. Kedua nilai wajib string minimal 32 byte; bila tidak
 *   valid, encrypt() melempar RuntimeException dan decrypt() mengembalikan null
 *   (fail-closed, tidak pernah memakai key kosong).
 * - Format lama (IV tetap, tanpa MAC) sengaja tidak didukung.
 */
class LegacyCrypto
{
    private const PREFIX = 'v2:';

    private const CIPHER = 'AES-256-CBC';

    private const MIN_SECRET_BYTES = 32;

    private const IV_LENGTH = 16;

    private const MAC_LENGTH = 32;

    public static function encrypt(string $plain): string
    {
        [$key, $macKey] = self::keyMaterial();

        $iv = random_bytes(self::IV_LENGTH);
        $ciphertext = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new RuntimeException('LegacyCrypto gagal mengenkripsi data.');
        }

        $mac = hash_hmac('sha256', self::PREFIX.$iv.$ciphertext, $macKey, true);

        return self::PREFIX.base64_encode($iv.$ciphertext.$mac);
    }

    public static function decrypt(string $cipher): ?string
    {
        $keyMaterial = self::keyMaterialOrNull();
        if ($keyMaterial === null) {
            return null;
        }
        [$key, $macKey] = $keyMaterial;

        if (! str_starts_with($cipher, self::PREFIX)) {
            return null;
        }

        $raw = base64_decode(substr($cipher, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= self::IV_LENGTH + self::MAC_LENGTH) {
            return null;
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $mac = substr($raw, -self::MAC_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH, -self::MAC_LENGTH);

        $expectedMac = hash_hmac('sha256', self::PREFIX.$iv.$ciphertext, $macKey, true);
        if (! hash_equals($expectedMac, $mac)) {
            return null;
        }

        $plain = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);

        return $plain === false ? null : $plain;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function keyMaterial(): array
    {
        $keyMaterial = self::keyMaterialOrNull();
        if ($keyMaterial === null) {
            throw new RuntimeException('Secret LegacyCrypto belum dikonfigurasi dengan benar (wajib >= 32 byte).');
        }

        return $keyMaterial;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function keyMaterialOrNull(): ?array
    {
        $secretKey = config('flazpedia.legacy_secret_key');
        $secretIv = config('flazpedia.legacy_secret_iv');

        if (! is_string($secretKey) || ! is_string($secretIv)
            || strlen($secretKey) < self::MIN_SECRET_BYTES
            || strlen($secretIv) < self::MIN_SECRET_BYTES) {
            return null;
        }

        return [
            hash('sha256', $secretKey.'|enc|'.$secretIv, true),
            hash('sha256', $secretKey.'|mac|'.$secretIv, true),
        ];
    }
}
