<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_voice_clones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('voice_id', 255);
            $table->string('name', 255)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'voice_id']);
            $table->index('voice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_voice_clones');
    }
};

