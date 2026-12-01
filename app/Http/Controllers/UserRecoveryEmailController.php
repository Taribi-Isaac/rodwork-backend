<?php

namespace App\Http\Controllers;

use App\Http\Requests\User\RequestUserRecoveryEmailRequest;
use App\Http\Requests\User\VerifyUserRecoveryEmailRequest;
use App\Services\RecoveryEmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Canonical recovery-email endpoints for customers and providers (ROD-PO-RECOVERY-AMD-002).
 */
class UserRecoveryEmailController extends Controller
{
    public function __construct(
        private readonly RecoveryEmailService $recoveryEmailService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'recovery_email' => $user->recovery_email,
            'recovery_email_verified_at' => $user->recovery_email_verified_at?->toIso8601String(),
        ]);
    }

    public function request(RequestUserRecoveryEmailRequest $request): JsonResponse
    {
        $result = $this->recoveryEmailService->request(
            $request->user(),
            $request->validated('email'),
        );

        return response()->json([
            'success' => true,
            'expires_in' => $result['expires_in_seconds'],
            'status' => $result['status'],
        ]);
    }

    public function verify(VerifyUserRecoveryEmailRequest $request): JsonResponse
    {
        $this->recoveryEmailService->consume(
            $request->user(),
            $request->validated('code'),
        );

        return response()->json([
            'success' => true,
        ]);
    }
}
