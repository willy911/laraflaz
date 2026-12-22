<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pencabutan sesi user setelah kredensial berubah (ganti password / reset
 * password): rotasi remember_token dan hapus baris tabel `sessions` milik
 * user. Kegagalan skema/DB saat menghapus sesi tidak pernah membatalkan
 * perubahan password — dicatat sebagai warning lalu dilewati.
 */
class UserSessionRevoker
{
    /**
     * Rotasi remember_token (disimpan bersama perubahan lain yang masih
     * dirty pada model) lalu cabut sesi user.
     *
     * @param  string|null  $exceptSessionId  Sesi yang dipertahankan (mis. sesi
     *                                        saat ini ketika user ganti password);
     *                                        null = cabut semua sesi user.
     */
    public function revoke(User $user, ?string $exceptSessionId = null): void
    {
        try {
            $user->setRememberToken(Str::random(60));
            $user->save();
        } finally {
            // Tetap cabut sesi walau penyimpanan token gagal.
            $this->revokeSessions($user, $exceptSessionId);
        }
    }

    /**
     * Hapus baris `sessions` milik user. Aman bila tabel/kolom tidak ada
     * atau query gagal.
     */
    public function revokeSessions(User $user, ?string $exceptSessionId = null): void
    {
        try {
            $table = (string) config('session.table', 'sessions');

            if ($table === '') {
                return;
            }

            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id')) {
                return;
            }

            $query = DB::table($table)->where('user_id', $user->getKey());

            $except = is_string($exceptSessionId) ? trim($exceptSessionId) : '';

            if ($except !== '' && Schema::hasColumn($table, 'id')) {
                $query->where('id', '!=', $except);
            }

            $query->delete();
        } catch (Throwable $e) {
            Log::warning('Gagal mencabut sesi user.', [
                'user_id' => $user->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
