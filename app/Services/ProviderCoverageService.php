<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Support\GeoMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProviderCoverageService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, ProviderProfile $provider, array $data): ProviderCoverageArea
    {
        $normalized = $this->normalizeAndValidate($data);

        return DB::transaction(function () use ($actor, $provider, $normalized) {
            // Upsert active radius so concurrent GET→POST races cannot create duplicates.
            // Multi-service: apply the same radius/centroid to every specific-service row.
            if ($normalized['area_type'] === 'radius'
                && ! array_key_exists('service_category_id', $normalized)
            ) {
                $specific = ProviderCoverageArea::query()
                    ->where('provider_id', $provider->id)
                    ->where('area_type', 'radius')
                    ->where('is_active', true)
                    ->whereNotNull('service_category_id')
                    ->lockForUpdate()
                    ->get();

                if ($specific->isNotEmpty()) {
                    foreach ($specific as $row) {
                        $row->forceFill([
                            'centroid_lat' => $normalized['centroid_lat'],
                            'centroid_lng' => $normalized['centroid_lng'],
                            'radius_meters' => $normalized['radius_meters'],
                        ])->save();
                    }
                    $first = $specific->first();
                    Log::info('Provider coverage radius applied to service rows', [
                        'provider_id' => $provider->id,
                        'coverage_count' => $specific->count(),
                        'radius_meters' => $normalized['radius_meters'],
                    ]);
                    $this->auditLogger->write(
                        actorUserId: $actor->id,
                        action: 'coverage.updated',
                        targetType: $first,
                        targetId: $first->id,
                        reason: 'upsert_create_multi',
                        metadata: [
                            'provider_id' => $provider->id,
                            'updated_ids' => $specific->pluck('id')->all(),
                        ],
                    );

                    return $first->refresh();
                }

                $existing = ProviderCoverageArea::query()
                    ->where('provider_id', $provider->id)
                    ->where('area_type', 'radius')
                    ->where('is_active', true)
                    ->whereNull('service_category_id')
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $existing->forceFill($normalized)->save();
                    Log::info('Provider coverage radius upserted', [
                        'provider_id' => $provider->id,
                        'coverage_id' => $existing->id,
                        'radius_meters' => $existing->radius_meters,
                        'centroid_lat' => $existing->centroid_lat,
                        'centroid_lng' => $existing->centroid_lng,
                    ]);

                    $this->auditLogger->write(
                        actorUserId: $actor->id,
                        action: 'coverage.updated',
                        targetType: $existing,
                        targetId: $existing->id,
                        reason: 'upsert_create',
                        metadata: ['provider_id' => $provider->id, 'area_type' => $existing->area_type],
                    );

                    return $existing->refresh();
                }
            } elseif ($normalized['area_type'] === 'radius') {
                $existing = ProviderCoverageArea::query()
                    ->where('provider_id', $provider->id)
                    ->where('area_type', 'radius')
                    ->where('is_active', true)
                    ->where('service_category_id', $normalized['service_category_id'] ?? null)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $existing->forceFill($normalized)->save();
                    $this->auditLogger->write(
                        actorUserId: $actor->id,
                        action: 'coverage.updated',
                        targetType: $existing,
                        targetId: $existing->id,
                        reason: 'upsert_create',
                        metadata: ['provider_id' => $provider->id, 'area_type' => $existing->area_type],
                    );

                    return $existing->refresh();
                }
            }

            $area = ProviderCoverageArea::query()->create([
                ...$normalized,
                'provider_id' => $provider->id,
                'is_active' => true,
            ]);

            Log::info('Provider coverage created', [
                'provider_id' => $provider->id,
                'coverage_id' => $area->id,
                'area_type' => $area->area_type,
                'radius_meters' => $area->radius_meters,
                'centroid_lat' => $area->centroid_lat,
                'centroid_lng' => $area->centroid_lng,
            ]);

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'coverage.created',
                targetType: $area,
                targetId: $area->id,
                reason: 'create',
                metadata: ['provider_id' => $provider->id, 'area_type' => $area->area_type],
            );

            return $area;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, ProviderCoverageArea $area, array $data): ProviderCoverageArea
    {
        $type = $data['area_type'] ?? $area->area_type;

        // Rebuild shape payload for the target type so prior shape fields cannot mix in.
        $merged = [
            'service_category_id' => array_key_exists('service_category_id', $data)
                ? $data['service_category_id']
                : $area->service_category_id,
            'area_type' => $type,
        ];

        if ($type === 'radius') {
            $merged['centroid_lat'] = $data['centroid_lat'] ?? $area->centroid_lat;
            $merged['centroid_lng'] = $data['centroid_lng'] ?? $area->centroid_lng;
            $merged['radius_meters'] = $data['radius_meters'] ?? $area->radius_meters;
            if (array_key_exists('polygon_json', $data) && $data['polygon_json'] !== null) {
                $merged['polygon_json'] = $data['polygon_json'];
            }
            if (array_key_exists('named_area', $data) && filled($data['named_area'])) {
                $merged['named_area'] = $data['named_area'];
            }
        } elseif ($type === 'polygon') {
            $merged['polygon_json'] = $data['polygon_json'] ?? $area->polygon_json;
            if (isset($data['centroid_lat']) || isset($data['centroid_lng']) || isset($data['radius_meters'])) {
                $merged['centroid_lat'] = $data['centroid_lat'] ?? null;
                $merged['centroid_lng'] = $data['centroid_lng'] ?? null;
                $merged['radius_meters'] = $data['radius_meters'] ?? null;
            }
            if (array_key_exists('named_area', $data) && filled($data['named_area'])) {
                $merged['named_area'] = $data['named_area'];
            }
        } else {
            $merged['named_area'] = $data['named_area'] ?? $area->named_area;
            if (isset($data['centroid_lat']) || isset($data['centroid_lng']) || isset($data['radius_meters'])) {
                $merged['centroid_lat'] = $data['centroid_lat'] ?? null;
                $merged['centroid_lng'] = $data['centroid_lng'] ?? null;
                $merged['radius_meters'] = $data['radius_meters'] ?? null;
            }
            if (array_key_exists('polygon_json', $data) && $data['polygon_json'] !== null) {
                $merged['polygon_json'] = $data['polygon_json'];
            }
        }

        $normalized = $this->normalizeAndValidate($merged);

        return DB::transaction(function () use ($actor, $area, $normalized) {
            $area = ProviderCoverageArea::query()->whereKey($area->id)->lockForUpdate()->firstOrFail();
            $area->forceFill($normalized)->save();

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'coverage.updated',
                targetType: $area,
                targetId: $area->id,
                reason: 'update',
                metadata: ['area_type' => $area->area_type],
            );

            return $area->refresh();
        });
    }

    public function deactivate(User $actor, ProviderCoverageArea $area): ProviderCoverageArea
    {
        return DB::transaction(function () use ($actor, $area) {
            $area = ProviderCoverageArea::query()->whereKey($area->id)->lockForUpdate()->firstOrFail();
            $area->forceFill(['is_active' => false])->save();

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'coverage.deactivated',
                targetType: $area,
                targetId: $area->id,
                reason: 'soft_deactivate',
                metadata: ['provider_id' => $area->provider_id],
            );

            return $area->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeAndValidate(array $data): array
    {
        $type = $data['area_type'] ?? null;
        if (! in_array($type, ['radius', 'polygon', 'named_area'], true)) {
            throw new ApiException('invalid_area_type', 'area_type must be radius, polygon, or named_area.', 422);
        }

        $hasRadiusFields = isset($data['centroid_lat']) || isset($data['centroid_lng']) || isset($data['radius_meters']);
        $hasPolygon = array_key_exists('polygon_json', $data) && $data['polygon_json'] !== null;
        $hasNamed = array_key_exists('named_area', $data) && filled($data['named_area'] ?? null);

        $shapeCount = (int) ($type === 'radius') + (int) ($type === 'polygon') + (int) ($type === 'named_area');
        if ($shapeCount !== 1) {
            throw new ApiException('mixed_shapes', 'Exactly one area_type must be selected.', 422);
        }

        // Reject mixed shapes: fields from other types must not be present together with the chosen type.
        if ($type === 'radius') {
            if ($hasPolygon || $hasNamed) {
                throw new ApiException('mixed_shapes', 'Radius coverage cannot include polygon_json or named_area.', 422);
            }
            if (! isset($data['centroid_lat'], $data['centroid_lng'], $data['radius_meters'])) {
                throw new ApiException('coverage_incomplete', 'Radius coverage requires centroid_lat, centroid_lng, and radius_meters.', 422);
            }

            return [
                'service_category_id' => $data['service_category_id'] ?? null,
                'area_type' => 'radius',
                'centroid_lat' => $data['centroid_lat'],
                'centroid_lng' => $data['centroid_lng'],
                'radius_meters' => (int) $data['radius_meters'],
                'polygon_json' => null,
                'named_area' => null,
            ];
        }

        if ($type === 'polygon') {
            // Centroid lat/lng are allowed (Decision 4B bbox); radius_meters is not.
            if (isset($data['radius_meters']) || $hasNamed) {
                throw new ApiException('mixed_shapes', 'Polygon coverage cannot include radius_meters or named_area.', 422);
            }
            if (! $hasPolygon || ! is_array($data['polygon_json'])) {
                throw new ApiException('coverage_incomplete', 'Polygon coverage requires polygon_json.', 422);
            }

            $centroid = GeoMath::polygonCentroid($data['polygon_json']);
            if ($centroid === null) {
                throw new ApiException('coverage_incomplete', 'Polygon coverage requires valid vertices.', 422);
            }

            return [
                'service_category_id' => $data['service_category_id'] ?? null,
                'area_type' => 'polygon',
                // Store centroid at write time for bounding-box pre-filter (Decision 4B).
                'centroid_lat' => $centroid['lat'],
                'centroid_lng' => $centroid['lng'],
                'radius_meters' => null,
                'polygon_json' => $data['polygon_json'],
                'named_area' => null,
            ];
        }

        // named_area
        if ($hasRadiusFields || $hasPolygon) {
            throw new ApiException('mixed_shapes', 'Named-area coverage cannot include radius or polygon fields.', 422);
        }
        if (! $hasNamed) {
            throw new ApiException('coverage_incomplete', 'Named-area coverage requires named_area.', 422);
        }

        return [
            'service_category_id' => $data['service_category_id'] ?? null,
            'area_type' => 'named_area',
            'centroid_lat' => null,
            'centroid_lng' => null,
            'radius_meters' => null,
            'polygon_json' => null,
            'named_area' => $data['named_area'],
        ];
    }
}
