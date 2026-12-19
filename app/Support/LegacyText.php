<?php

namespace App\Support;

/**
 * Perbaikan teks legacy saat dibaca (read-time), tanpa menulis ke database.
 *
 * Sebagian nama kategori di DB lama tersimpan sebagai mojibake: UTF-8 yang
 * terlanjur dibaca sebagai Latin-1/Windows-1252 lalu di-encode ulang.
 * Contoh: "á´ºá´±áµ‚" seharusnya "ᴺᴱᵂ", "ðŸ”¥" seharusnya "🔥".
 */
class LegacyText
{
    /**
     * Karakter Windows-1252 (0x80-0x9F) di luar rentang Latin-1 U+0080..U+00FF.
     *
     * @var array<string, int>
     */
    private const CP1252_MAP = [
        '€' => 0x80,
        '‚' => 0x82,
        'ƒ' => 0x83,
        '„' => 0x84,
        '…' => 0x85,
        '†' => 0x86,
        '‡' => 0x87,
        'ˆ' => 0x88,
        '‰' => 0x89,
        'Š' => 0x8A,
        '‹' => 0x8B,
        'Œ' => 0x8C,
        'Ž' => 0x8E,
        '‘' => 0x91,
        '’' => 0x92,
        '“' => 0x93,
        '”' => 0x94,
        '•' => 0x95,
        '–' => 0x96,
        '—' => 0x97,
        '˜' => 0x98,
        '™' => 0x99,
        'š' => 0x9A,
        '›' => 0x9B,
        'œ' => 0x9C,
        'ž' => 0x9E,
        'Ÿ' => 0x9F,
    ];

    /**
     * Pulihkan mojibake UTF-8 <-> Latin-1/Windows-1252.
     *
     * Hanya run karakter yang dapat dipetakan balik ke byte Latin-1/cp1252
     * lalu membentuk sequence UTF-8 valid dengan jumlah karakter lebih sedikit
     * yang diubah; teks normal dan karakter asli lain dibiarkan apa adanya.
     */
    public static function repairMojibake(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        // Fast-path: teks ASCII murni tidak mungkin mengandung mojibake.
        if (preg_match('/[^\x00-\x7F]/', $value) !== 1) {
            return $value;
        }

        $result = '';
        $chars = '';
        $bytes = '';

        $flush = static function () use (&$result, &$chars, &$bytes): void {
            if ($chars === '') {
                return;
            }

            $charCount = mb_strlen($chars, 'UTF-8');

            if ($charCount > 1
                && mb_check_encoding($bytes, 'UTF-8')
                && mb_strlen($bytes, 'UTF-8') < $charCount) {
                $result .= $bytes;
            } else {
                $result .= $chars;
            }

            $chars = '';
            $bytes = '';
        };

        foreach (mb_str_split($value, 1, 'UTF-8') as $char) {
            $codePoint = mb_ord($char, 'UTF-8');

            if ($codePoint >= 0x80 && $codePoint <= 0xFF) {
                $byte = chr($codePoint);
            } elseif (isset(self::CP1252_MAP[$char])) {
                $byte = chr(self::CP1252_MAP[$char]);
            } else {
                $flush();
                $result .= $char;

                continue;
            }

            $chars .= $char;
            $bytes .= $byte;
        }

        $flush();

        return $result;
    }

    /**
     * Perbaikan untuk teks nama legacy: mojibake + entitas HTML (mis. &amp;),
     * lalu normalkan huruf Latin aneh hasil mojibake (İ -> I, ı -> i).
     */
    public static function repairName(?string $value): ?string
    {
        $value = self::repairMojibake($value);

        if ($value === null || $value === '') {
            return $value;
        }

        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Mojibake "Ä°" pulih menjadi U+0130 (İ) / U+0131 (ı) yang tidak
        // diinginkan pada nama layanan (mis. "POÄ°NTS" -> "POINTS").
        return str_replace(["\u{0130}", "\u{0131}"], ['I', 'i'], $value);
    }

    /**
     * Buang code point di luar BMP (> U+FFFF, mis. emoji 4-byte) agar aman
     * ditulis ke kolom legacy charset utf8/utf8mb3. Bila $maxLength diisi,
     * hasil dipotong per karakter tanpa memecah multibyte.
     */
    public static function stripFourByteChars(?string $value, ?int $maxLength = null): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $stripped = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $value);

        if ($stripped === null) {
            // UTF-8 tidak valid membuat preg_replace /u mengembalikan null:
            // bersihkan byte invalid dulu, lalu ulangi tanpa crash.
            $scrubbed = mb_scrub($value, 'UTF-8');
            $stripped = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $scrubbed) ?? '';
        }

        if ($maxLength !== null) {
            return mb_substr($stripped, 0, $maxLength, 'UTF-8');
        }

        return $stripped;
    }
}
