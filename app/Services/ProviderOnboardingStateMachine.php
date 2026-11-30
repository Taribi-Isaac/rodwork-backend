<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\EligibilityState;
use App\Models\OtpChallenge;
use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Sole owner of provider_profiles.onboarding_state transitions.
 * Never update onboarding_state via direct DB writes outside this class.
 *
 * phone_verified → details_submitted REQUIRES `is_mobile` to be EXPLICITLY set
 * in the payload as true or false. Missing or NULL `is_mobile` must reject the
 * transition — never infer a default at this step (column default false is only
 * for legacy/backfill rows, not for onboarding submission).
 */
class ProviderOnboardingStateMachine
{
    public const POLICY_VERSION = 'm2-onboarding-v1';

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly RecoveryEmailService $recoveryEmailService,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function start(User $user): array
    {
        return DB::transaction(function () use ($user) {
            $profile = ProviderProfile::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($profile === null) {
                $profile = ProviderProfile::query()->forceCreate([
                    'user_id' => $user->id,
                    'profile_type' => null,
                    'display_name' => null,
                    'is_discoverable' => false,
                    'onboarding_state' => ProviderProfile::STATE_REGISTERED,
                ]);

                $this->auditLogger->write(
                    actorUserId: $user->id,
                    action: 'provider.onboarding_started',
                    targetType: $profile,
                    targetId: $profile->id,
                    reason: 'registered',
                    metadata: ['state' => ProviderProfile::STATE_REGISTERED],
                );
            }

            return $this->snapshot($profile);
        });
    }

