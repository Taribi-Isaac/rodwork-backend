<?php

namespace App\Services;

use App\Models\ProviderLocationObservation;
use App\Models\ProviderProfile;
use Carbon\CarbonInterface;

/**
 * Read-only GPS freshness (RS-02, PRD-L01, CLAR-02).
 * Reads provider_location_observations ONLY — never writes.
 */
class GpsFreshnessService
{
    public const FRESH_SECONDS = 900; // 15 minutes inclusive

    /**
     * @return array{fresh: bool, age_seconds: int|null, reason_code: string|null}
     */
    public function freshnessState(ProviderProfile $provider, ?CarbonInterface $now = null): array
    {
        $now = $now ?? now();

        $latest = ProviderLocationObservation::query()
            ->where('provider_id', $provider->id)
            ->orderByDesc('captured_at')
            ->orderByDesc('id')
            ->first();

        if ($latest === null) {
            return [
                'fresh' => false,
                'age_seconds' => null,
                'reason_code' => 'no_observation',
            ];
        }

        $age = (int) $latest->captured_at->diffInSeconds($now, false);
        if ($age < 0) {
            $age = 0;
        }

        if ($age <= self::FRESH_SECONDS) {
            return [
                'fresh' => true,
                'age_seconds' => $age,
                'reason_code' => null,
            ];
        }

        return [
            'fresh' => false,
            'age_seconds' => $age,
            'reason_code' => 'stale_observation',
        ];
    }
}
