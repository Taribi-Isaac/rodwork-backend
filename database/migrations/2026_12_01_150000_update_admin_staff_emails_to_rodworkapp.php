<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Align legacy @rodwork.com staff emails to the approved domain @rodworkapp.com.
 *
 * Scoped to users who have at least one row in user_role (admin/staff).
 * Customer phone-first accounts are unaffected by that scope.
 *
 * Policy note: a global REPLACE of '@rodwork.com' → '@rodworkapp.com' would also be
 * safe because rodwork.com is not an approved domain; scoping is belt-and-braces.
 *
 * Idempotent: rows already on @rodworkapp.com are untouched; empty DBs are a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('user_role')) {
            return;
        }

        DB::table('users')
            ->whereIn('id', function ($query) {
                $query->select('user_id')->from('user_role');
            })
            ->where('email', 'like', '%@rodwork.com')
            ->update([
                'email' => DB::raw("REPLACE(email, '@rodwork.com', '@rodworkapp.com')"),
            ]);
    }

    public function down(): void
    {
        // Intentionally a no-op.
        // Reversing REPLACE('@rodworkapp.com' → '@rodwork.com') is destructive if any
        // legitimate admin/staff accounts were created on @rodworkapp.com after this
        // migration. Do not auto-revert domain alignment.
    }
};
