<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ProviderLocationObservation;
use App\Models\ProviderProfile;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ProviderLocationService
{
    public const MAX_SKEW_SECONDS = 60;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly EligibilityService $availability,
    ) {}

    /**
     * Append-only GPS observation. Server timestamp is authoritative.
     *
     * @return array{status: string, provider_id: int, freshness_seconds: int}
     */
    public function observe(
        User $actor,
        ProviderProfile $provider,
        float $lat,
        float $lng,
        ?int $accuracyMeters = null,
        ?CarbonInterface $clientCapturedAt = null,
    ): array {
        if (! is_finite($lat) || ! is_finite($lng)) {
            throw new ApiException('invalid_coordinates', 'lat/lng must be finite numbers.', 422);
        }
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new ApiException('invalid_coordinates', 'lat/lng out of range.', 422);
        }

        return DB::transaction(function () use ($actor, $provider, $lat, $lng, $accuracyMeters, $clientCapturedAt) {
            $provider = ProviderProfile::query()->whereKey($provider->id)->lockForUpdate()->firstOrFail();

            $availability = $this->availability->evaluateAvailability($provider, lockForUpdate: true);
            if (! $availability['is_available']) {
                throw new ApiException('provider_not_available', 'Live location requires an available provider.', 422);
            }

            if ($provider->profile_type !== 'individual' || ! $provider->is_mobile) {
                throw new ApiException(
                    'not_mobile_provider',
                    'Only mobile individual providers may post live location.',
                    422,
                );
            }

            $now = now();
            if ($clientCapturedAt !== null) {
                $skew = abs($clientCapturedAt->diffInSeconds($now, false));
                if ($skew > self::MAX_SKEW_SECONDS) {
                    throw new ApiException(
                        'client_clock_skew',
                        'Client captured_at diverges from server time by more than 60 seconds.',
                        422,
                    );
                }
            }

            // Server timestamp is authoritative (client captured_at is skew-checked only).
            $capturedAt = $now;

            ProviderLocationObservation::query()->create([
                'provider_id' => $provider->id,
                'lat' => $lat,
                'lng' => $lng,
                'accuracy_meters' => $accuracyMeters,
                'captured_at' => $capturedAt,
                'created_at' => $now,
            ]);

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'provider_location_observed',
                targetType: $provider,
                targetId: $provider->id,
                reason: 'location_ping',
                metadata: [
                    'provider_id' => $provider->id,
                    // Never precise lat/lng — coarse bucket only.
                    'coarse_bucket' => $this->coarseBucket($lat, $lng),
                ],
            );

            return [
                'status' => 'observed',
                'provider_id' => $provider->id,
                'freshness_seconds' => 0,
            ];
        });
    }

    /**
     * Coarse geographic bucket for audit (no precise coordinates).
     */
    private function coarseBucket(float $lat, float $lng): string
    {
        $latBucket = round($lat, 1);
        $lngBucket = round($lng, 1);

        return 'bucket_'.$latBucket.'_'.$lngBucket;
    }
}
