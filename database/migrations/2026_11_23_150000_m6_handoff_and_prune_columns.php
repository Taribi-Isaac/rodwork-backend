<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('call_authorisation_attempts', function (Blueprint $table) {
            $table->string('handoff_token_hash', 64)->nullable()->after('response_snapshot');
            $table->timestamp('handoff_token_expires_at')->nullable()->after('handoff_token_hash');
            $table->timestamp('phone_revealed_at')->nullable()->after('handoff_token_expires_at');
        });

        // Expand dialler_handoff_state beyond the M1.5 enum for EO-05 outcomes.
        // Fresh installs already use string (create migration); MySQL DBs that ran
        // the original enum need this ALTER. SQLite test DBs recreate from string.
        $driver = Schema::getConnection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE call_authorisation_attempts MODIFY dialler_handoff_state VARCHAR(32) NOT NULL DEFAULT 'not_attempted'");
        }

        Schema::table('contact_references', function (Blueprint $table) {
            $table->timestamp('pruned_at')->nullable()->after('revoked_at');
        });

        // Backfill any NULL is_mobile values to false.
        if (Schema::hasColumn('provider_profiles', 'is_mobile')) {
            DB::table('provider_profiles')->whereNull('is_mobile')->update(['is_mobile' => false]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('call_authorisation_attempts', function (Blueprint $table) {
            $table->dropColumn(['handoff_token_hash', 'handoff_token_expires_at', 'phone_revealed_at']);
        });

        Schema::table('contact_references', function (Blueprint $table) {
            $table->dropColumn('pruned_at');
        });
    }
};
