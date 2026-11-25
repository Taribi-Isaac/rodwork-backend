<?php

namespace App\Services;

use App\Models\ProviderAvailability;
use App\Models\ProviderProfile;

/**
 * Read-only eligibility helpers.
 *
 * evaluateAvailability() is a COMPONENT used by the full EligibilityEvaluator,
 * not a standalone gate. R31-D01: model PUBLIC_ELIGIBLE, DISCOVERABLE,
 * LIVE_NEARBY, CONTACT_ELIGIBLE and CALL_AUTHORIZED as distinct policy
 * outcomes — never collapse them into a single boolean.
 *
 * Do not insert eligibility_states rows from this helper; evaluation logs
 * belong to explicit write paths (e.g. markDiscoverable).
 */
class EligibilityService
{
    /**
     * Component input for availability labelling — not a discovery gate.
     *
     * Default (no row) = offline with the offline label.
     *
     * In M5 and later, the call-auth path MUST read availability fresh from DB
     * inside the call-auth transaction — do not reuse a cached availability
     * snapshot from discovery.
     *
     * @return array{is_available: bool, reason_code: ?string, label: string}
     */
    public function evaluateAvailability(ProviderProfile $provider, bool $lockForUpdate = false): array
    {
        $labels = config('availability_labels', []);

        if ($lockForUpdate) {
            $row = ProviderAvailability::query()
                ->where('provider_id', $provider->id)
                ->lockForUpdate()
                ->first();
        } elseif ($provider->relationLoaded('availability')) {
            $row = $provider->availability;
        } else {
            $row = ProviderAvailability::query()->where('provider_id', $provider->id)->first();
        }

        if ($row === null) {
            // Default (no row) = offline with the offline label.
            return [
                'is_available' => false,
                'reason_code' => 'offline',
                'label' => $labels['offline'] ?? 'Unavailable — provider offline',
            ];
        }

        return [
            'is_available' => $row->is_available,
            'reason_code' => $row->is_available ? null : $row->unavailable_reason,
            'label' => $row->plainLanguageLabel(),
        ];
    }
}
