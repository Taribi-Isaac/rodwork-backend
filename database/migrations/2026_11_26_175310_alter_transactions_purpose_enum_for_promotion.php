<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transactions')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'mysql') {
            // Fresh installs (incl. SQLite tests) already create purpose as premium|promotion.
            return;
        }

        // Remap legacy 'ads' rows before dropping that enum value.
        DB::table('transactions')
            ->where('purpose', 'ads')
            ->update(['purpose' => 'promotion']);

        DB::statement("ALTER TABLE transactions MODIFY purpose ENUM('premium', 'promotion') NOT NULL");
    }

    public function down(): void
    {
        if (! Schema::hasTable('transactions')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE transactions MODIFY purpose ENUM('premium', 'ads', 'promotion') NOT NULL");
            DB::table('transactions')
                ->where('purpose', 'promotion')
                ->update(['purpose' => 'ads']);
            DB::statement("ALTER TABLE transactions MODIFY purpose ENUM('premium', 'ads') NOT NULL");
        }
    }
};
