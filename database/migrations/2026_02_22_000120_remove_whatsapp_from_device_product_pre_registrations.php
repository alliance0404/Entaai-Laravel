<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('device_product_pre_registrations', 'whatsapp_number')) {
            Schema::table('device_product_pre_registrations', function (Blueprint $table) {
                $table->dropColumn('whatsapp_number');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('device_product_pre_registrations', 'whatsapp_number')) {
            Schema::table('device_product_pre_registrations', function (Blueprint $table) {
                $table->string('whatsapp_number', 64)->default('')->after('device_product_id');
            });
        }
    }
};
