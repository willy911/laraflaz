<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deposit_method')) {
            DB::table('deposit_method')
                ->whereRaw("LOWER(TRIM(COALESCE(payment_gateway, ''))) = ?", ['paydisini'])
                ->update(['payment_gateway' => 'flazpay']);
        }

        if (Schema::hasTable('website_config')) {
            DB::table('website_config')
                ->where('name', 'paydisini_api_key')
                ->delete();
        }
    }

    public function down(): void
    {
        // Data cleanup tidak reversible: nilai lama sengaja tidak dikembalikan.
    }
};
