<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('reported_provider_id')->constrained('provider_profiles')->cascadeOnDelete();
            $table->enum('reason_category', [
                'no_show',
                'unprofessional',
                'fraud',
                'safety',
                'other',
            ]);
            $table->text('description')->nullable();
            $table->enum('status', ['pending', 'resolved', 'dismissed'])->default('pending');
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['reported_provider_id', 'status']);
        });

        Schema::create('blocked_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('provider_profiles')->cascadeOnDelete();
            $table->foreignId('customer_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['provider_id', 'customer_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_customers');
        Schema::dropIfExists('reports');
    }
};
