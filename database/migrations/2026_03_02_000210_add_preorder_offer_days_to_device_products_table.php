<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_products', function (Blueprint $table) {
            $table->unsignedInteger('pre_order_offer_days')->nullable()->after('pre_order_duration_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('device_products', function (Blueprint $table) {
            $table->dropColumn('pre_order_offer_days');
        });
    }
};
