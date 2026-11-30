<?php

namespace App\Services;

use App\Services\Eligibility\EligibilityResult;
use App\Services\Eligibility\ProviderContext;
use App\Support\GeoMath;

/**
 * Pure eligibility evaluator for the five R31-D01 flags.
 *
 * R31-D01: PUBLIC_ELIGIBLE, DISCOVERABLE, LIVE_NEARBY, CONTACT_ELIGIBLE and
 * CALL_AUTHORIZED are distinct policy outcomes and must never be collapsed.
 */
class EligibilityEvaluator
{
    public const POLICY_VERSION = 'm5-eligibility-v1';

    /**
     * Evaluate the five distinct eligibility flags for a provider context.
     *
     * call_authorized is false in M4 and becomes a real check in M5.
     * It requires (a) contact_eligible=true AND (b) a fresh, unexpired,
     * unconsumed call_authorisation_attempts row bound to
     * (customer_user_id, provider_id, contact_reference_id, context).
     * The evaluator does NOT issue authorisations — it only reads them
     * via ProviderContext::$hasFreshCallAuthorisation.
     */
    public function evaluate(ProviderContext $ctx): EligibilityResult
    {
        $coverageMatch = $this->matchesCoverage($ctx);

        // --- public_eligible (PRD-P01, PRD-D02) ---
        $publicEligible = false;
        $publicReason = null;

        if ($ctx->accountStatus !== 'active') {
            $publicReason = $ctx->accountStatus === 'suspended'
                ? 'account_suspended'
                : ($ctx->accountStatus === 'closed'
                    ? 'account_closed'
                    : ($ctx->accountStatus === 'pending_closure'
                        ? 'account_pending_closure'
                        : 'account_inactive'));
        } elseif ($ctx->onboardingState !== 'discoverable') {
            // Decision 1B: only discoverable counts as public_eligible.
            $publicReason = 'onboarding_incomplete';
        } else {
            $publicEligible = true;
        }

        // --- discoverable ---
        // CLAR-03: unavailable providers remain discoverable but labelled.
        // CLAR-02: stale GPS must NOT disqualify discoverable.
        $discoverable = false;
        $discoverableReason = null;

        if (! $publicEligible) {
            $discoverableReason = $publicReason;
        } elseif ($ctx->onboardingState !== 'discoverable') {
            $discoverableReason = 'onboarding_incomplete';
        } elseif ($ctx->requireCoverageMatch && $this->activeCoverageRows($ctx) === []) {
            $discoverableReason = 'outside_declared_coverage';
        } elseif ($ctx->requireCoverageMatch && ! $this->offersRequestedService($ctx)) {
            // Category gate before geo — distinct from outside_declared_coverage.
            $discoverableReason = 'service_category_mismatch';
        } elseif ($ctx->requireCoverageMatch && ! $coverageMatch) {
            $discoverableReason = 'outside_declared_coverage';
        } else {
            $discoverable = true;
            if (! $ctx->isAvailable) {
                $discoverableReason = 'provider_unavailable';
            }
        }

        // --- live_nearby ---
        // discoverable AND available AND individual AND mobile AND gps_fresh.
        // CLAR-02: stale GPS disqualifies live_nearby only.
        $liveNearby = false;
        $liveNearbyReason = null;

        if (! $discoverable) {
            $liveNearbyReason = $discoverableReason ?? 'not_discoverable';
        } elseif (! $ctx->isAvailable) {
            $liveNearbyReason = 'provider_unavailable';
        } elseif ($ctx->profileType !== 'individual') {
            $liveNearbyReason = 'not_mobile_provider';
        } elseif (! $ctx->isMobile) {
            $liveNearbyReason = 'not_mobile_provider';
        } elseif (! $ctx->gpsFresh) {
            $liveNearbyReason = $ctx->gpsFreshReason ?? 'gps_not_fresh';
        } else {
            $liveNearby = true;
        }

        // --- contact_eligible (CLAR-03 / R17-D01) ---
        // CLAR-02: stale GPS must NOT disqualify contact_eligible.
        $contactEligible = false;
        $contactReason = null;

        if (! $discoverable) {
            $contactReason = $discoverableReason ?? 'not_discoverable';
        } elseif (! $ctx->isAvailable) {
            $contactReason = 'provider_unavailable';
        } elseif ($ctx->accountStatus !== 'active') {
            $contactReason = 'account_inactive';
        } else {
            $contactEligible = true;
        }

        // --- call_authorized (M5 real check; CLAR-02: GPS stale does not block) ---
        $callAuthorized = false;
        $callAuthorizedReason = null;

        if (! $contactEligible) {
            $callAuthorizedReason = $contactReason ?? 'not_contact_eligible';
        } elseif (! $ctx->hasFreshCallAuthorisation) {
            $callAuthorizedReason = 'call_auth_required';
        } else {
            $callAuthorized = true;
        }

        return new EligibilityResult(
            publicEligible: $publicEligible,
            discoverable: $discoverable,
            liveNearby: $liveNearby,
            contactEligible: $contactEligible,
            callAuthorized: $callAuthorized,
            coverageMatch: $coverageMatch,
            publicEligibleReason: $publicEligible ? null : $publicReason,
            discoverableReason: $discoverable ? ($ctx->isAvailable ? null : 'provider_unavailable') : $discoverableReason,
            liveNearbyReason: $liveNearby ? null : $liveNearbyReason,
            contactEligibleReason: $contactEligible ? null : $contactReason,
            callAuthorizedReason: $callAuthorized ? null : $callAuthorizedReason,
            policyVersion: self::POLICY_VERSION,
        );
    }

