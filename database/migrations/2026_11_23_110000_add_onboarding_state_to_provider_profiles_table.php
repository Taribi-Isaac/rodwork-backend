<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive only: onboarding state machine column.
     * display_name / profile_type nullability is ensured for MySQL installs
     * that already ran the earlier NOT NULL create migration.
     */
    public function up(): void
    {
        Schema::table('provider_profiles', function (Blueprint $table) {
            $table->enum('onboarding_state', [
                'registered',
                'phone_verified',
                'details_submitted',
                'recovery_email_verified',
                'discoverable',
                'suspended',
                'closed',
            ])->default('registered')->after('user_id');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE provider_profiles MODIFY display_name VARCHAR(255) NULL');
            DB::statement("ALTER TABLE provider_profiles MODIFY profile_type ENUM('individual','business') NULL");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('provider_profiles', function (Blueprint $table) {
            $table->dropColumn('onboarding_state');
        });
    }
};
