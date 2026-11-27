<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_profiles', function (Blueprint $table) {
            $table->string('profile_photo_path')->nullable()->after('display_name');
            $table->string('business_photo_path')->nullable()->after('profile_photo_path');
        });
    }

    public function down(): void
    {
        Schema::table('provider_profiles', function (Blueprint $table) {
            $table->dropColumn(['profile_photo_path', 'business_photo_path']);
        });
    }
};
