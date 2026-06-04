<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('address', 255)->nullable()->after('phone');
            $table->string('zip', 64)->nullable()->after('address');
            $table->string('city', 128)->nullable()->after('zip');
            $table->string('state', 128)->nullable()->after('city');
            $table->string('country', 128)->nullable()->after('state');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['address', 'zip', 'city', 'state', 'country']);
        });
    }
};
