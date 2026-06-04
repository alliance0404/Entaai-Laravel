<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('device_product_pre_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_product_id')->constrained('device_products')->cascadeOnDelete();
            $table->string('whatsapp_number', 64);
            $table->decimal('locked_unit_price', 10, 2);
            $table->string('currency', 8)->default('SAR');
            $table->boolean('is_converted')->default(false);
            $table->timestamp('converted_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'device_product_id'], 'uniq_user_product_prereg');
            $table->index(
                ['device_product_id', 'created_at'],
                'dpp_created_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_product_pre_registrations');
    }
};
