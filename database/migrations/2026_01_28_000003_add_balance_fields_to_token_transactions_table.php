<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('token_transactions', function (Blueprint $table) {
            $table->decimal('balance_delta', 12, 2)->default(0)->after('audio_delta');
            $table->string('currency', 8)->default('SAR')->after('balance_delta');
            $table->string('integration_id')->nullable()->after('currency');
        });
    }

    public function down(): void
    {
        Schema::table('token_transactions', function (Blueprint $table) {
            $table->dropColumn(['balance_delta', 'currency', 'integration_id']);
        });
    }
};
