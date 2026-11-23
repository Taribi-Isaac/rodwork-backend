<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M5: store opaque authorisation token evidence (hash + expiry + consume).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('call_authorisation_attempts', function (Blueprint $table) {
            $table->string('authorisation_token_hash', 64)->nullable()->after('client_idempotency_key');
            $table->timestamp('authorisation_expires_at')->nullable()->after('authorisation_token_hash');
            $table->timestamp('consumed_at')->nullable()->after('authorisation_expires_at');
            $table->json('response_snapshot')->nullable()->after('consumed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('call_authorisation_attempts', function (Blueprint $table) {
            $table->dropColumn([
                'authorisation_token_hash',
                'authorisation_expires_at',
                'consumed_at',
                'response_snapshot',
            ]);
        });
    }
};
