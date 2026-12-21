<?php

namespace App\Services\Fetch;

use Illuminate\Support\Arr;

/**
 * Helper murni (tanpa DB/HTTP/model) untuk bulk scrape deskripsi layanan
 * provider, hasil porting perilaku scrapeDescriptions() dari
 * ProviderServicesFetcher (wuzzuser).
 *
 * Mendukung dua mode:
 * - HTML: ekstrak pasangan id/deskripsi dengan regex berpola token
 *   ({id}, {desc}, {*}) dari description_pattern.
 * - JSON inline: baca payload `window.{data_key} = [...]` lalu petakan
 *   id_field/description_field.
 *
 * Teks deskripsi TIDAK dinormalisasi di sini (itu tugas
 * ProviderDescriptionFetcher::normalizeDescription()); hasil berupa teks mentah.
 */
final class ProviderDescriptionScraper
{
    /**
     * Bangun regex PCRE dari pattern bertoken untuk mode scrape "html".
     *
     * Kontrak sintaks:
     * - {id}   -> capture group bernama "id" berisi regex $idPattern (default \d+).
     * - {desc} -> capture group bernama "desc" berisi .*? (non-greedy).
     * - {*}    -> .*? (wildcard non-greedy) tanpa capture.
     * - Teks lain diperlakukan literal dan di-escape dengan preg_quote().
     *
     * @return string|null regex ber-delimiter "~" + flag "s", atau null bila pattern
     *                     tidak memuat {id} dan/atau {desc}, atau token-nya duplikat.
     */
    public static function buildDescriptionPatternRegex(string $pattern, string $idPattern = '\\d+'): ?string
    {
        if (strpos($pattern, '{id}') === false || strpos($pattern, '{desc}') === false) {
            return null;
        }

        // Token ganda akan menghasilkan dua named group bernama sama, dan PCRE
        // menolaknya ("two named subpatterns have the same name"). Tolak di sini.
        if (substr_count($pattern, '{id}') > 1 || substr_count($pattern, '{desc}') > 1) {
            return null;
        }

        // id_pattern diambil dari konfigurasi provider. Bila admin mengisinya dengan
        // regex yang tidak valid atau yang membawa named group sendiri (bentrok
        // dengan (?<id>...)), jatuh ke pola default yang aman.
        if ($idPattern === ''
            || preg_match('/\(\?P?<|\(\?\'/', $idPattern)
            || ! self::isValidRegexFragment($idPattern)
        ) {
            $idPattern = '\\d+';
        }

        $regex = self::compileDescriptionPattern($pattern, $idPattern);

        // Jaring pengaman terakhir: bila gabungannya tetap gagal dikompilasi,
        // ulangi dengan id_pattern default. Null hanya bila pattern-nya sendiri
        // yang tidak bisa dipakai.
        if (! self::isValidRegex($regex) && $idPattern !== '\\d+') {
            $regex = self::compileDescriptionPattern($pattern, '\\d+');
        }

        return self::isValidRegex($regex) ? $regex : null;
    }

    /**
     * Rangkai literal pattern + token menjadi string regex (tanpa validasi).
     */
    public static function compileDescriptionPattern(string $pattern, string $idPattern): string
    {
        $regex = '';
        $offset = 0;

        // Pecah pattern berdasarkan token yang dikenali, escape literal di antaranya.
        preg_match_all('/\{id\}|\{desc\}|\{\*\}/', $pattern, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as $match) {
            $token = $match[0];
            $position = $match[1];

            $literal = substr($pattern, $offset, $position - $offset);

            if ($literal !== '') {
                $regex .= preg_quote($literal, '~');
            }

            if ($token === '{id}') {
                $regex .= '(?<id>'.$idPattern.')';
            } elseif ($token === '{desc}') {
                $regex .= '(?<desc>.*?)';
            } else {
                $regex .= '.*?';
            }

            $offset = $position + strlen($token);
        }

        $tail = substr($pattern, $offset);

        if ($tail !== '') {
            $regex .= preg_quote($tail, '~');
        }

        return '~'.$regex.'~s';
    }

    /**
     * Fragment regex dari konfigurasi provider valid? Warning PCRE diredam lokal.
     */
    public static function isValidRegexFragment(string $fragment): bool
    {
        return self::isValidRegex('~^(?:'.$fragment.')$~');
    }

    /**
     * Regex lengkap bisa dikompilasi? Warning PCRE diredam lokal.
     */
    public static function isValidRegex(?string $regex): bool
    {
        if ($regex === null || $regex === '') {
            return false;
        }

        set_error_handler(static fn () => true);

        try {
            $valid = preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }

        return $valid;
    }

