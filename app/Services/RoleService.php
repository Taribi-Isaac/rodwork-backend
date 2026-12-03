<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RoleService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  array{name: string, description?: string|null, permissions?: list<string>}  $data
     * @return array<string, mixed>
     */
    public function create(User $actor, array $data): array
    {
        $this->assertCanManage($actor);

        $name = trim($data['name']);
        if ($name === '') {
            throw new ApiException('invalid_name', 'Role name is required.', 422);
        }

        if (Role::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new ApiException('role_name_taken', 'A role with that name already exists.', 422);
        }

        // Never create additional Super Administrator system roles via API.
        if (strcasecmp($name, 'Super Administrator') === 0) {
            throw new ApiException(
                'system_role_protected',
                'The Super Administrator role cannot be created through the API.',
                422,
            );
        }

        $description = array_key_exists('description', $data)
            ? $this->normalizeDescription($data['description'])
            : null;

        $permissionNames = array_values(array_unique($data['permissions'] ?? []));
        $permissionIds = $this->resolvePermissionIds($permissionNames);

        $role = DB::transaction(function () use ($name, $description, $permissionIds) {
            $role = Role::query()->create([
                'name' => $name,
                'description' => $description,
                'is_super_administrator' => false,
            ]);

            if ($permissionIds !== []) {
                $role->permissions()->sync($permissionIds);
            }

            return $role->fresh(['permissions']);
        });

        $serialized = $this->serialize($role);

        $this->audit->write(
            actorUserId: $actor->id,
            action: 'role.created',
            targetType: 'role',
            targetId: $role->id,
            reason: 'create',
            metadata: [
                'name' => $role->name,
                'description' => $role->description,
                'permissions' => $serialized['permissions'],
            ],
        );

        return $serialized;
    }

    /**
     * @param  array{name?: string, description?: string|null, permissions?: list<string>}  $data
     * @return array<string, mixed>
     */
    public function update(User $actor, Role $role, array $data): array
    {
        $this->assertCanManage($actor);

        $before = $this->serialize($role);

        if ($role->isSystemProtected()) {
            // Choice: Super Administrator may not be renamed and may not have
            // its permission set replaced via PATCH (attach-only via POST …/permissions).
            if (array_key_exists('name', $data) && $data['name'] !== null
                && trim((string) $data['name']) !== $role->name) {
                throw new ApiException(
                    'system_role_protected',
                    'The Super Administrator role cannot be renamed.',
                    422,
                );
            }
            if (array_key_exists('permissions', $data)) {
                throw new ApiException(
                    'system_role_protected',
                    'Super Administrator permissions cannot be replaced. Use attach to add permissions only.',
                    422,
                );
            }
        }

        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                throw new ApiException('invalid_name', 'Role name is required.', 422);
            }
            $taken = Role::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->where('id', '!=', $role->id)
                ->exists();
            if ($taken) {
                throw new ApiException('role_name_taken', 'A role with that name already exists.', 422);
            }
            $role->name = $name;
        }

        if (array_key_exists('description', $data)) {
            $role->description = $this->normalizeDescription($data['description']);
        }

        $permissionIds = null;
        if (array_key_exists('permissions', $data)) {
            $permissionNames = array_values(array_unique($data['permissions'] ?? []));
            $permissionIds = $this->resolvePermissionIds($permissionNames);
        }

        DB::transaction(function () use ($role, $permissionIds) {
            $role->save();
            if ($permissionIds !== null) {
                $role->permissions()->sync($permissionIds);
            }
        });

        $role = $role->fresh(['permissions']);
        $after = $this->serialize($role);

        $this->audit->write(
            actorUserId: $actor->id,
            action: 'role.updated',
            targetType: 'role',
            targetId: $role->id,
            reason: 'update',
            metadata: [
                'before' => $before,
                'after' => $after,
            ],
        );

        return $after;
    }

    public function delete(User $actor, Role $role): void
    {
        $this->assertCanManage($actor);

        if ($role->isSystemProtected()) {
            throw new ApiException(
                'system_role_protected',
                'The Super Administrator role cannot be deleted.',
                422,
            );
        }

        $userCount = DB::table('user_role')->where('role_id', $role->id)->count();
        if ($userCount > 0) {
            throw new ApiException(
                'role_has_users',
                'Cannot delete a role that is still assigned to staff. Reassign those users first.',
                422,
                ['assigned_users' => $userCount],
            );
        }

        $snapshot = $this->serialize($role);
        $roleId = $role->id;

        DB::transaction(function () use ($role) {
            $role->permissions()->detach();
            $role->delete();
        });

        $this->audit->write(
            actorUserId: $actor->id,
            action: 'role.deleted',
            targetType: 'role',
            targetId: $roleId,
            reason: 'delete',
            metadata: $snapshot,
        );
    }

    /**
     * @param  list<string>  $permissionNames
     * @return array<string, mixed>
     */
    public function attachPermissions(User $actor, Role $role, array $permissionNames): array
    {
        $this->assertCanManage($actor);

        $permissionNames = array_values(array_unique($permissionNames));
        $permissionIds = $this->resolvePermissionIds($permissionNames);

        // syncWithoutDetaching = idempotent attach
        $role->permissions()->syncWithoutDetaching($permissionIds);
        $role = $role->fresh(['permissions']);

        $this->audit->write(
            actorUserId: $actor->id,
            action: 'role.permission_attached',
            targetType: 'role',
            targetId: $role->id,
            reason: 'attach',
            metadata: [
                'permissions' => $permissionNames,
                'resulting_permissions' => $role->permissions->pluck('name')->values()->all(),
            ],
        );

        return $this->serialize($role);
    }

    public function detachPermission(User $actor, Role $role, string $permissionName): array
    {
        $this->assertCanManage($actor);

        if ($role->isSystemProtected()) {
            throw new ApiException(
                'system_role_protected',
                'Permissions cannot be removed from the Super Administrator role.',
                422,
            );
        }

        $permission = Permission::query()->where('name', $permissionName)->first();
        if ($permission === null) {
            throw new ApiException('permission_not_found', 'That permission does not exist.', 404);
        }

        $role->permissions()->detach($permission->id);
        $role = $role->fresh(['permissions']);

        $this->audit->write(
            actorUserId: $actor->id,
            action: 'role.permission_detached',
            targetType: 'role',
            targetId: $role->id,
            reason: 'detach',
            metadata: [
                'permission' => $permissionName,
                'resulting_permissions' => $role->permissions->pluck('name')->values()->all(),
            ],
        );

        return $this->serialize($role);
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(Role $role): array
    {
        $role->loadMissing('permissions');

        $staffCount = (int) DB::table('user_role')->where('role_id', $role->id)->count();

        return [
            'id' => $role->id,
            'name' => $role->name,
            'description' => $role->description,
            'staff_count' => $staffCount,
            'is_super_administrator' => (bool) $role->is_super_administrator,
            'protected' => $role->isSystemProtected(),
            'permissions' => $role->permissions
                ->pluck('name')
                ->map(fn ($n) => (string) $n)
                ->sort()
                ->values()
                ->all(),
        ];
    }

    private function normalizeDescription(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function assertCanManage(User $actor): void
    {
        if (! $this->permissions->userHas($actor, 'staff.manage')) {
            throw new ApiException('forbidden', 'You do not have permission to manage roles.', 403);
        }
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function resolvePermissionIds(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $found = Permission::query()->whereIn('name', $names)->get();
        if ($found->count() !== count($names)) {
            $missing = array_values(array_diff($names, $found->pluck('name')->all()));
            throw new ApiException(
                'permission_not_found',
                'One or more permissions do not exist.',
                422,
                ['missing' => $missing],
            );
        }

        return $found->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
