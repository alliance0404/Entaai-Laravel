<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kiosk_releases', function (Blueprint $table) {
            $table->id();
            $table->string('package')->index();
            $table->string('channel')->default('stable')->index();
            $table->unsignedBigInteger('version_code')->index();
            $table->string('version_name');
            $table->string('apk_filename');
            $table->string('apk_relative_path');
            $table->string('sha256', 64);
            $table->unsignedBigInteger('file_size')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['package', 'channel', 'version_code'], 'kiosk_release_unique_version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kiosk_releases');
    }
};

