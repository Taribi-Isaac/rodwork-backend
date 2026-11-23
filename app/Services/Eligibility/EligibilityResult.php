<?php

namespace App\Services\Eligibility;

/**
 * Five distinct eligibility flags (R31-D01) — never collapse these.
 */
final readonly class EligibilityResult
{
    public function __construct(
        public bool $publicEligible,
        public bool $discoverable,
        public bool $liveNearby,
        public bool $contactEligible,
        public bool $callAuthorized,
        public bool $coverageMatch,
        public ?string $publicEligibleReason,
        public ?string $discoverableReason,
        public ?string $liveNearbyReason,
        public ?string $contactEligibleReason,
        public ?string $callAuthorizedReason,
        public string $policyVersion,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'public_eligible' => $this->publicEligible,
            'discoverable' => $this->discoverable,
            'live_nearby' => $this->liveNearby,
            'contact_eligible' => $this->contactEligible,
            'call_authorized' => $this->callAuthorized,
            'coverage_match' => $this->coverageMatch,
            'reason_codes' => [
                'public_eligible' => $this->publicEligibleReason,
                'discoverable' => $this->discoverableReason,
                'live_nearby' => $this->liveNearbyReason,
                'contact_eligible' => $this->contactEligibleReason,
                'call_authorized' => $this->callAuthorizedReason,
            ],
            'policy_version' => $this->policyVersion,
        ];
    }
}
