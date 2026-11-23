<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotency and EO-05 handoff-race evidence hook.
 * Do NOT implement decision logic here — Milestone 5 will.
 *
 * MySQL unique-index caveat: a UNIQUE index on client_idempotency_key allows
 * multiple NULLs (MySQL UNIQUE semantics). Non-null keys remain unique.
 * True partial unique (WHERE NOT NULL) is not used; revisit if needed.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('call_authorisation_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('provider_id')->constrained('provider_profiles')->cascadeOnDelete();
            // Nullable until Milestone 5 wires contact_reference linkage.
            $table->foreignId('contact_reference_id')->nullable()->constrained('contact_references')->nullOnDelete();
            $table->timestamp('requested_at');
            $table->enum('server_decision', ['allow', 'deny', 'error']);
            $table->string('reason_code', 64)->nullable();
            $table->string('policy_version', 32);
            $table->string('client_idempotency_key', 128)->nullable()->unique();
            // String (not enum): EO-05 outcomes expand beyond not_attempted/attempted/unknown.
            $table->string('dialler_handoff_state', 32)->default('not_attempted');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['provider_id', 'requested_at']);
            $table->index(['customer_user_id', 'requested_at']);
            $table->index(['server_decision', 'reason_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('call_authorisation_attempts');
    }
};
