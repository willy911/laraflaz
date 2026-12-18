<?php

namespace App\Support;

/**
 * Masking username untuk feed publik (marquee "baru saja memesan").
 * Username mentah tidak boleh dikirim ke browser; helper ini menyisakan
 * sebagian kecil karakter awal/akhir dan mengganti sisanya dengan `***`.
 */
final class UsernameMask
{
    public static function mask(?string $username): string
    {
        $value = trim((string) $username);

        if ($value === '') {
            return '';
        }

        $length = mb_strlen($value, 'UTF-8');

        if ($length <= 3) {
            return '***';
        }

        if ($length <= 5) {
            return mb_substr($value, 0, 1, 'UTF-8').'***'.mb_substr($value, -1, 1, 'UTF-8');
        }

        if ($length <= 7) {
            return mb_substr($value, 0, 2, 'UTF-8').'***'.mb_substr($value, -2, 2, 'UTF-8');
        }

        return mb_substr($value, 0, 3, 'UTF-8').'***'.mb_substr($value, -2, 2, 'UTF-8');
    }
}
