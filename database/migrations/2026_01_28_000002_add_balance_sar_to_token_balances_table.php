<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('token_balances', function (Blueprint $table) {
            $table->decimal('balance_sar', 12, 2)->default(0)->after('audio_tokens');
        });
    }

    public function down(): void
    {
        Schema::table('token_balances', function (Blueprint $table) {
            $table->dropColumn('balance_sar');
        });
    }
};
