<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('provider_profiles')->cascadeOnDelete();
            $table->foreignId('customer_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('contact_reference_id')->constrained('contact_references')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating'); // 1–5
            $table->text('text')->nullable();
            $table->text('provider_response')->nullable();
            $table->timestamps();

            // One active review per customer–provider pair (upsert on write).
            $table->unique(['provider_id', 'customer_user_id']);
            $table->index(['provider_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
