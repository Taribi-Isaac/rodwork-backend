<?php

namespace App\Services;

use App\Models\FeaturedPromotion;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Services\Eligibility\ProviderContext;
use App\Support\GeoMath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Read-only discovery over declared coverage + EligibilityEvaluator.
 * Decision 4B: bounding-box SQL pre-filter, then per-candidate evaluate().
 */
class DiscoveryQuery
{
    public function __construct(
        private readonly EligibilityEvaluator $evaluator,
        private readonly EligibilityService $availability,
        private readonly GpsFreshnessService $gpsFreshness,
        private readonly BlockService $blocks,
    ) {}

    /**
     * @return array{
     *   data: list<array{
     *     provider_id: int,
     *     display_name: string|null,
     *     approximate_distance_km: float|null,
     *     is_live_nearby: bool,
     *     availability_label: string,
     *     coverage_label: string,
     *     is_premium: bool,
     *     is_sponsored: bool
     *   }>,
     *   next_cursor: int|null,
     *   sql: string
     * }
     */
    public function search(
        ?int $serviceCategoryId,
        float $lat,
        float $lng,
        float $radiusKm = 25.0,
        int $limit = 20,
        ?string $namedArea = null,
        ?int $cursor = null,
        ?string $q = null,
        ?int $viewerUserId = null,
    ): array {
        $radiusKm = max(0.1, min(50.0, $radiusKm));
        $limit = max(1, min(50, $limit));
        $box = GeoMath::boundingBox($lat, $lng, $radiusKm);

        // q → category id set (OR). When both q and service_category_id are set,
        // intersect (AND). Empty set after resolution ⇒ empty results (200).
        $categoryFilterIds = $this->resolveCategoryFilterIds($q, $serviceCategoryId);
        if ($categoryFilterIds !== null && $categoryFilterIds === []) {
            return [
                'data' => [],
                'next_cursor' => null,
                'sql' => '/* q matched no categories */',
            ];
        }

        $blockedProviderIds = $viewerUserId !== null
            ? $this->blocks->blockedProviderIdsForCustomer($viewerUserId)
            : [];

        return DB::transaction(function () use (
            $serviceCategoryId,
            $lat,
            $lng,
            $radiusKm,
            $limit,
            $namedArea,
            $cursor,
            $box,
            $categoryFilterIds,
            $blockedProviderIds,
        ) {
            $query = ProviderCoverageArea::query()
                ->select('provider_coverage_areas.*')
                ->where('provider_coverage_areas.is_active', true)
                ->where(function ($q) use ($box, $namedArea) {
                    $q->where(function ($geo) use ($box) {
                        $geo->whereIn('area_type', ['radius', 'polygon'])
                            ->whereNotNull('centroid_lat')
                            ->whereNotNull('centroid_lng')
                            ->whereBetween('centroid_lat', [$box['minLat'], $box['maxLat']])
                            ->whereBetween('centroid_lng', [$box['minLng'], $box['maxLng']]);
                    });

                    if ($namedArea !== null && $namedArea !== '') {
                        $q->orWhere(function ($named) use ($namedArea) {
                            $named->where('area_type', 'named_area')
                                ->whereRaw('LOWER(named_area) = ?', [mb_strtolower(trim($namedArea))]);
                        });
                    }
                });

            if ($blockedProviderIds !== []) {
                $query->whereNotIn('provider_coverage_areas.provider_id', $blockedProviderIds);
            }

            if ($categoryFilterIds !== null) {
                $query->where(function ($q) use ($categoryFilterIds) {
                    $q->whereNull('service_category_id')
                        ->orWhereIn('service_category_id', $categoryFilterIds);
                });
            } elseif ($serviceCategoryId !== null) {
                $query->where(function ($q) use ($serviceCategoryId) {
                    $q->whereNull('service_category_id')
                        ->orWhere('service_category_id', $serviceCategoryId);
                });
            }

            // Bound candidate providers; cursor pages by provider_id ascending.
            $providerIdsQuery = (clone $query)
                ->select('provider_id')
                ->distinct()
                ->orderBy('provider_id');

            if ($cursor !== null) {
                $providerIdsQuery->where('provider_id', '>', $cursor);
            }

            // Capture SQL for review (Decision 4B bbox pre-filter) before execution.
            $sql = $providerIdsQuery->toRawSql();

            $providerIds = (clone $providerIdsQuery)
                ->limit($limit + 1)
                ->pluck('provider_id')
                ->all();

            $hasMore = count($providerIds) > $limit;
            if ($hasMore) {
                array_pop($providerIds);
            }

            if ($providerIds === []) {
                $sponsoredOnly = $this->sponsoredResults(
                    categoryFilterIds: $categoryFilterIds,
                    serviceCategoryId: $serviceCategoryId,
                    lat: $lat,
                    lng: $lng,
                    namedArea: $namedArea,
                    blockedProviderIds: $blockedProviderIds,
                );

                return [
                    'data' => $sponsoredOnly,
                    'next_cursor' => null,
                    'sql' => $sql,
                ];
            }

            $providers = ProviderProfile::query()
                ->with(['user', 'availability'])
                ->whereIn('id', $providerIds)
                ->get()
                ->keyBy('id');

            $coverageByProvider = ProviderCoverageArea::query()
                ->whereIn('provider_id', $providerIds)
                ->where('is_active', true)
                ->get()
                ->groupBy('provider_id');

            $latestGpsByProvider = $this->gpsFreshness->latestObservationsFor($providerIds);

            $results = [];
            foreach ($providerIds as $providerId) {
                /** @var ProviderProfile|null $provider */
                $provider = $providers->get($providerId);
                if ($provider === null || $provider->user === null) {
                    continue;
                }

                /** @var Collection<int, ProviderCoverageArea> $rows */
                $rows = $coverageByProvider->get($providerId, collect());

                $coveragePayload = $rows->map(fn (ProviderCoverageArea $row) => [
                    'id' => $row->id,
                    'area_type' => $row->area_type,
                    'service_category_id' => $row->service_category_id,
                    'centroid_lat' => $row->centroid_lat !== null ? (float) $row->centroid_lat : null,
                    'centroid_lng' => $row->centroid_lng !== null ? (float) $row->centroid_lng : null,
                    'radius_meters' => $row->radius_meters,
                    'polygon_json' => $row->polygon_json,
                    'named_area' => $row->named_area,
                    'is_active' => $row->is_active,
                ])->values()->all();

                $availability = $this->availability->evaluateAvailability($provider);
                $gps = $this->gpsFreshness->freshnessFromObservation(
                    $latestGpsByProvider->get($providerId),
                );

                // Eligibility categoryMatches requires a requested id when coverage
                // rows are category-scoped. When `q` resolved a category set, pick
                // an id that intersects this provider's active coverage so geo
                // matching still runs under the same evaluator rules.
                $requestedCategoryId = $this->requestedCategoryForEligibility(
                    $rows,
                    $categoryFilterIds,
                    $serviceCategoryId,
                );

                $ctx = new ProviderContext(
                    providerId: $provider->id,
                    accountStatus: $provider->user->account_status,
                    onboardingState: $provider->onboarding_state,
                    profileType: $provider->profile_type,
                    isAvailable: $availability['is_available'],
                    unavailableReason: $availability['reason_code'],
                    requestedServiceCategoryId: $requestedCategoryId,
                    lat: $lat,
                    lng: $lng,
                    requestedNamedArea: $namedArea,
                    coverageRows: $coveragePayload,
                    isMobile: (bool) $provider->is_mobile,
                    gpsFresh: $gps['fresh'],
                    gpsFreshReason: $gps['reason_code'],
                    hasFreshCallAuthorisation: false,
                );

                $eligibility = $this->evaluator->evaluate($ctx);

                // Keep discoverable providers, including discoverable-but-unavailable.
                if (! $eligibility->discoverable) {
                    continue;
                }

                $distance = $this->approximateDistanceForProvider($lat, $lng, $rows, $namedArea);

                $results[] = [
                    'provider_id' => $provider->id,
                    'display_name' => $provider->display_name,
                    'approximate_distance_km' => $distance,
                    'is_live_nearby' => $eligibility->liveNearby,
                    'availability_label' => $availability['label'],
                    'coverage_label' => $this->coverageLabel($rows),
                    // Visual badge only — PRD-M02: Premium must NOT alter organic rank.
                    'is_premium' => $provider->isPremiumActive(),
                    'is_sponsored' => false,
                    'profile_photo_url' => $this->photoUrl($provider->profile_photo_path),
                ];
            }

            // Organic rank remains distance-only (no Premium boost).
            usort($results, function (array $a, array $b) {
                $da = $a['approximate_distance_km'] ?? PHP_FLOAT_MAX;
                $db = $b['approximate_distance_km'] ?? PHP_FLOAT_MAX;

                return $da <=> $db;
            });

            $sponsored = $this->sponsoredResults(
                categoryFilterIds: $categoryFilterIds,
                serviceCategoryId: $serviceCategoryId,
                lat: $lat,
                lng: $lng,
                namedArea: $namedArea,
                blockedProviderIds: $blockedProviderIds,
            );
            $sponsoredIds = array_map(
                static fn (array $row): int => (int) $row['provider_id'],
                $sponsored,
            );

            // PRD-M03: Sponsored slots at top; remove those providers from organic list.
            $organic = array_values(array_filter(
                $results,
                static fn (array $row): bool => ! in_array((int) $row['provider_id'], $sponsoredIds, true),
            ));

            $nextCursor = $hasMore ? (int) end($providerIds) : null;

            return [
                'data' => array_values(array_merge($sponsored, $organic)),
                'next_cursor' => $nextCursor,
                'sql' => $sql,
            ];
        });
    }

