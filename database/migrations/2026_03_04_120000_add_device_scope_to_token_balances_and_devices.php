<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            if (!Schema::hasColumn('devices', 'embed_token')) {
                $table->string('embed_token', 128)->nullable()->unique()->after('device_identifier');
            }
        });

        Schema::table('token_balances', function (Blueprint $table) {
            if (!Schema::hasColumn('token_balances', 'device_id')) {
                $table->foreignId('device_id')->nullable()->after('user_id')->constrained('devices')->nullOnDelete();
            }
            $table->index(['user_id', 'device_id'], 'token_balances_user_device_idx');
        });
    }

    public function down(): void
    {
        Schema::table('token_balances', function (Blueprint $table) {
            $table->dropIndex('token_balances_user_device_idx');
            if (Schema::hasColumn('token_balances', 'device_id')) {
                $table->dropConstrainedForeignId('device_id');
            }
        });

        Schema::table('devices', function (Blueprint $table) {
            if (Schema::hasColumn('devices', 'embed_token')) {
                $table->dropUnique(['embed_token']);
                $table->dropColumn('embed_token');
            }
        });
    }
};