    /**
     * Declared coverage is AUTHORITATIVE per R32-D01. GPS never expands coverage.
     *
     * named_area: exact case-insensitive string match against requested_named_area.
     * Geocoding of named areas is deferred (ARCH-D07) — no write-time geocode.
     */
    private function matchesCoverage(ProviderContext $ctx): bool
    {
        $active = array_values(array_filter(
            $ctx->coverageRows,
            fn (array $row) => ($row['is_active'] ?? false) === true,
        ));

        if ($active === []) {
            return false;
        }

        foreach ($active as $row) {
            if (! $this->categoryMatches($row['service_category_id'] ?? null, $ctx->requestedServiceCategoryId)) {
                continue;
            }

            $type = $row['area_type'] ?? '';

            if ($type === 'radius') {
                if ($ctx->lat === null || $ctx->lng === null) {
                    continue;
                }
                if ($row['centroid_lat'] === null || $row['centroid_lng'] === null || $row['radius_meters'] === null) {
                    continue;
                }
                $distance = GeoMath::haversineMeters(
                    $ctx->lat,
                    $ctx->lng,
                    (float) $row['centroid_lat'],
                    (float) $row['centroid_lng'],
                );
                if ($distance <= (float) $row['radius_meters']) {
                    return true;
                }
            }

            if ($type === 'polygon') {
                if ($ctx->lat === null || $ctx->lng === null) {
                    continue;
                }
                $polygon = $row['polygon_json'] ?? null;
                if (! is_array($polygon) || $polygon === []) {
                    continue;
                }
                if (GeoMath::pointInPolygon($ctx->lat, $ctx->lng, $polygon)) {
                    return true;
                }
            }

            if ($type === 'named_area') {
                // ARCH-D07: named_area geocoding deferred; exact string match only.
                $declared = $row['named_area'] ?? null;
                $requested = $ctx->requestedNamedArea;
                if ($declared !== null && $requested !== null
                    && strcasecmp(trim($declared), trim($requested)) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * True when at least one active coverage row offers the requested service
     * (or any service when the customer passed null = "any").
     */
    private function offersRequestedService(ProviderContext $ctx): bool
    {
        // Null request = "any service" — category gate passes when any rows exist
        // (empty rows handled separately as outside_declared_coverage).
        if ($ctx->requestedServiceCategoryId === null) {
            return true;
        }

        foreach ($this->activeCoverageRows($ctx) as $row) {
            $coverageCategoryId = $row['service_category_id'] ?? null;
            if ($this->categoryMatches(
                $coverageCategoryId !== null ? (int) $coverageCategoryId : null,
                $ctx->requestedServiceCategoryId,
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activeCoverageRows(ProviderContext $ctx): array
    {
        return array_values(array_filter(
            $ctx->coverageRows,
            fn (array $row) => ($row['is_active'] ?? false) === true,
        ));
    }

    private function categoryMatches(?int $coverageCategoryId, ?int $requestedCategoryId): bool
    {
        // Customer intent "any service" (Recent Contacts / no category context).
        if ($requestedCategoryId === null) {
            return true;
        }

        // Admin "all services" coverage matches any requested category.
        if ($coverageCategoryId === null) {
            return true;
        }

        return $coverageCategoryId === $requestedCategoryId;
    }
}
