<?php

namespace App\Services\Eligibility;

/**
 * Read-only inputs for EligibilityEvaluator.
 *
 * @phpstan-type CoverageRow array{
 *   id: int,
 *   area_type: string,
 *   service_category_id: int|null,
 *   centroid_lat: float|null,
 *   centroid_lng: float|null,
 *   radius_meters: int|null,
 *   polygon_json: list<mixed>|null,
 *   named_area: string|null,
 *   is_active: bool
 * }
 */
final readonly class ProviderContext
{
    /**
     * @param  list<CoverageRow>  $coverageRows
     */
    public function __construct(
        public int $providerId,
        public string $accountStatus,
        public string $onboardingState,
        public ?string $profileType,
        public bool $isAvailable,
        public ?string $unavailableReason,
        public ?int $requestedServiceCategoryId,
        public ?float $lat,
        public ?float $lng,
        public ?string $requestedNamedArea,
        public array $coverageRows,
        public bool $isMobile = false,
        public bool $gpsFresh = false,
        public ?string $gpsFreshReason = null,
        /**
         * True when a fresh, unexpired, unconsumed call_authorisation_attempts
         * row exists for the relevant (customer, provider, contact_reference).
         * The evaluator only reads this flag — it never issues authorisations.
         */
        public bool $hasFreshCallAuthorisation = false,
        /**
         * When false, coverage geo-matching is skipped for discoverable
         * (contact_initiate defers geo to /calls/authorize — PO M5-2).
         */
        public bool $requireCoverageMatch = true,
    ) {}
}
