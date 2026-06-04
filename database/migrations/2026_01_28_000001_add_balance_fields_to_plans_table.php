<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->decimal('balance_sar', 12, 2)->default(0)->after('price');
            $table->unsignedInteger('max_agents')->nullable()->after('balance_sar');
            $table->json('allowed_integrations')->nullable()->after('features');
            $table->json('integration_costs')->nullable()->after('allowed_integrations');
            $table->boolean('is_free')->default(false)->after('integration_costs');
            $table->boolean('is_default')->default(false)->after('is_free');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn([
                'balance_sar',
                'max_agents',
                'allowed_integrations',
                'integration_costs',
                'is_free',
                'is_default',
            ]);
        });
    }
};
