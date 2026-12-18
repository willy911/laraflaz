<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Idempotent: setiap Schema::create dibungkus guard hasTable agar
     * migration ini aman dijalankan pada database yang tabelnya sudah ada
     * (mis. fp_test), tanpa membuat tabel duplikat.
     */
    public function up(): void
    {
        if (! Schema::hasTable('cache')) {
            Schema::create('cache', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }

        if (! Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * Sengaja kosong (non-destruktif): jangan pernah menjatuhkan tabel
     * yang dipakai database existing (fp_test).
     */
    public function down(): void
    {
        // No-op.
    }
};
