<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            AdminUserSeeder::class,
            PlanSeeder::class,
        ]);

        // Test taxonomy/providers only when explicitly enabled.
        if (filter_var(env('SEED_TEST_DATA', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->call([
                RodworkTestSeeder::class,
            ]);
        }
    }
}
