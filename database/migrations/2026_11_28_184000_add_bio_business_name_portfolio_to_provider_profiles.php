<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_profiles', function (Blueprint $table) {
            $table->text('bio')->nullable()->after('display_name');
            $table->string('business_name')->nullable()->after('bio');
            $table->json('portfolio_images')->nullable()->after('business_photo_path');
        });
    }

    public function down(): void
    {
        Schema::table('provider_profiles', function (Blueprint $table) {
            $table->dropColumn(['bio', 'business_name', 'portfolio_images']);
        });
    }
};
