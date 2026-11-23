<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retention clocks per RS-03: 30 days provider-facing, 180 days ordinary.
 * Expiry is evaluated at read time; this table is append-only except for revoked_at.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('contact_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('provider_profiles')->cascadeOnDelete();
            // Nullable to allow guest-initiated-call-then-OTP flows.
            $table->foreignId('customer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('initiated_at');
            $table->timestamp('provider_facing_visible_until'); // initiated_at + 30 days
            $table->timestamp('ordinary_reference_expires_at'); // initiated_at + 180 days
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['provider_id', 'initiated_at']);
            $table->index(['customer_user_id', 'initiated_at']);
            $table->index('provider_facing_visible_until');
            $table->index('ordinary_reference_expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contact_references');
    }
};
