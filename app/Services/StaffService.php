<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Mail\PasswordResetMailable;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class StaffService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function listStaff(): array
    {
        $staffIds = DB::table('user_role')->distinct()->pluck('user_id');

        return User::query()
            ->whereIn('id', $staffIds)
            ->orderBy('id')
            ->get()
            ->map(fn (User $user) => $this->serialize($user))
            ->values()
            ->all();
    }

    /**
     * @param  array{email: string, name: string, role: string, password?: string|null}  $data
     * @return array{staff: array<string, mixed>, temporary_password: string|null}
     */
    public function create(User $actor, array $data): array
    {
        $this->assertCanManage($actor);

        $role = $this->findRoleByName($data['role']);
        if ($role === null) {
            throw new ApiException('role_not_found', 'That role does not exist.', 422);
        }

        // Creating additional Super Administrators is allowed. Last-admin
        // protection only applies when demoting/deactivating the final active Super.
        $this->assertCanAssignRole($actor, $role);

        $email = mb_strtolower(trim($data['email']));
        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw new ApiException('email_taken', 'A user with that email already exists.', 422);
        }

        $plainPassword = $data['password'] ?? null;
        $generated = false;
        if ($plainPassword === null || $plainPassword === '') {
            $plainPassword = Str::password(12);
            $generated = true;
        }

        $user = new User;
        $user->forceFill([
            'name' => trim($data['name']),
            'email' => $email,
            'password' => $plainPassword,
            'account_status' => 'active',
        ])->save();

        DB::table('user_role')->insert([
            'user_id' => $user->id,
            'role_id' => (int) $role->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->write(
            actorUserId: $actor->id,
            action: 'staff.created',
            targetType: $user,
            targetId: $user->id,
            reason: 'create',
            metadata: ['role' => $role->name],
        );

        return [
            'staff' => $this->serialize($user->fresh()),
            'temporary_password' => $generated ? $plainPassword : null,
        ];
    }

    /**
     * @param  array{role?: string|null, account_status?: string|null, name?: string|null}  $data
     * @return array<string, mixed>
     */
    public function update(User $actor, User $staff, array $data): array
    {
        $this->assertCanManage($actor);
        $this->assertIsStaff($staff);

        if (array_key_exists('role', $data) && $data['role'] !== null) {
            $role = $this->findRoleByName($data['role']);
            if ($role === null) {
                throw new ApiException('role_not_found', 'That role does not exist.', 422);
            }

            $this->assertCanAssignRole($actor, $role);

            // Demoting away from Super Administrator is blocked when this is the last active Super.
            if ((bool) $role->is_super_administrator === false) {
                $this->assertNotLastSuperAdmin($staff);
            }

            DB::table('user_role')->where('user_id', $staff->id)->delete();
            DB::table('user_role')->insert([
                'user_id' => $staff->id,
                'role_id' => (int) $role->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (array_key_exists('account_status', $data) && $data['account_status'] !== null) {
            $status = $data['account_status'];
            if (! in_array($status, ['active', 'suspended', 'closed'], true)) {
                throw new ApiException('invalid_status', 'Invalid account status.', 422);
            }

            if ($status !== 'active') {
                $this->assertNotLastSuperAdmin($staff);
                $this->assertNotSelf($actor, $staff);
            }

            $staff->forceFill(['account_status' => $status])->save();
        }

        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $staff->forceFill(['name' => trim((string) $data['name'])])->save();
        }

        $this->audit->write(
            actorUserId: $actor->id,
            action: 'staff.updated',
            targetType: $staff,
            targetId: $staff->id,
            reason: 'update',
            metadata: ['changes' => array_keys($data)],
        );

        return $this->serialize($staff->fresh());
    }

    /**
     * Soft-deactivate staff (account_status = suspended).
     *
     * @return array<string, mixed>
     */
    public function deactivate(User $actor, User $staff): array
    {
        return $this->update($actor, $staff, ['account_status' => 'suspended']);
    }

    public function resetPassword(User $actor, User $staff, string $newPassword): void
    {
        $this->assertCanManage($actor);
        $this->assertIsStaff($staff);

        $staff->forceFill(['password' => $newPassword])->save();

        $this->audit->write(
            actorUserId: $actor->id,
            action: 'password_reset',
            targetType: $staff,
            targetId: $staff->id,
            reason: 'admin_reset',
            metadata: [
                'actor_id' => $actor->id,
                'target_id' => $staff->id,
            ],
        );

        if (filled($staff->email)) {
            try {
                Mail::to((string) $staff->email)->send(
                    new PasswordResetMailable((string) ($staff->name ?? $staff->email)),
                );
            } catch (\Throwable $e) {
                Log::warning('Password reset email failed', [
                    'staff_id' => $staff->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    public function activeSuperAdminCount(): int
    {
        return (int) DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->join('users', 'users.id', '=', 'user_role.user_id')
            ->where('roles.is_super_administrator', true)
            ->where('users.account_status', 'active')
            ->distinct('users.id')
            ->count('users.id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRoles(): array
    {
        $roles = DB::table('roles')->orderBy('name')->get();
        $permissionsByRole = DB::table('role_permission')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->select('role_permission.role_id', 'permissions.name')
            ->get()
            ->groupBy('role_id');
        $staffCounts = DB::table('user_role')
            ->select('role_id', DB::raw('COUNT(*) as staff_count'))
            ->groupBy('role_id')
            ->pluck('staff_count', 'role_id');

        return $roles->map(function ($role) use ($permissionsByRole, $staffCounts) {
            /** @var Collection<int, object> $perms */
            $perms = $permissionsByRole->get($role->id, collect());
            $isProtected = (bool) $role->is_super_administrator;

            return [
                'id' => (int) $role->id,
                'name' => (string) $role->name,
                'description' => isset($role->description) ? (string) $role->description : null,
                'staff_count' => (int) ($staffCounts[$role->id] ?? 0),
                'is_super_administrator' => $isProtected,
                'protected' => $isProtected,
                'permissions' => $perms->pluck('name')->map(fn ($n) => (string) $n)->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * @return list<string>
     */
    public function listPermissionNames(): array
    {
        return DB::table('permissions')
            ->orderBy('name')
            ->pluck('name')
            ->map(fn ($n) => (string) $n)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(User $user): array
    {
        $roles = DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->where('user_role.user_id', $user->id)
            ->orderBy('roles.name')
            ->get(['roles.id', 'roles.name', 'roles.is_super_administrator']);

        $isSuper = $roles->contains(fn ($role) => (bool) $role->is_super_administrator);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'account_status' => $user->account_status,
            'roles' => $roles->pluck('name')->map(fn ($n) => (string) $n)->values()->all(),
            'role' => $roles->first()?->name,
            'is_super_administrator' => $isSuper,
            'created_at' => optional($user->created_at)?->toIso8601String(),
        ];
    }

    private function assertCanManage(User $actor): void
    {
        if (! $this->permissions->userHas($actor, 'staff.manage')) {
            throw new ApiException('forbidden', 'You do not have permission to manage staff.', 403);
        }
    }

    private function assertCanAssignRole(User $actor, object $role): void
    {
        if (! (bool) $role->is_super_administrator) {
            return;
        }

        $actorIsSuper = DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->where('user_role.user_id', $actor->id)
            ->where('roles.is_super_administrator', true)
            ->exists();

        if (! $actorIsSuper) {
            throw new ApiException(
                'forbidden',
                'Only a Super Administrator can assign the Super Administrator role.',
                403,
            );
        }
    }

    private function assertIsStaff(User $user): void
    {
        $isStaff = DB::table('user_role')->where('user_id', $user->id)->exists();
        if (! $isStaff) {
            throw new ApiException('not_staff', 'That user is not a staff member.', 404);
        }
    }

    private function assertNotSelf(User $actor, User $staff): void
    {
        if ($actor->id === $staff->id) {
            throw new ApiException(
                'cannot_deactivate_self',
                'You cannot deactivate your own account.',
                422,
            );
        }
    }

    private function assertNotLastSuperAdmin(User $staff): void
    {
        $isSuper = DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->where('user_role.user_id', $staff->id)
            ->where('roles.is_super_administrator', true)
            ->exists();

        if (! $isSuper) {
            return;
        }

        $activeSuperCount = DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->join('users', 'users.id', '=', 'user_role.user_id')
            ->where('roles.is_super_administrator', true)
            ->where('users.account_status', 'active')
            ->distinct('users.id')
            ->count('users.id');

        if ($activeSuperCount <= 1) {
            throw new ApiException(
                'last_super_admin',
                'Cannot remove or deactivate the last active Super Administrator.',
                422,
            );
        }
    }

    private function findRoleByName(string $name): ?object
    {
        return DB::table('roles')->where('name', $name)->first();
    }
}
