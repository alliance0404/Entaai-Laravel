<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('global_integrations', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('collection_path');
            $table->string('collection_filename');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('global_integrations');
    }
};
