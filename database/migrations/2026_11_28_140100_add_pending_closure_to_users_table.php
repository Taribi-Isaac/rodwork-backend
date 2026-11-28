<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('closure_requested_at')->nullable()->after('account_status');
            $table->string('closure_reason', 500)->nullable()->after('closure_requested_at');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE users MODIFY COLUMN account_status ENUM('active','suspended','closed','pending_closure') NOT NULL DEFAULT 'active'");
        } elseif ($driver === 'sqlite') {
            // SQLite stores enums as TEXT + CHECK; rebuild column as free string.
            Schema::table('users', function (Blueprint $table) {
                $table->string('account_status_new', 32)->default('active');
            });
            DB::table('users')->update([
                'account_status_new' => DB::raw('account_status'),
            ]);
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('account_status');
            });
            Schema::table('users', function (Blueprint $table) {
                $table->renameColumn('account_status_new', 'account_status');
            });
        }
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::table('users')
                ->where('account_status', 'pending_closure')
                ->update(['account_status' => 'active']);
            DB::statement("ALTER TABLE users MODIFY COLUMN account_status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active'");
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['closure_requested_at', 'closure_reason']);
        });
    }
};
