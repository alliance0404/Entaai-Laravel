<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->string('avatar_path')->nullable()->after('config');
            $table->string('video_path')->nullable()->after('avatar_path');
            $table->string('video_status')->nullable()->after('video_path');
            $table->text('video_error')->nullable()->after('video_status');
            $table->string('vmodel_task_id')->nullable()->after('video_error');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn([
                'avatar_path',
                'video_path',
                'video_status',
                'video_error',
                'vmodel_task_id',
            ]);
        });
    }
};
