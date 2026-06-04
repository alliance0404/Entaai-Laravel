<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('provider');
            $table->string('direction');
            $table->string('external_id')->nullable();
            $table->string('from')->nullable();
            $table->string('to')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_messages');
    }
};
