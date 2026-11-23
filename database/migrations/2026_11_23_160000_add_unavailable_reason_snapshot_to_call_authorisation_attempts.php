<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('call_authorisation_attempts', function (Blueprint $table) {
            $table->string('unavailable_reason_snapshot', 64)->nullable()->after('reason_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('call_authorisation_attempts', function (Blueprint $table) {
            $table->dropColumn('unavailable_reason_snapshot');
        });
    }
};