    /**
     * @param  list<int>|null  $categoryFilterIds
     * @param  list<int>  $blockedProviderIds
     * @return list<array{
     *   provider_id: int,
     *   display_name: string|null,
     *   approximate_distance_km: float|null,
     *   is_live_nearby: bool,
     *   availability_label: string,
     *   coverage_label: string,
     *   is_premium: bool,
     *   is_sponsored: bool
     * }>
     */
    private function sponsoredResults(
        ?array $categoryFilterIds,
        ?int $serviceCategoryId,
        float $lat,
        float $lng,
        ?string $namedArea,
        array $blockedProviderIds,
    ): array {
        $promoQuery = FeaturedPromotion::query()
            ->currentlyActive()
            ->with(['provider.user', 'provider.availability']);

        if ($categoryFilterIds !== null) {
            $promoQuery->where(function ($q) use ($categoryFilterIds) {
                $q->whereNull('service_category_id')
                    ->orWhereIn('service_category_id', $categoryFilterIds);
            });
        } elseif ($serviceCategoryId !== null) {
            $promoQuery->where(function ($q) use ($serviceCategoryId) {
                $q->whereNull('service_category_id')
                    ->orWhere('service_category_id', $serviceCategoryId);
            });
        }

        if ($blockedProviderIds !== []) {
            $promoQuery->whereNotIn('provider_id', $blockedProviderIds);
        }

        $promotions = $promoQuery
            ->orderBy('ends_at')
            ->get()
            ->unique('provider_id')
            ->values();

        if ($promotions->isEmpty()) {
            return [];
        }

        $providerIds = $promotions->pluck('provider_id')->all();
        $coverageByProvider = ProviderCoverageArea::query()
            ->whereIn('provider_id', $providerIds)
            ->where('is_active', true)
            ->get()
            ->groupBy('provider_id');
        $latestGpsByProvider = $this->gpsFreshness->latestObservationsFor($providerIds);

        $sponsored = [];
        foreach ($promotions as $promotion) {
            $provider = $promotion->provider;
            if ($provider === null || $provider->user === null) {
                continue;
            }

            /** @var Collection<int, ProviderCoverageArea> $rows */
            $rows = $coverageByProvider->get($provider->id, collect());
            $coveragePayload = $rows->map(fn (ProviderCoverageArea $row) => [
                'id' => $row->id,
                'area_type' => $row->area_type,
                'service_category_id' => $row->service_category_id,
                'centroid_lat' => $row->centroid_lat !== null ? (float) $row->centroid_lat : null,
                'centroid_lng' => $row->centroid_lng !== null ? (float) $row->centroid_lng : null,
                'radius_meters' => $row->radius_meters,
                'polygon_json' => $row->polygon_json,
                'named_area' => $row->named_area,
                'is_active' => $row->is_active,
            ])->values()->all();

            $availability = $this->availability->evaluateAvailability($provider);
            $gps = $this->gpsFreshness->freshnessFromObservation(
                $latestGpsByProvider->get($provider->id),
            );
            $requestedCategoryId = $this->requestedCategoryForEligibility(
                $rows,
                $categoryFilterIds,
                $serviceCategoryId,
            );

            $ctx = new ProviderContext(
                providerId: $provider->id,
                accountStatus: $provider->user->account_status,
                onboardingState: $provider->onboarding_state,
                profileType: $provider->profile_type,
                isAvailable: $availability['is_available'],
                unavailableReason: $availability['reason_code'],
                requestedServiceCategoryId: $requestedCategoryId,
                lat: $lat,
                lng: $lng,
                requestedNamedArea: $namedArea,
                coverageRows: $coveragePayload,
                isMobile: (bool) $provider->is_mobile,
                gpsFresh: $gps['fresh'],
                gpsFreshReason: $gps['reason_code'],
                hasFreshCallAuthorisation: false,
            );

            $eligibility = $this->evaluator->evaluate($ctx);
            if (! $eligibility->discoverable) {
                continue;
            }

            $sponsored[] = [
                'provider_id' => $provider->id,
                'display_name' => $provider->display_name,
                'approximate_distance_km' => $this->approximateDistanceForProvider($lat, $lng, $rows, $namedArea),
                'is_live_nearby' => $eligibility->liveNearby,
                'availability_label' => $availability['label'],
                'coverage_label' => $this->coverageLabel($rows),
                'is_premium' => $provider->isPremiumActive(),
                'is_sponsored' => true,
                'profile_photo_url' => $this->photoUrl($provider->profile_photo_path),
            ];
        }

        return $sponsored;
    }

