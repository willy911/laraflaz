<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Urutan kustom kategori layanan tanpa mengubah skema DB.
 *
 * Urutan disimpan di `website_config` dengan key `service_category_order`
 * berupa JSON array ID kategori. Seluruh operasi baca/tulis bersikap
 * defensif: tabel/key yang belum ada, JSON invalid, atau kegagalan DB
 * diperlakukan sebagai "belum ada urutan kustom" sehingga pemanggil
 * memakai fallback lama (id DESC / nama / kolom kategori).
 */
final class ServiceCategoryOrder
{
    public const CONFIG_KEY = 'service_category_order';

    /**
     * Urutan kustom efektif, atau null bila belum ada urutan valid.
     *
     * ID tersimpan yang masih ada dipertahankan sesuai urutan JSON (unik),
     * diikuti ID existing yang belum tercantum dengan fallback id DESC.
     * Bila tidak ada satu pun ID tersimpan yang masih existing -> null.
     *
     * @return array<int, int>|null
     */
    public static function customOrder(): ?array
    {
        $storedIds = self::storedIds();

        if ($storedIds === []) {
            return null;
        }

        $existingIds = self::existingIdsDesc();

        if ($existingIds === []) {
            return null;
        }

        $remaining = array_fill_keys($existingIds, true);
        $ordered = [];

        foreach ($storedIds as $id) {
            if (isset($remaining[$id])) {
                $ordered[] = $id;
                unset($remaining[$id]);
            }
        }

        if ($ordered === []) {
            return null;
        }

        foreach ($existingIds as $id) {
            if (isset($remaining[$id])) {
                $ordered[] = $id;
            }
        }

        return $ordered;
    }

    /**
     * Urutan efektif: urutan kustom bila ada, selain itu seluruh ID
     * existing terurut id DESC (fallback lama admin index).
     *
     * @return array<int, int>
     */
    public static function orderedIds(): array
    {
        return self::customOrder() ?? self::existingIdsDesc();
    }

    /**
     * Simpan urutan hasil subset merge terhadap urutan global saat ini.
     *
     * ID submitted dinormalisasi (positif, unik, harus existing). Posisi
     * global tiap ID submitted diurutkan ascending lalu diisi urutan
     * submitted, sehingga ID yang tidak dikirim tetap di posisinya
     * (contoh global [A,B,C,D,E], submit [E,D] -> [A,B,C,E,D]).
     *
     * @param  array<int, mixed>  $submittedIds
     * @return array<int, int> Urutan global penuh yang tersimpan, atau [] bila
     *                         tidak ada ID valid / gagal menulis.
     */
    public static function saveOrder(array $submittedIds): array
    {
        $normalized = [];

        foreach ($submittedIds as $rawId) {
            $id = self::normalizeId($rawId);

            if ($id === null || in_array($id, $normalized, true)) {
                continue;
            }

            $normalized[] = $id;
        }

        if ($normalized === []) {
            return [];
        }

        $global = self::customOrder() ?? self::existingIdsDesc();

        if ($global === []) {
            return [];
        }

        $existingLookup = array_fill_keys($global, true);
        $submitted = [];

        foreach ($normalized as $id) {
            if (isset($existingLookup[$id])) {
                $submitted[] = $id;
            }
        }

        if ($submitted === []) {
            return [];
        }

        $positions = [];

        foreach ($submitted as $id) {
            $position = array_search($id, $global, true);

            if ($position !== false) {
                $positions[] = $position;
            }
        }

        if (count($positions) !== count($submitted)) {
            return [];
        }

        sort($positions);

        $order = $global;

        foreach ($positions as $index => $position) {
            $order[$position] = $submitted[$index];
        }

        $order = array_values(array_map('intval', $order));

        try {
            DB::table('website_config')->updateOrInsert(
                ['name' => self::CONFIG_KEY],
                ['value' => json_encode($order)]
            );
        } catch (\Throwable) {
            return [];
        }

        return $order;
    }

    /**
     * Terapkan urutan kategori kustom ke query Eloquent/Query Builder.
     *
     * @param  mixed  $query  Builder Eloquent/Query
     * @param  string  $column  Kolom kategori (berasal dari konstanta controller)
     * @return bool true bila orderByRaw FIELD ditambahkan, false bila fallback.
     */
    public static function applyToQuery(mixed $query, string $column): bool
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $column) !== 1) {
            return false;
        }

        $ids = self::customOrder();

        if ($ids === null || $ids === []) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $query->orderByRaw("FIELD({$column}, {$placeholders})", $ids);

        return true;
    }

    /**
     * ID dari website_config key CONFIG_KEY yang valid sebagai daftar
     * integer positif unik (urutan dipertahankan).
     *
     * @return array<int, int>
     */
    private static function storedIds(): array
    {
        try {
            $value = DB::table('website_config')
                ->where('name', self::CONFIG_KEY)
                ->orderBy('id')
                ->value('value');
        } catch (\Throwable) {
            return [];
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            return [];
        }

        $ids = [];

        foreach ($decoded as $rawId) {
            $id = self::normalizeId($rawId);

            if ($id !== null && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Seluruh ID kategori existing terurut id DESC (fallback lama).
     *
     * @return array<int, int>
     */
    private static function existingIdsDesc(): array
    {
        try {
            return DB::table('service_category')
                ->orderByDesc('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private static function normalizeId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9][0-9]*$/', trim($value)) === 1) {
            $id = (int) trim($value);

            return $id > 0 ? $id : null;
        }

        if (is_float($value) && floor($value) === $value && $value > 0) {
            return (int) $value;
        }

        return null;
    }
}
