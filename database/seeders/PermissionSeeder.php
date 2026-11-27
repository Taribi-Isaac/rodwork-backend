<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PermissionSeeder extends Seeder
{
    /**
     * Named permissions for provider admin transitions (Milestone 2).
     */
    public function run(): void
    {
        $now = now();
        $names = [
            'provider.suspend',
            'provider.close',
            'provider.reinstate',
            'taxonomy.manage',
            'moderation.review',
            'staff.manage',
            'config.manage',
        ];

        foreach ($names as $name) {
            $exists = DB::table('permissions')->where('name', $name)->exists();
            if (! $exists) {
                DB::table('permissions')->insert([
                    'name' => $name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
