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
        // Tabel legacy flazpedia adalah `user` (singular). Bila tabel itu
        // sudah ada, jangan buat tabel skeleton `users` sebagai duplikatnya.
        if (! Schema::hasTable('users') && ! Schema::hasTable('user')) {
            Schema::create('users', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('password_reset_tokens')) {
            Schema::create('password_reset_tokens', function (Blueprint $table) {
                $table->string('email')->primary();
                $table->string('token');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('sessions')) {
            Schema::create('sessions', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->foreignId('user_id')->nullable()->index();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->longText('payload');
                $table->integer('last_activity')->index();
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