    /**
     * @return array{
     *   state: string,
     *   next: list<array{step: string, label: string}>,
     *   profile: array{
     *     id: int,
     *     display_name: ?string,
     *     profile_type: ?string,
     *     is_mobile: bool,
     *     is_discoverable: bool
     *   }
     * }
     */
    public function snapshot(ProviderProfile $profile): array
    {
        return [
            'state' => $profile->onboarding_state,
            'next' => $this->nextTransitions($profile),
            'profile' => [
                'id' => $profile->id,
                'display_name' => $profile->display_name,
                'profile_type' => $profile->profile_type,
                'is_mobile' => (bool) $profile->is_mobile,
                'is_discoverable' => (bool) $profile->is_discoverable,
                'is_premium' => $profile->isPremiumActive(),
                'premium_expires_at' => optional($profile->premium_expires_at)?->toIso8601String(),
                'recovery_email_required_by' => optional($profile->recovery_email_required_by)?->toIso8601String(),
                'bio' => $profile->bio,
                'business_name' => $profile->business_name,
                'profile_photo_url' => app(ProviderPhotoService::class)->publicUrl($profile->profile_photo_path),
                'business_photo_url' => app(ProviderPhotoService::class)->publicUrl($profile->business_photo_path),
                'portfolio_image_urls' => app(ProviderPhotoService::class)->portfolioUrls($profile),
                'service_category_ids' => app(ProviderServiceSyncService::class)->currentIds($profile),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function advance(ProviderProfile $profile, string $step, array $payload, User $actor): array
    {
        return match ($step) {
            'phone_verified' => $this->transitionToPhoneVerified($profile, $actor),
            'details_submitted' => $this->transitionToDetailsSubmitted($profile, $actor, $payload),
            'recovery_email_verified' => $this->transitionToRecoveryEmailVerified($profile, $actor),
            'discoverable' => $this->markDiscoverable($profile, $actor),
            'suspended' => $this->suspend($profile, $actor, $payload['reason'] ?? null),
            'closed' => $this->close($profile, $actor, $payload['reason'] ?? null),
            'reinstate' => $this->reinstate($profile, $actor, $payload['reason'] ?? null),
            default => throw new ApiException('unknown_step', 'Unknown onboarding step.', 422),
        };
    }

    /**
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function transitionToPhoneVerified(ProviderProfile $profile, User $actor): array
    {
        return DB::transaction(function () use ($profile, $actor) {
            $profile = $this->lock($profile);
            $this->assertTransition($profile, ProviderProfile::STATE_REGISTERED, ProviderProfile::STATE_PHONE_VERIFIED);

            $phone = $actor->phone;
            if (! filled($phone)) {
                throw new ApiException('phone_required', 'User must have a phone number.', 422);
            }

            $recent = OtpChallenge::query()
                ->where('phone', $phone)
                ->where('purpose', OtpChallenge::PURPOSE_PHONE_AUTH)
                ->whereNotNull('consumed_at')
                ->where('consumed_at', '>=', now()->subDay())
                ->exists();

            if (! $recent) {
                throw new ApiException(
                    'phone_not_verified',
                    'A consumed phone OTP within the last 24 hours is required.',
                    422,
                );
            }

            return $this->applyTransition(
                $profile,
                $actor,
                ProviderProfile::STATE_PHONE_VERIFIED,
                'provider.phone_verified',
                'otp_consumed_within_24h',
            );
        });
    }

    /**
     * phone_verified → details_submitted.
     *
     * is_mobile must be EXPLICITLY set (true or false) in the payload.
     * Reject the transition if is_mobile is missing/NULL — never infer it.
     *
     * @param  array<string, mixed>  $payload
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function transitionToDetailsSubmitted(ProviderProfile $profile, User $actor, array $payload): array
    {
        return DB::transaction(function () use ($profile, $actor, $payload) {
            $profile = $this->lock($profile);
            $this->assertTransition($profile, ProviderProfile::STATE_PHONE_VERIFIED, ProviderProfile::STATE_DETAILS_SUBMITTED);

            $displayName = $payload['display_name'] ?? $profile->display_name;
            $profileType = $payload['profile_type'] ?? $profile->profile_type;

            if (! filled($displayName) || ! filled($profileType)) {
                throw new ApiException(
                    'details_incomplete',
                    'display_name and profile_type are required.',
                    422,
                );
            }

            if (! in_array($profileType, ['individual', 'business'], true)) {
                throw new ApiException('invalid_profile_type', 'profile_type must be individual or business.', 422);
            }

            // is_mobile must be explicitly provided (true or false) — never infer.
            if (! array_key_exists('is_mobile', $payload) || $payload['is_mobile'] === null) {
                throw new ApiException(
                    'is_mobile_required',
                    'is_mobile must be explicitly set to true or false.',
                    422,
                );
            }

            $isMobile = filter_var($payload['is_mobile'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isMobile === null && ! is_bool($payload['is_mobile'])) {
                throw new ApiException('is_mobile_required', 'is_mobile must be explicitly set to true or false.', 422);
            }
            if (is_bool($payload['is_mobile'])) {
                $isMobile = $payload['is_mobile'];
            }

            $serviceIds = $payload['service_category_ids'] ?? null;
            if (! is_array($serviceIds)) {
                throw new ApiException(
                    'services_required',
                    'Select at least one service you offer.',
                    422,
                );
            }

            $profile->forceFill([
                'display_name' => $displayName,
                'profile_type' => $profileType,
                'is_mobile' => (bool) $isMobile,
            ])->save();

            app(ProviderServiceSyncService::class)->sync(
                $profile,
                $serviceIds,
                (int) $actor->id,
            );

            return $this->applyTransition(
                $profile,
                $actor,
                ProviderProfile::STATE_DETAILS_SUBMITTED,
                'provider.details_submitted',
                'details_present',
            );
        });
    }

    /**
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function transitionToRecoveryEmailVerified(ProviderProfile $profile, User $actor): array
    {
        return DB::transaction(function () use ($profile, $actor) {
            $profile = $this->lock($profile);

            // Decision 1B: verify before go-live OR after discoverable.
            if (! in_array($profile->onboarding_state, [
                ProviderProfile::STATE_DETAILS_SUBMITTED,
                ProviderProfile::STATE_DISCOVERABLE,
            ], true)) {
                throw new ApiException(
                    'illegal_transition',
                    "Cannot move to recovery_email_verified from {$profile->onboarding_state}.",
                    422,
                );
            }

            $actor->refresh();

            if (! $this->recoveryEmailService->hasConsumedToken($actor)) {
                throw new ApiException(
                    'recovery_email_unverified',
                    'Recovery email must be set and verified via a consumed token.',
                    422,
                );
            }

            $from = $profile->onboarding_state;

            // Verifying after go-live keeps discoverable state; only clears the deadline.
            if ($from === ProviderProfile::STATE_DISCOVERABLE) {
                $profile->forceFill([
                    'recovery_email_required_by' => null,
                ])->save();

                $this->auditLogger->write(
                    actorUserId: $actor->id,
                    action: 'provider.recovery_email_verified',
                    targetType: $profile,
                    targetId: $profile->id,
                    reason: 'recovery_email_token_consumed_post_discoverable',
                    metadata: ['from' => $from, 'to' => ProviderProfile::STATE_DISCOVERABLE],
                );

                return $this->snapshot($profile->refresh());
            }

            $profile->forceFill([
                'onboarding_state' => ProviderProfile::STATE_RECOVERY_EMAIL_VERIFIED,
                'recovery_email_required_by' => null,
            ])->save();

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'provider.recovery_email_verified',
                targetType: $profile,
                targetId: $profile->id,
                reason: 'recovery_email_token_consumed',
                metadata: [
                    'from' => $from,
                    'to' => ProviderProfile::STATE_RECOVERY_EMAIL_VERIFIED,
                ],
            );

            return $this->snapshot($profile->refresh());
        });
    }

    /**
     * Explicit discoverability gate — also inserts eligibility_states log row.
     * Decision 1B: accept details_submitted OR recovery_email_verified.
     *
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function markDiscoverable(ProviderProfile $profile, User $actor): array
    {
        return DB::transaction(function () use ($profile, $actor) {
            $profile = $this->lock($profile);

            if (! in_array($profile->onboarding_state, [
                ProviderProfile::STATE_DETAILS_SUBMITTED,
                ProviderProfile::STATE_RECOVERY_EMAIL_VERIFIED,
            ], true)) {
                throw new ApiException(
                    'illegal_transition',
                    "Cannot move to discoverable from {$profile->onboarding_state}.",
                    422,
                );
            }

            $from = $profile->onboarding_state;
            $actor->refresh();
            $emailVerified = $this->recoveryEmailService->hasConsumedToken($actor);

            $profile->forceFill([
                'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
                'is_discoverable' => true,
                'recovery_email_required_by' => $emailVerified
                    ? null
                    : now()->addDays(7),
            ])->save();

            EligibilityState::query()->create([
                'provider_id' => $profile->id,
                'public_eligible' => true,
                'discoverable' => true,
                // LIVE_NEARBY, CONTACT_ELIGIBLE, CALL_AUTHORIZED remain false until later milestones.
                'live_nearby' => false,
                'contact_eligible' => false,
                'call_authorized' => false,
                'reason_code' => 'onboarding_discoverable',
                'policy_version' => self::POLICY_VERSION,
                'evaluated_at' => now(),
            ]);

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'provider.discoverable',
                targetType: $profile,
                targetId: $profile->id,
                reason: 'markDiscoverable',
                metadata: [
                    'from' => $from,
                    'to' => ProviderProfile::STATE_DISCOVERABLE,
                    'recovery_email_required_by' => optional($profile->recovery_email_required_by)?->toIso8601String(),
                ],
            );

            return $this->snapshot($profile->refresh());
        });
    }

    /**
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function suspend(ProviderProfile $profile, User $actor, ?string $reason = null): array
    {
        return $this->adminTerminalTransition(
            $profile,
            $actor,
            ProviderProfile::STATE_SUSPENDED,
            'provider.suspend',
            'provider.suspended',
            $reason ?? 'admin_suspend',
        );
    }

    /**
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function close(ProviderProfile $profile, User $actor, ?string $reason = null): array
    {
        return $this->adminTerminalTransition(
            $profile,
            $actor,
            ProviderProfile::STATE_CLOSED,
            'provider.close',
            'provider.closed',
            $reason ?? 'admin_close',
        );
    }

    /**
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    public function reinstate(ProviderProfile $profile, User $actor, ?string $reason = null): array
    {
        return DB::transaction(function () use ($profile, $actor, $reason) {
            $this->requirePermission($actor, 'provider.reinstate');
            $profile = $this->lock($profile);

            if (! in_array($profile->onboarding_state, [
                ProviderProfile::STATE_SUSPENDED,
                ProviderProfile::STATE_CLOSED,
            ], true)) {
                throw new ApiException(
                    'illegal_transition',
                    'Only suspended or closed profiles can be reinstated.',
                    422,
                );
            }

            $from = $profile->onboarding_state;
            $to = ProviderProfile::STATE_DETAILS_SUBMITTED;

            $profile->forceFill([
                'onboarding_state' => $to,
                'is_discoverable' => false,
            ])->save();

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'provider.reinstated',
                targetType: $profile,
                targetId: $profile->id,
                reason: $reason ?? 'admin_reinstate',
                metadata: ['from' => $from, 'to' => $to],
            );

            return $this->snapshot($profile->refresh());
        });
    }

    /**
     * @return list<array{step: string, label: string}>
     */
    public function nextTransitions(ProviderProfile $profile): array
    {
        $state = $profile->onboarding_state;

        $forward = match ($state) {
            ProviderProfile::STATE_REGISTERED => ['phone_verified'],
            ProviderProfile::STATE_PHONE_VERIFIED => ['details_submitted'],
            // Decision 1B: go live immediately, or verify email first.
            ProviderProfile::STATE_DETAILS_SUBMITTED => ['discoverable', 'recovery_email_verified'],
            ProviderProfile::STATE_RECOVERY_EMAIL_VERIFIED => ['discoverable'],
            // Post-launch email verification keeps state discoverable (handled in transition).
            ProviderProfile::STATE_DISCOVERABLE => $profile->recovery_email_required_by !== null
                ? ['recovery_email_verified']
                : [],
            ProviderProfile::STATE_SUSPENDED, ProviderProfile::STATE_CLOSED => ['reinstate'],
            default => [],
        };

        $admin = [];
        if (! in_array($state, [
            ProviderProfile::STATE_SUSPENDED,
            ProviderProfile::STATE_CLOSED,
        ], true)) {
            $admin = ['suspended', 'closed'];
        }

        $labels = config('onboarding_labels', []);

        return collect([...$forward, ...$admin])
            ->map(fn (string $step) => [
                'step' => $step,
                'label' => $labels[$step] ?? $step,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    private function adminTerminalTransition(
        ProviderProfile $profile,
        User $actor,
        string $to,
        string $permission,
        string $action,
        string $reason,
    ): array {
        return DB::transaction(function () use ($profile, $actor, $to, $permission, $action, $reason) {
            $this->requirePermission($actor, $permission);
            $profile = $this->lock($profile);

            if (in_array($profile->onboarding_state, [
                ProviderProfile::STATE_SUSPENDED,
                ProviderProfile::STATE_CLOSED,
            ], true) && $profile->onboarding_state === $to) {
                throw new ApiException('illegal_transition', "Profile is already {$to}.", 422);
            }

            $from = $profile->onboarding_state;

            $profile->forceFill([
                'onboarding_state' => $to,
                'is_discoverable' => false,
            ])->save();

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: $action,
                targetType: $profile,
                targetId: $profile->id,
                reason: $reason,
                metadata: ['from' => $from, 'to' => $to],
            );

            return $this->snapshot($profile->refresh());
        });
    }

    /**
     * @return array{state: string, next: list<array{step: string, label: string}>}
     */
    private function applyTransition(
        ProviderProfile $profile,
        User $actor,
        string $to,
        string $action,
        string $reason,
    ): array {
        $from = $profile->onboarding_state;
        $profile->forceFill(['onboarding_state' => $to])->save();

        $this->auditLogger->write(
            actorUserId: $actor->id,
            action: $action,
            targetType: $profile,
            targetId: $profile->id,
            reason: $reason,
            metadata: ['from' => $from, 'to' => $to],
        );

        return $this->snapshot($profile->refresh());
    }

    private function assertTransition(ProviderProfile $profile, string $from, string $to): void
    {
        if ($profile->onboarding_state !== $from) {
            throw new ApiException(
                'illegal_transition',
                "Cannot move to {$to} from {$profile->onboarding_state}.",
                422,
            );
        }
    }

    private function lock(ProviderProfile $profile): ProviderProfile
    {
        return ProviderProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
    }

    private function requirePermission(User $actor, string $permission): void
    {
        if (! $this->permissions->userHas($actor, $permission)) {
            throw new AuthorizationException('You are not authorised to perform this action.');
        }
    }
}
