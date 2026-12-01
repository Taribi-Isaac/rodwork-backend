<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('provider_profiles', 'recovery_email_required_by')) {
            return;
        }

        $withDeadline = DB::table('provider_profiles')
            ->whereNotNull('recovery_email_required_by')
            ->count();
        if ($withDeadline > 0) {
            Log::warning('Dropping recovery_email_required_by with existing deadline rows', [
                'rows' => $withDeadline,
            ]);
        }

        Schema::table('provider_profiles', function (Blueprint $table) {
            $table->dropColumn('recovery_email_required_by');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('provider_profiles', 'recovery_email_required_by')) {
            return;
        }

        Schema::table('provider_profiles', function (Blueprint $table) {
            $table->timestamp('recovery_email_required_by')->nullable()->after('onboarding_state');
        });
    }
};
