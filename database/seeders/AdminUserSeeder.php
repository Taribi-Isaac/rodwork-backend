<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $roleId = $this->ensureRole('Super Administrator', true, $now);

        $this->ensureRolePermissions($roleId, DB::table('permissions')->pluck('id')->all(), $now);

        $moderatorId = $this->ensureRole('Moderator', false, $now);
        $this->ensureRolePermissions($moderatorId, $this->permissionIds([
            'moderation.review',
            'provider.suspend',
            'provider.reinstate',
        ]), $now);

        $taxonomyEditorId = $this->ensureRole('Taxonomy Editor', false, $now);
        $this->ensureRolePermissions($taxonomyEditorId, $this->permissionIds([
            'taxonomy.manage',
        ]), $now);

        $opsId = $this->ensureRole('Operations', false, $now);
        $this->ensureRolePermissions($opsId, $this->permissionIds([
            'staff.manage',
            'taxonomy.manage',
            'moderation.review',
            'provider.suspend',
            'provider.close',
            'provider.reinstate',
        ]), $now);

        $user = User::query()->firstOrNew(['email' => 'admin@rodworkapp.com']);
        $user->forceFill([
            'name' => 'Super Administrator',
            'phone' => '+2348000000000',
            'password' => 'password',
            'account_status' => 'active',
        ])->save();

        $assigned = DB::table('user_role')
            ->where('user_id', $user->id)
            ->where('role_id', $roleId)
            ->exists();
        if (! $assigned) {
            DB::table('user_role')->insert([
                'user_id' => $user->id,
                'role_id' => $roleId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->command?->info('AdminUserSeeder: Super Administrator ready (admin@rodworkapp.com).');
    }

    private function ensureRole(string $name, bool $isSuper, $now): int
    {
        $roleId = DB::table('roles')->where('name', $name)->value('id');
        if ($roleId === null) {
            return (int) DB::table('roles')->insertGetId([
                'name' => $name,
                'is_super_administrator' => $isSuper,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('roles')->where('id', $roleId)->update([
            'is_super_administrator' => $isSuper,
            'updated_at' => $now,
        ]);

        return (int) $roleId;
    }

    /**
     * @param  list<int|string>  $permissionIds
     */
    private function ensureRolePermissions(int $roleId, array $permissionIds, $now): void
    {
        foreach ($permissionIds as $permId) {
            $linked = DB::table('role_permission')
                ->where('role_id', $roleId)
                ->where('permission_id', $permId)
                ->exists();
            if (! $linked) {
                DB::table('role_permission')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function permissionIds(array $names): array
    {
        return DB::table('permissions')
            ->whereIn('name', $names)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
