<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * This table is append-only per ARCH §6.3; retention pruning is a separate
 * operational task, not a product feature. Never UPDATE or DELETE via product paths.
 * No spatial index yet (Decision 4B) — upgrade path same as coverage centroids.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('provider_location_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('provider_profiles')->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->unsignedInteger('accuracy_meters')->nullable();
            $table->timestamp('captured_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['provider_id', 'captured_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('provider_location_observations');
    }
};
