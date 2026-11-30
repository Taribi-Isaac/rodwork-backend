<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use Illuminate\Support\Facades\DB;

class ProviderServiceSyncService
{
    public const MIN = 1;

    public const MAX = 5;

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Replace service-specific coverage rows (preserve null "all services" rows).
     *
     * @param  list<int|string>  $rawIds
     * @return list<int>
     */
    public function sync(ProviderProfile $profile, array $rawIds, int $actorUserId): array
    {
        $ids = $this->normalizeAndValidate($rawIds);

        return DB::transaction(function () use ($profile, $ids, $actorUserId) {
            $template = ProviderCoverageArea::query()
                ->where('provider_id', $profile->id)
                ->where('is_active', true)
                ->orderByDesc('id')
                ->first();

            ProviderCoverageArea::query()
                ->where('provider_id', $profile->id)
                ->whereNotNull('service_category_id')
                ->delete();

            $created = [];
            foreach ($ids as $categoryId) {
                $area = ProviderCoverageArea::query()->create([
                    'provider_id' => $profile->id,
                    'service_category_id' => $categoryId,
                    'area_type' => $template?->area_type ?? 'radius',
                    'centroid_lat' => $template?->centroid_lat,
                    'centroid_lng' => $template?->centroid_lng,
                    'radius_meters' => $template?->radius_meters,
                    'polygon_json' => $template?->polygon_json,
                    'named_area' => $template?->named_area,
                    'is_active' => true,
                ]);
                $created[] = $area->id;
            }

            $this->auditLogger->write(
                actorUserId: $actorUserId,
                action: 'provider.services_synced',
                targetType: $profile,
                targetId: $profile->id,
                reason: 'service_categories',
                metadata: [
                    'service_category_ids' => $ids,
                    'coverage_ids' => $created,
                ],
            );

            return $ids;
        });
    }

    /**
     * @param  list<int|string>  $rawIds
     * @return list<int>
     */
    public function normalizeAndValidate(array $rawIds): array
    {
        $ids = [];
        foreach ($rawIds as $raw) {
            if (! is_numeric($raw)) {
                throw new ApiException(
                    'invalid_service_category',
                    'Each service must be a valid category id.',
                    422,
                );
            }
            $ids[] = (int) $raw;
        }
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            throw new ApiException(
                'services_required',
                'Select at least one service you offer.',
                422,
            );
        }

        if (count($ids) > self::MAX) {
            throw new ApiException(
                'too_many_services',
                'You can offer at most '.self::MAX.' services.',
                422,
            );
        }

        $found = ServiceCategory::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($found) !== count($ids)) {
            throw new ApiException(
                'invalid_service_category',
                'One or more selected services are invalid.',
                422,
            );
        }

        return $ids;
    }

    /**
     * Active specific service category ids for a provider (excludes null/all).
     *
     * @return list<int>
     */
    public function currentIds(ProviderProfile $profile): array
    {
        return ProviderCoverageArea::query()
            ->where('provider_id', $profile->id)
            ->where('is_active', true)
            ->whereNotNull('service_category_id')
            ->orderBy('service_category_id')
            ->pluck('service_category_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
