<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Services\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Role CRUD + permission attach/detach (P-03 backend).
 *
 * System role policy (documented):
 * - Super Administrator cannot be renamed, deleted, or have permissions detached/replaced.
 * - Permissions may still be attached to Super Administrator (idempotent).
 * - Roles with assigned users cannot be deleted (reassign first); users are not auto-detached.
 */
class AdminRoleController extends Controller
{
    public function __construct(
        private readonly RoleService $roles,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'max:120'],
        ]);

        $role = $this->roles->create($request->user(), $validated);

        return response()->json(['role' => $role], 201);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'max:120'],
        ]);

        $updated = $this->roles->update($request->user(), $role, $validated);

        return response()->json(['role' => $updated]);
    }

    public function destroy(Request $request, Role $role): JsonResponse
    {
        $this->roles->delete($request->user(), $role);

        return response()->json(['success' => true]);
    }

    public function attachPermissions(Request $request, Role $role): JsonResponse
    {
        $validated = $request->validate([
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string', 'max:120'],
        ]);

        $updated = $this->roles->attachPermissions(
            $request->user(),
            $role,
            $validated['permissions'],
        );

        return response()->json(['role' => $updated]);
    }

    public function detachPermission(Request $request, Role $role, string $permission): JsonResponse
    {
        $updated = $this->roles->detachPermission(
            $request->user(),
            $role,
            $permission,
        );

        return response()->json(['role' => $updated]);
    }
}
