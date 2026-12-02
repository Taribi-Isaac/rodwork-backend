<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PermissionSeeder extends Seeder
{
    /**
     * Named admin permissions (idempotent — safe to re-run).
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
            'settings.manage',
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

        $this->grantAllPermissionsToSuperAdministrator($now);
    }

    /**
     * Ensure Super Administrator role has every named permission (including new ones).
     */
    private function grantAllPermissionsToSuperAdministrator($now): void
    {
        $roleId = DB::table('roles')
            ->where(function ($query) {
                $query->where('name', 'Super Administrator')
                    ->orWhere('is_super_administrator', true);
            })
            ->value('id');

        if ($roleId === null) {
            return;
        }

        $permissionIds = DB::table('permissions')->pluck('id');
        foreach ($permissionIds as $permissionId) {
            $linked = DB::table('role_permission')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->exists();
            if (! $linked) {
                DB::table('role_permission')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
