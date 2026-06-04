<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_templates', function (Blueprint $table) {
            if (!Schema::hasColumn('agent_templates', 'template_config')) {
                $table->json('template_config')->nullable()->after('image_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('agent_templates', function (Blueprint $table) {
            if (Schema::hasColumn('agent_templates', 'template_config')) {
                $table->dropColumn('template_config');
            }
        });
    }
};
