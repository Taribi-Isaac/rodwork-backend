<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision 4B: polygon (and radius) coverage use centroid_lat/centroid_lng
 * for SQL bounding-box pre-filter. Columns already exist from M3 create
 * migration as nullable decimals; this migration records the M4 intent that
 * polygon rows MUST store a centroid at write time (computed from polygon_json).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // No structural change — centroid_lat/centroid_lng already nullable on
        // provider_coverage_areas. Application write path now populates them
        // for polygon rows (see ProviderCoverageService).
        if (! Schema::hasColumn('provider_coverage_areas', 'centroid_lat')) {
            Schema::table('provider_coverage_areas', function (Blueprint $table) {
                $table->decimal('centroid_lat', 10, 7)->nullable();
                $table->decimal('centroid_lng', 10, 7)->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Intentionally empty — do not drop centroids shared with radius rows.
    }
};
