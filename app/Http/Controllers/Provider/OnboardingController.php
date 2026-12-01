<?php

namespace App\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\OnboardingStepRequest;
use App\Http\Requests\Provider\RequestRecoveryEmailRequest;
use App\Http\Requests\Provider\StartOnboardingRequest;
use App\Http\Requests\Provider\VerifyRecoveryEmailRequest;
use App\Models\ProviderProfile;
use App\Services\ProviderOnboardingStateMachine;
use App\Services\RecoveryEmailService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class OnboardingController extends Controller
{
    private const ADMIN_STEPS = ['suspended', 'closed', 'reinstate'];

    public function __construct(
        private readonly ProviderOnboardingStateMachine $stateMachine,
        private readonly RecoveryEmailService $recoveryEmailService,
    ) {}

    public function start(StartOnboardingRequest $request): JsonResponse
    {
        $result = $this->stateMachine->start($request->user());

        return response()->json($result);
    }

    public function state(StartOnboardingRequest $request): JsonResponse
    {
        $profile = ProviderProfile::query()
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $this->authorize('view', $profile);

        return response()->json($this->stateMachine->snapshot($profile));
    }

    public function step(OnboardingStepRequest $request): JsonResponse
    {
        $user = $request->user();
        $step = $request->validated('step');
        $payload = $request->validated('payload') ?? [];
        $providerId = $request->has('provider_id')
            ? (int) $request->validated('provider_id')
            : null;

        $profile = $providerId !== null
            ? ProviderProfile::query()->whereKey($providerId)->firstOrFail()
            : ProviderProfile::query()->where('user_id', $user->id)->firstOrFail();

        $isOwner = (int) $profile->user_id === (int) $user->id;
        $isAdminStep = in_array($step, self::ADMIN_STEPS, true);

        // Non-owners may only attempt admin terminal steps, and only with policy grant.
        if (! $isOwner && ! $isAdminStep) {
            throw new AuthorizationException('You are not authorised to perform this action.');
        }

        if (! $isOwner) {
            $this->authorize('update', $profile);
        }

        $result = $this->stateMachine->advance($profile, $step, $payload, $user);

        return response()->json($result);
    }

    public function requestRecoveryEmail(RequestRecoveryEmailRequest $request): JsonResponse
    {
        Log::warning('Deprecated recovery-email route used; prefer /api/user/recovery-email/request', [
            'user_id' => $request->user()?->id,
        ]);

        $result = $this->recoveryEmailService->request(
            $request->user(),
            $request->validated('email'),
        );

        return response()->json($result);
    }

    public function verifyRecoveryEmail(VerifyRecoveryEmailRequest $request): JsonResponse
    {
        Log::warning('Deprecated recovery-email route used; prefer /api/user/recovery-email/verify', [
            'user_id' => $request->user()?->id,
        ]);

        $this->recoveryEmailService->consume(
            $request->user(),
            $request->validated('token'),
        );

        return response()->json([
            'status' => 'verified',
        ]);
    }
}
