<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->decimal('margin_profit_percent', 6, 3)->default(0)->after('price');
            $table->decimal('yearly_discount_percent', 6, 3)->default(0)->after('margin_profit_percent');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['margin_profit_percent', 'yearly_discount_percent']);
        });
    }
};
