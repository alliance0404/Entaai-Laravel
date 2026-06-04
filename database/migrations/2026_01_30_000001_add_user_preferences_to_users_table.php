<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('preferred_language', 10)->default('en')->after('role');
            $table->string('preferred_theme', 10)->default('light')->after('preferred_language');
            $table->string('preferred_currency', 10)->default('SAR')->after('preferred_theme');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['preferred_language', 'preferred_theme', 'preferred_currency']);
        });
    }
};