    private function photoUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    /**
     * @param  Collection<int, ProviderCoverageArea>  $rows
     * @param  list<int>|null  $categoryFilterIds
     */
    private function requestedCategoryForEligibility(
        Collection $rows,
        ?array $categoryFilterIds,
        ?int $serviceCategoryId,
    ): ?int {
        if ($categoryFilterIds === null) {
            return $serviceCategoryId;
        }

        if ($serviceCategoryId !== null && in_array($serviceCategoryId, $categoryFilterIds, true)) {
            return $serviceCategoryId;
        }

        foreach ($rows as $row) {
            if (! $row->is_active) {
                continue;
            }
            $cid = $row->service_category_id;
            if ($cid === null) {
                return $categoryFilterIds[0] ?? null;
            }
            if (in_array((int) $cid, $categoryFilterIds, true)) {
                return (int) $cid;
            }
        }

        return $serviceCategoryId;
    }

    /**
     * Resolve category filter from free-text q (OR match) optionally AND-narrowed
     * by an explicit service_category_id.
     *
     * @return list<int>|null  null = no q filter; [] = no matches / empty intersection
     */
    private function resolveCategoryFilterIds(?string $q, ?int $serviceCategoryId): ?array
    {
        if ($q === null) {
            return null;
        }

        $matched = $this->matchCategoryIdsByQuery($q);

        if ($serviceCategoryId !== null) {
            return array_values(array_intersect($matched, [$serviceCategoryId]));
        }

        return $matched;
    }