    /**
     * Ekstrak map [id => deskripsi] dari body HTML memakai pattern bertoken.
     *
     * Bila sebuah id muncul lebih dari sekali (mis. panel merender blok desktop
     * dan mobile dengan id sama), kemunculan PERTAMA yang dipertahankan. Isi
     * deskripsi TIDAK dinormalisasi di sini — masih teks mentah.
     *
     * @return array<string, string>
     */
    public static function extractDescriptionsByPattern(string $body, string $pattern, string $idPattern = '\\d+'): array
    {
        // Pola dasar (id_pattern default) yang tidak bisa dikompilasi berarti
        // konfigurasi pattern-nya sendiri rusak; jangan coba mencocokkan apa pun.
        $regex = self::buildDescriptionPatternRegex($pattern, $idPattern);

        if ($regex === null) {
            return [];
        }

        set_error_handler(static fn () => true);

        try {
            $matched = preg_match_all($regex, $body, $matches, PREG_SET_ORDER);
        } finally {
            restore_error_handler();
        }

        if (! $matched || empty($matches)) {
            return [];
        }

        $map = [];

        foreach ($matches as $match) {
            if (! isset($match['id'], $match['desc'])) {
                continue;
            }

            $id = (string) $match['id'];
            $desc = (string) $match['desc'];

            if (! array_key_exists($id, $map)) {
                $map[$id] = $desc;
            }
        }

        return $map;
    }

    /**
     * Ekstrak payload JSON inline `window.{dataKey} = [...];` dari body HTML,
     * dengan fallback bertahap bila JSON mengandung literal `];` di dalam string.
     * Hanya string JSON yang valid berupa array yang dikembalikan.
     */
    public static function extractInlineJson(string $body, string $dataKey): ?string
    {
        if ($dataKey === '') {
            return null;
        }

        if (preg_match('/window\.'.preg_quote($dataKey, '/').'\s*=\s*(\[.*?\]);/s', $body, $matches)) {
            if (self::isJsonArray($matches[1])) {
                return $matches[1];
            }
        }

        // Fallback: decode prefix yang berakhir di tiap kemunculan `];` berikutnya.
        $start = strpos($body, '= [');

        if ($start === false) {
            return null;
        }

        $offset = $start + 2;

        while (($end = strpos($body, '];', $offset)) !== false) {
            $candidate = substr($body, $start + 2, $end - $start - 1);

            if (self::isJsonArray($candidate)) {
                return $candidate;
            }

            $offset = $end + 1;
        }

        return null;
    }

    /**
     * Ambil map [id => deskripsi mentah] dari payload JSON inline
     * `window.{dataKey} = [...]`. Field id/deskripsi dibaca dengan
     * Illuminate\Support\Arr::get sehingga mendukung dot notation.
     *
     * Item yang bukan array, id kosong, atau id non-scalar dilewati.
     *
     * @return array<string, string>
     */
    public static function extractJsonDescriptions(
        string $body,
        string $dataKey,
        string $idField = 'id',
        string $descriptionField = 'description'
    ): array {
        $json = self::extractInlineJson($body, $dataKey);

        if ($json === null) {
            return [];
        }

        $items = json_decode($json, true);

        if (! is_array($items)) {
            return [];
        }

        $descriptions = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = Arr::get($item, $idField);

            if (! is_scalar($id)) {
                continue;
            }

            $idString = trim((string) $id);

            if ($idString === '') {
                continue;
            }

            $description = Arr::get($item, $descriptionField);

            if (is_string($description)) {
                $descriptions[$idString] = $description;
            } elseif (is_scalar($description)) {
                $descriptions[$idString] = (string) $description;
            } else {
                $descriptions[$idString] = '';
            }
        }

        return $descriptions;
    }

    /**
     * Ekstrak map [id => deskripsi mentah] dari body halaman provider dengan
     * memilih mode berdasarkan config:
     * - mode eksplisit "json"/"html" (case-insensitive) dipakai lebih dulu.
     * - bila mode kosong/tidak ada: data_key non-empty => json, selain itu html.
     * - mode tak dikenal => [].
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    public static function extractFromBody(string $body, array $config): array
    {
        $mode = isset($config['mode']) ? mb_strtolower(trim((string) $config['mode'])) : '';

        if ($mode === '') {
            $dataKey = isset($config['data_key']) ? trim((string) $config['data_key']) : '';
            $mode = $dataKey !== '' ? 'json' : 'html';
        }

        if ($mode === 'html') {
            $pattern = isset($config['description_pattern']) ? (string) $config['description_pattern'] : '';

            if ($pattern === '') {
                return [];
            }

            $idPattern = isset($config['id_pattern']) ? (string) $config['id_pattern'] : '';

            if ($idPattern === '') {
                $idPattern = '\\d+';
            }

            return self::extractDescriptionsByPattern($body, $pattern, $idPattern);
        }

        if ($mode === 'json') {
            $dataKey = isset($config['data_key']) ? trim((string) $config['data_key']) : '';

            if ($dataKey === '') {
                return [];
            }

            $idField = isset($config['id_field']) && (string) $config['id_field'] !== ''
                ? (string) $config['id_field']
                : 'id';
            $descriptionField = isset($config['description_field']) && (string) $config['description_field'] !== ''
                ? (string) $config['description_field']
                : 'description';

            return self::extractJsonDescriptions($body, $dataKey, $idField, $descriptionField);
        }

        return [];
    }

    /**
     * Apakah string adalah JSON valid yang bertipe array (bukan objek/skalar).
     */
    public static function isJsonArray(string $json): bool
    {
        return is_array(json_decode($json));
    }
}
