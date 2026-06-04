<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('global_integrations', function (Blueprint $table) {
            $table->json('missing_variables')->nullable()->after('collection_filename');
        });
    }

    public function down(): void
    {
        Schema::table('global_integrations', function (Blueprint $table) {
            $table->dropColumn('missing_variables');
        });
    }
};
