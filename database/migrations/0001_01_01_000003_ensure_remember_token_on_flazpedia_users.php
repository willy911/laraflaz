<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Memastikan kolom remember_token ada pada tabel domain flazpedia
     * `user` dan `admin` (dipakai guard Authenticatable Laravel).
     * Idempotent: hanya menambah kolom bila belum ada. Pada fp_test
     * kolom ini sudah ada di kedua tabel, sehingga ini no-op.
     */
    public function up(): void
    {
        if (Schema::hasTable('user') && ! Schema::hasColumn('user', 'remember_token')) {
            Schema::table('user', function (Blueprint $table) {
                $table->string('remember_token', 100)->nullable();
            });
        }

        if (Schema::hasTable('admin') && ! Schema::hasColumn('admin', 'remember_token')) {
            Schema::table('admin', function (Blueprint $table) {
                $table->string('remember_token', 100)->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * Sengaja kosong (non-destruktif): tidak pernah menghapus kolom
     * pada tabel domain.
     */
    public function down(): void
    {
        // No-op.
    }
};
