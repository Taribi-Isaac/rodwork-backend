<?php

namespace Tests\Feature;

use Database\Seeders\AdminUserSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_manage_exists_and_is_granted_to_super_admin(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->seed(AdminUserSeeder::class);

        // Re-run PermissionSeeder alone (simulates deploy) — must stay idempotent
        // and still attach settings.manage if Super Admin role already exists.
        $this->seed(PermissionSeeder::class);

        $this->assertTrue(
            DB::table('permissions')->where('name', 'settings.manage')->exists(),
        );

        $roleId = DB::table('roles')
            ->where('name', 'Super Administrator')
            ->value('id');
        $this->assertNotNull($roleId);

        $permissionId = DB::table('permissions')
            ->where('name', 'settings.manage')
            ->value('id');
        $this->assertNotNull($permissionId);

        $this->assertTrue(
            DB::table('role_permission')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->exists(),
        );
    }
}
