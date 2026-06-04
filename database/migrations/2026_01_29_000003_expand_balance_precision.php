<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $driver = DB::getDriverName();
        if ($driver !== 'mysql' && $driver !== 'mariadb') {
            return;
        }
        DB::statement('ALTER TABLE plans MODIFY balance_sar DECIMAL(36,18) NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE token_balances MODIFY balance_sar DECIMAL(36,18) NOT NULL DEFAULT 0');
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if ($driver !== 'mysql' && $driver !== 'mariadb') {
            return;
        }
        DB::statement('ALTER TABLE plans MODIFY balance_sar DECIMAL(12,2) NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE token_balances MODIFY balance_sar DECIMAL(12,2) NOT NULL DEFAULT 0');
    }
};
