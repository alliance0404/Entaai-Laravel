<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            if (!Schema::hasColumn('devices', 'behavior_learning_mode')) {
                $table->boolean('behavior_learning_mode')->default(false)->after('learning_mode');
            }
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            if (Schema::hasColumn('devices', 'behavior_learning_mode')) {
                $table->dropColumn('behavior_learning_mode');
            }
        });
    }
};