    /**
     * Case-insensitive exact match on category name or synonym term.
     *
     * @return list<int>
     */
    private function matchCategoryIdsByQuery(string $q): array
    {
        $needle = mb_strtolower($q);

        return ServiceCategory::query()
            ->where('is_active', true)
            ->where(function ($query) use ($needle) {
                $query->whereRaw('LOWER(name) = ?', [$needle])
                    ->orWhereHas('synonyms', function ($syn) use ($needle) {
                        $syn->whereRaw('LOWER(term) = ?', [$needle]);
                    });
            })
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, ProviderCoverageArea>  $rows
     */
    private function approximateDistanceForProvider(
        float $lat,
        float $lng,
        Collection $rows,
        ?string $namedArea,
    ): ?float {
        $best = null;

        foreach ($rows as $row) {
            if ($row->area_type === 'named_area') {
                if ($namedArea !== null && $row->named_area !== null
                    && strcasecmp(trim($row->named_area), trim($namedArea)) === 0) {
                    // No coordinates for named areas (ARCH-D07) — distance unknown.
                    continue;
                }

                continue;
            }

            if ($row->centroid_lat === null || $row->centroid_lng === null) {
                continue;
            }

            $km = GeoMath::approximateDistanceKm(
                $lat,
                $lng,
                (float) $row->centroid_lat,
                (float) $row->centroid_lng,
            );
            $best = $best === null ? $km : min($best, $km);
        }

        return $best;
    }

    /**
     * @param  Collection<int, ProviderCoverageArea>  $rows
     */
    private function coverageLabel(Collection $rows): string
    {
        // Plain-language only — never return raw area_type enum names.
        $allServices = $rows->contains(fn (ProviderCoverageArea $r) => $r->service_category_id === null);
        $types = $rows->pluck('area_type')->unique()->values();

        if ($types->contains('named_area')) {
            $name = $rows->firstWhere('area_type', 'named_area')?->named_area;

            return $name ? 'Covers '.$name : 'Serves this area';
        }

        if ($allServices) {
            return 'Covers all services';
        }

        if ($types->contains('radius') || $types->contains('polygon')) {
            return 'Serves this area';
        }

        return 'Serves this area';
    }
}
