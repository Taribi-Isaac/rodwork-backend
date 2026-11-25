<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M15: composite indexes for discovery bbox / named-area filters and review lists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_coverage_areas', function (Blueprint $table) {
            $table->index(
                ['is_active', 'centroid_lat', 'centroid_lng'],
                'pca_active_centroid_idx',
            );
            $table->index(
                ['is_active', 'area_type', 'named_area'],
                'pca_active_named_area_idx',
            );
        });

        Schema::table('provider_availability', function (Blueprint $table) {
            // provider_id is already unique; support availability filter scans.
            $table->index(
                ['is_available', 'provider_id'],
                'pa_available_provider_idx',
            );
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->index(['provider_id', 'id'], 'reviews_provider_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('provider_coverage_areas', function (Blueprint $table) {
            $table->dropIndex('pca_active_centroid_idx');
            $table->dropIndex('pca_active_named_area_idx');
        });

        Schema::table('provider_availability', function (Blueprint $table) {
            $table->dropIndex('pa_available_provider_idx');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropIndex('reviews_provider_id_idx');
        });
    }
};
