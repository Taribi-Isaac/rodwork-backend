<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminLoginRequest;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AdminAuthController extends Controller
{
    private const TOKEN_NAME = 'admin';

    public function __construct(
        private readonly PermissionService $permissions,
    ) {}

    public function login(AdminLoginRequest $request): JsonResponse
    {
        $email = mb_strtolower(trim((string) $request->validated('email')));
        $password = (string) $request->validated('password');

        /** @var User|null $user */
        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if (
            $user === null
            || $user->password === null
            || $user->password === ''
            || ! Hash::check($password, $user->password)
        ) {
            throw new ApiException(
                'invalid_credentials',
                'Those login details are not correct.',
                401,
            );
        }

        if ($user->account_status !== 'active') {
            throw new ApiException(
                'account_inactive',
                'This staff account is not active.',
                401,
            );
        }

        if (! $this->userIsStaff($user)) {
            throw new ApiException(
                'not_staff',
                'This account cannot access the admin panel.',
                401,
            );
        }

        $user->tokens()->where('name', self::TOKEN_NAME)->delete();
        $token = $user->createToken(self::TOKEN_NAME)->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'account_status' => $user->account_status,
                'roles' => $this->roleNames($user),
            ],
        ]);
    }

    public function permissions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'roles' => $this->roleNames($user),
            'permissions' => $this->effectivePermissions($user),
            'is_super_administrator' => $this->isSuperAdministrator($user),
        ]);
    }

    /**
     * @return list<string>
     */
    private function effectivePermissions(User $user): array
    {
        if ($this->isSuperAdministrator($user)) {
            return DB::table('permissions')
                ->orderBy('name')
                ->pluck('name')
                ->map(fn ($name) => (string) $name)
                ->values()
                ->all();
        }

        $viaRole = DB::table('user_role')
            ->join('role_permission', 'role_permission.role_id', '=', 'user_role.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('user_role.user_id', $user->id)
            ->pluck('permissions.name');

        $direct = DB::table('user_permission')
            ->join('permissions', 'permissions.id', '=', 'user_permission.permission_id')
            ->where('user_permission.user_id', $user->id)
            ->where(function ($query) {
                $query->whereNull('user_permission.expires_at')
                    ->orWhere('user_permission.expires_at', '>', now()->toDateTimeString());
            })
            ->pluck('permissions.name');

        return $viaRole
            ->merge($direct)
            ->map(fn ($name) => (string) $name)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function isSuperAdministrator(User $user): bool
    {
        return DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->where('user_role.user_id', $user->id)
            ->where('roles.is_super_administrator', true)
            ->exists();
    }

    private function userIsStaff(User $user): bool
    {
        return DB::table('user_role')
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function roleNames(User $user): array
    {
        return DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->where('user_role.user_id', $user->id)
            ->orderBy('roles.name')
            ->pluck('roles.name')
            ->map(fn ($name) => (string) $name)
            ->values()
            ->all();
    }
}
