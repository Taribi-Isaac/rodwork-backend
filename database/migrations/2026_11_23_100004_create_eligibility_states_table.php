<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Insert-only eligibility evaluation LOG (no evaluation logic here).
 *
 * R31-D01: public_eligible, discoverable, live_nearby, contact_eligible, and
 * call_authorized are five DISTINCT policy outcomes. They must never be
 * collapsed into a single boolean or status field.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('eligibility_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('provider_profiles')->cascadeOnDelete();
            $table->boolean('public_eligible');
            $table->boolean('discoverable');
            $table->boolean('live_nearby');
            $table->boolean('contact_eligible');
            $table->boolean('call_authorized');
            $table->string('reason_code');
            $table->string('policy_version');
            $table->timestamp('evaluated_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('eligibility_states');
    }
};
