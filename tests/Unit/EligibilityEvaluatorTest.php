<?php

namespace Tests\Unit;

use App\Services\Eligibility\ProviderContext;
use App\Services\EligibilityEvaluator;
use Tests\TestCase;

class EligibilityEvaluatorTest extends TestCase
{
    private EligibilityEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->evaluator = new EligibilityEvaluator;
    }

    public function test_fully_valid_provider_flags_as_specified(): void
    {
        $ctx = $this->baseContext(isMobile: true, gpsFresh: true);
        $result = $this->evaluator->evaluate($ctx);

        $this->assertTrue($result->publicEligible);
        $this->assertTrue($result->discoverable);
        $this->assertTrue($result->liveNearby);
        $this->assertTrue($result->contactEligible);
        $this->assertFalse($result->callAuthorized);
        $this->assertSame('call_auth_required', $result->callAuthorizedReason);
        $this->assertTrue($result->coverageMatch);

        $withAuth = $this->evaluator->evaluate($this->baseContext(
            isMobile: true,
            gpsFresh: true,
            hasFreshCallAuthorisation: true,
        ));
        $this->assertTrue($withAuth->callAuthorized);
    }

    public function test_live_nearby_false_when_mobile_gps_inputs_default(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext());

        $this->assertTrue($result->discoverable);
        $this->assertFalse($result->liveNearby);
        $this->assertSame('not_mobile_provider', $result->liveNearbyReason);
    }

    public function test_account_suspended_all_flags_false(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(accountStatus: 'suspended'));

        $this->assertFalse($result->publicEligible);
        $this->assertFalse($result->discoverable);
        $this->assertFalse($result->liveNearby);
        $this->assertFalse($result->contactEligible);
        $this->assertFalse($result->callAuthorized);
        $this->assertSame('account_suspended', $result->publicEligibleReason);
        $this->assertSame('account_suspended', $result->discoverableReason);
    }

    public function test_onboarding_incomplete_all_flags_false(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(onboardingState: 'details_submitted'));

        $this->assertFalse($result->publicEligible);
        $this->assertFalse($result->discoverable);
        $this->assertSame('onboarding_incomplete', $result->publicEligibleReason);
    }

    public function test_unavailable_still_discoverable_but_blocks_contact_and_live(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(isAvailable: false, unavailableReason: 'paused'));

        $this->assertTrue($result->publicEligible);
        $this->assertTrue($result->discoverable);
        $this->assertSame('provider_unavailable', $result->discoverableReason);
        $this->assertFalse($result->liveNearby);
        $this->assertSame('provider_unavailable', $result->liveNearbyReason);
        $this->assertFalse($result->contactEligible);
        $this->assertSame('provider_unavailable', $result->contactEligibleReason);
    }

    public function test_radius_coverage_hit_and_miss(): void
    {
        $inside = $this->evaluator->evaluate($this->baseContext(
            lat: 4.8156,
            lng: 7.0498,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000)],
        ));
        $this->assertTrue($inside->coverageMatch);
        $this->assertTrue($inside->discoverable);

        // ~11 km north of centroid with 5 km radius → miss
        $outside = $this->evaluator->evaluate($this->baseContext(
            lat: 4.9156,
            lng: 7.0498,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000)],
        ));
        $this->assertFalse($outside->coverageMatch);
        $this->assertFalse($outside->discoverable);
        $this->assertSame('outside_declared_coverage', $outside->discoverableReason);
    }

    public function test_radius_boundary_at_exact_radius_is_hit(): void
    {
        // Move ~1 km north (≈ 0.009 deg lat); radius 1000 m → on/inside boundary
        $result = $this->evaluator->evaluate($this->baseContext(
            lat: 4.8156 + 0.0089,
            lng: 7.0498,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 1000)],
        ));
        $this->assertTrue($result->coverageMatch);
    }

    public function test_polygon_coverage_hit_and_miss(): void
    {
        $square = [
            ['lat' => 4.80, 'lng' => 7.00],
            ['lat' => 4.80, 'lng' => 7.10],
            ['lat' => 4.90, 'lng' => 7.10],
            ['lat' => 4.90, 'lng' => 7.00],
        ];

        $inside = $this->evaluator->evaluate($this->baseContext(
            lat: 4.85,
            lng: 7.05,
            coverageRows: [$this->polygonRow($square)],
        ));
        $this->assertTrue($inside->coverageMatch);

        $outside = $this->evaluator->evaluate($this->baseContext(
            lat: 4.95,
            lng: 7.05,
            coverageRows: [$this->polygonRow($square)],
        ));
        $this->assertFalse($outside->coverageMatch);
    }

    public function test_named_area_exact_match_and_mismatch(): void
    {
        $match = $this->evaluator->evaluate($this->baseContext(
            requestedNamedArea: 'Port Harcourt',
            coverageRows: [$this->namedRow('port harcourt')],
        ));
        $this->assertTrue($match->coverageMatch);

        $mismatch = $this->evaluator->evaluate($this->baseContext(
            requestedNamedArea: 'Lagos',
            coverageRows: [$this->namedRow('Port Harcourt')],
        ));
        $this->assertFalse($mismatch->coverageMatch);
    }

    public function test_null_service_category_matches_any_non_null_matches_only_own(): void
    {
        $any = $this->evaluator->evaluate($this->baseContext(
            requestedServiceCategoryId: 99,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: null)],
        ));
        $this->assertTrue($any->coverageMatch);

        $specificHit = $this->evaluator->evaluate($this->baseContext(
            requestedServiceCategoryId: 5,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: 5)],
        ));
        $this->assertTrue($specificHit->coverageMatch);

        $specificMiss = $this->evaluator->evaluate($this->baseContext(
            requestedServiceCategoryId: 5,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: 9)],
        ));
        $this->assertFalse($specificMiss->coverageMatch);
        $this->assertSame('service_category_mismatch', $specificMiss->discoverableReason);
    }

    public function test_null_request_matches_specific_electrician_coverage(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            requestedServiceCategoryId: null,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: 5)],
        ));
        $this->assertTrue($result->coverageMatch);
        $this->assertTrue($result->discoverable);
        $this->assertTrue($result->contactEligible);
    }

    public function test_electrician_request_matches_electrician_coverage(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            requestedServiceCategoryId: 5,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: 5)],
        ));
        $this->assertTrue($result->coverageMatch);
        $this->assertTrue($result->discoverable);
    }

    public function test_plumber_request_denies_electrician_only_coverage(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            requestedServiceCategoryId: 7,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: 5)],
        ));
        $this->assertFalse($result->coverageMatch);
        $this->assertFalse($result->discoverable);
        $this->assertSame('service_category_mismatch', $result->discoverableReason);
        $this->assertSame('service_category_mismatch', $result->contactEligibleReason);
    }

    public function test_solar_request_matches_multi_service_coverage(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            requestedServiceCategoryId: 8,
            coverageRows: [
                $this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: 5),
                array_merge($this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: 8), ['id' => 2]),
            ],
        ));
        $this->assertTrue($result->coverageMatch);
        $this->assertTrue($result->discoverable);
    }

    public function test_admin_all_services_null_coverage_matches_any_request(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            requestedServiceCategoryId: 99,
            coverageRows: [$this->radiusRow(4.8156, 7.0498, 5000, serviceCategoryId: null)],
        ));
        $this->assertTrue($result->coverageMatch);
        $this->assertTrue($result->discoverable);
    }

    public function test_no_coverage_rows_not_discoverable(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(coverageRows: []));

        $this->assertFalse($result->coverageMatch);
        $this->assertFalse($result->discoverable);
        $this->assertSame('outside_declared_coverage', $result->discoverableReason);
    }

    public function test_mobile_available_fresh_gps_live_nearby_true(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            isMobile: true,
            gpsFresh: true,
        ));

        $this->assertTrue($result->liveNearby);
        $this->assertTrue($result->discoverable);
        $this->assertTrue($result->contactEligible);
    }

    public function test_mobile_available_stale_gps_blocks_live_nearby_only(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            isMobile: true,
            gpsFresh: false,
            gpsFreshReason: 'stale_observation',
        ));

        $this->assertFalse($result->liveNearby);
        $this->assertSame('stale_observation', $result->liveNearbyReason);
        $this->assertTrue($result->discoverable);
        $this->assertTrue($result->contactEligible);
        $this->assertFalse($result->callAuthorized);
    }

    public function test_fixed_workshop_with_old_gps_not_live_nearby_but_discoverable(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            profileType: 'business',
            isMobile: false,
            gpsFresh: false,
            gpsFreshReason: 'stale_observation',
        ));

        $this->assertFalse($result->liveNearby);
        $this->assertTrue($result->discoverable);
        $this->assertTrue($result->contactEligible);
    }

    public function test_fixed_workshop_with_no_gps_still_contact_eligible(): void
    {
        $result = $this->evaluator->evaluate($this->baseContext(
            profileType: 'business',
            isMobile: false,
            gpsFresh: false,
            gpsFreshReason: 'no_observation',
        ));

        $this->assertFalse($result->liveNearby);
        $this->assertTrue($result->discoverable);
        $this->assertTrue($result->contactEligible);
    }

    /**
     * @param  list<array<string, mixed>>  $coverageRows
     */
    private function baseContext(
        string $accountStatus = 'active',
        string $onboardingState = 'discoverable',
        ?string $profileType = 'individual',
        bool $isAvailable = true,
        ?string $unavailableReason = null,
        ?int $requestedServiceCategoryId = 1,
        ?float $lat = 4.8156,
        ?float $lng = 7.0498,
        ?string $requestedNamedArea = null,
        ?array $coverageRows = null,
        bool $isMobile = false,
        bool $gpsFresh = false,
        ?string $gpsFreshReason = null,
        bool $hasFreshCallAuthorisation = false,
    ): ProviderContext {
        return new ProviderContext(
            providerId: 1,
            accountStatus: $accountStatus,
            onboardingState: $onboardingState,
            profileType: $profileType,
            isAvailable: $isAvailable,
            unavailableReason: $unavailableReason,
            requestedServiceCategoryId: $requestedServiceCategoryId,
            lat: $lat,
            lng: $lng,
            requestedNamedArea: $requestedNamedArea,
            coverageRows: $coverageRows ?? [$this->radiusRow(4.8156, 7.0498, 10000)],
            isMobile: $isMobile,
            gpsFresh: $gpsFresh,
            gpsFreshReason: $gpsFreshReason,
            hasFreshCallAuthorisation: $hasFreshCallAuthorisation,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function radiusRow(float $lat, float $lng, int $meters, ?int $serviceCategoryId = null): array
    {
        return [
            'id' => 1,
            'area_type' => 'radius',
            'service_category_id' => $serviceCategoryId,
            'centroid_lat' => $lat,
            'centroid_lng' => $lng,
            'radius_meters' => $meters,
            'polygon_json' => null,
            'named_area' => null,
            'is_active' => true,
        ];
    }

    /**
     * @param  list<array{lat: float, lng: float}>  $polygon
     * @return array<string, mixed>
     */
    private function polygonRow(array $polygon): array
    {
        return [
            'id' => 2,
            'area_type' => 'polygon',
            'service_category_id' => null,
            'centroid_lat' => 4.85,
            'centroid_lng' => 7.05,
            'radius_meters' => null,
            'polygon_json' => $polygon,
            'named_area' => null,
            'is_active' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function namedRow(string $name): array
    {
        return [
            'id' => 3,
            'area_type' => 'named_area',
            'service_category_id' => null,
            'centroid_lat' => null,
            'centroid_lng' => null,
            'radius_meters' => null,
            'polygon_json' => null,
            'named_area' => $name,
            'is_active' => true,
        ];
    }
}
