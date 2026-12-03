<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreateStaffRequest;
use App\Http\Requests\Admin\UpdateStaffRequest;
use App\Models\User;
use App\Services\StaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminStaffController extends Controller
{
    public function __construct(
        private readonly StaffService $staff,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->staff->listStaff(),
        ]);
    }

    public function store(CreateStaffRequest $request): JsonResponse
    {
        $result = $this->staff->create($request->user(), $request->validated());

        return response()->json($result, 201);
    }

    public function update(UpdateStaffRequest $request, User $staff): JsonResponse
    {
        $updated = $this->staff->update($request->user(), $staff, $request->validated());

        return response()->json(['staff' => $updated]);
    }

    public function resetPassword(Request $request, User $staff): JsonResponse
    {
        $validated = $request->validate([
            'new_password' => ['required', 'string', 'min:8', 'max:255'],
        ]);

        $this->staff->resetPassword(
            $request->user(),
            $staff,
            (string) $validated['new_password'],
        );

        return response()->json(['success' => true]);
    }

    public function destroy(Request $request, User $staff): JsonResponse
    {
        $updated = $this->staff->deactivate($request->user(), $staff);

        return response()->json(['staff' => $updated]);
    }

    public function roles(): JsonResponse
    {
        return response()->json([
            'data' => $this->staff->listRoles(),
            'available_permissions' => $this->staff->listPermissionNames(),
            'active_super_admin_count' => $this->staff->activeSuperAdminCount(),
        ]);
    }
}
