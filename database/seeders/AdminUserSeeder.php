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

        $roleId = DB::table('roles')->where('name', 'Super Administrator')->value('id');
        if ($roleId === null) {
            $roleId = DB::table('roles')->insertGetId([
                'name' => 'Super Administrator',
                'is_super_administrator' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('roles')->where('id', $roleId)->update([
                'is_super_administrator' => true,
                'updated_at' => $now,
            ]);
        }

        // Grant every known permission to Super Administrator.
        $permissionIds = DB::table('permissions')->pluck('id');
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

        $user = User::query()->updateOrCreate(
            ['email' => 'admin@rodwork.com'],
            [
                'phone' => '+2348000000000',
                'password' => 'password',
                'account_status' => 'active',
            ],
        );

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

        $this->command?->info('AdminUserSeeder: Super Administrator ready (admin@rodwork.com).');
    }
}
