<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class PermissionService
{
    public function userHas(User $user, string $permissionName): bool
    {
        $isSuper = DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->where('user_role.user_id', $user->id)
            ->where('roles.is_super_administrator', true)
            ->exists();

        if ($isSuper) {
            return true;
        }

        $viaRole = DB::table('user_role')
            ->join('role_permission', 'role_permission.role_id', '=', 'user_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('user_role.user_id', $user->id)
            ->where('permissions.name', $permissionName)
            ->exists();

        if ($viaRole) {
            return true;
        }

        $direct = DB::table('user_permission')
            ->join('permissions', 'permissions.id', '=', 'user_permission.permission_id')
            ->where('user_permission.user_id', $user->id)
            ->where('permissions.name', $permissionName)
            ->where(function ($query) {
                $query->whereNull('user_permission.expires_at')
                    ->orWhere('user_permission.expires_at', '>', now()->toDateTimeString());
            })
            ->exists();

        return $direct;
    }
}
