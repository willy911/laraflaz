<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Tag tambahan owner dari tabel website_config: `tags_header` (di atas
 * </head>) dan `tags_body` (di bawah <body>).
 *
 * Nilai sengaja TIDAK masuk shared props Inertia (tetap internal) dan
 * dirender server-side lewat root Blade. Komponen admin tidak pernah
 * menerima tag ini (parity CI: admin tidak memuat tag tambahan).
 */
class WebsiteTags
{
    /**
     * Tag untuk komponen Inertia tertentu.
     *
     * @return array{header: string, body: string}
     */
    public static function forComponent(?string $component): array
    {
        $normalized = strtolower(ltrim((string) $component, '/'));

        if ($normalized === 'admin' || str_starts_with($normalized, 'admin/')) {
            return ['header' => '', 'body' => ''];
        }

        try {
            if (! Schema::hasTable('website_config')) {
                return ['header' => '', 'body' => ''];
            }

            $values = DB::table('website_config')
                ->whereIn('name', ['tags_header', 'tags_body'])
                ->pluck('value', 'name');

            return [
                'header' => (string) ($values['tags_header'] ?? ''),
                'body' => (string) ($values['tags_body'] ?? ''),
            ];
        } catch (Throwable) {
            return ['header' => '', 'body' => ''];
        }
    }
}
