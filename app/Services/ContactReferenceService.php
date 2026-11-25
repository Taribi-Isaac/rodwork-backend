<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ContactReference;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\Eligibility\ProviderContext;
use Illuminate\Support\Facades\DB;

class ContactReferenceService
{
    public function __construct(
        private readonly EligibilityEvaluator $evaluator,
        private readonly EligibilityService $availability,
        private readonly AuditLogger $auditLogger,
        private readonly BlockService $blocks,
    ) {}

    /**
     * @return array{contact_reference_id: int, provider: array{id: int, display_name: string|null}}
     */
    public function initiate(User $customer, int $providerId): array
    {
        return DB::transaction(function () use ($customer, $providerId) {
            $provider = ProviderProfile::query()
                ->with('user')
                ->whereKey($providerId)
                ->lockForUpdate()
                ->firstOrFail();

            // Blocked customers must not learn they were blocked (same copy as undiscoverable).
            if ($this->blocks->isBlocked($provider->id, $customer->id)) {
                throw new ApiException(
                    'provider_not_discoverable',
                    'This provider is not currently discoverable.',
                    422,
                );
            }

            // PO M5-2: contact_initiate checks discoverable only — no geo/coverage
            // match. Geo is deferred to /api/calls/authorize.
            $eligibility = $this->evaluateDiscoverableOnly($provider);

            if (! $eligibility->discoverable) {
                throw new ApiException(
                    'provider_not_discoverable',
                    'This provider is not currently discoverable.',
                    422,
                );
            }

            $now = now();
            $ref = ContactReference::query()->create([
                'provider_id' => $provider->id,
                'customer_user_id' => $customer->id,
                'initiated_at' => $now,
                'provider_facing_visible_until' => $now->copy()->addDays(30),
                'ordinary_reference_expires_at' => $now->copy()->addDays(180),
                'revoked_at' => null,
            ]);

            $this->auditLogger->write(
                actorUserId: $customer->id,
                action: 'contact_initiated',
                targetType: $ref,
                targetId: $ref->id,
                reason: 'initiate',
                metadata: ['provider_id' => $provider->id],
            );

            return [
                'contact_reference_id' => $ref->id,
                'provider' => [
                    'id' => $provider->id,
                    'display_name' => $provider->display_name,
                ],
            ];
        });
    }

    public function evaluateDiscoverableOnly(ProviderProfile $provider): \App\Services\Eligibility\EligibilityResult
    {
        $availability = $this->availability->evaluateAvailability($provider, lockForUpdate: true);

        $ctx = new ProviderContext(
            providerId: $provider->id,
            accountStatus: $provider->user->account_status,
            onboardingState: $provider->onboarding_state,
            profileType: $provider->profile_type,
            isAvailable: $availability['is_available'],
            unavailableReason: $availability['reason_code'],
            requestedServiceCategoryId: null,
            lat: null,
            lng: null,
            requestedNamedArea: null,
            coverageRows: [],
            isMobile: (bool) $provider->is_mobile,
            gpsFresh: false,
            gpsFreshReason: 'no_observation',
            hasFreshCallAuthorisation: false,
            requireCoverageMatch: false,
        );

        return $this->evaluator->evaluate($ctx);
    }
}
