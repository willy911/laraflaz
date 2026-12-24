<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_provider_responses')) {
            return;
        }

        Schema::create('service_provider_responses', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40)->index();
            $table->string('status', 10)->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('order_refill_id')->nullable()->index();
            $table->unsignedBigInteger('order_cancel_id')->nullable()->index();
            $table->unsignedBigInteger('service_id')->nullable()->index();
            $table->unsignedBigInteger('service_provider_id')->nullable()->index();
            $table->longText('logs')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_provider_responses');
    }
};
