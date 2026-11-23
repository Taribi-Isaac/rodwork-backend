<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ProviderAvailability;
use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ProviderAvailabilityService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{is_available: bool, unavailable_reason: ?string, label: string}
     */
    public function get(ProviderProfile $provider): array
    {
        $row = ProviderAvailability::query()->where('provider_id', $provider->id)->first();

        if ($row === null) {
            $labels = config('availability_labels', []);

            return [
                'is_available' => false,
                'unavailable_reason' => 'offline',
                'label' => $labels['offline'] ?? 'Unavailable — provider offline',
            ];
        }

        return [
            'is_available' => $row->is_available,
            'unavailable_reason' => $row->unavailable_reason,
            'label' => $row->plainLanguageLabel(),
        ];
    }

    /**
     * @return array{is_available: bool, unavailable_reason: ?string, label: string}
     */
    public function put(User $actor, ProviderProfile $provider, bool $isAvailable, ?string $unavailableReason): array
    {
        if (! $isAvailable) {
            if (! filled($unavailableReason) || ! in_array($unavailableReason, ProviderAvailability::REASONS, true)) {
                throw new ApiException(
                    'unavailable_reason_required',
                    'unavailable_reason is required and must be one of: '.implode(', ', ProviderAvailability::REASONS),
                    422,
                );
            }
        } else {
            $unavailableReason = null;
        }

        return DB::transaction(function () use ($actor, $provider, $isAvailable, $unavailableReason) {
            $row = ProviderAvailability::query()
                ->where('provider_id', $provider->id)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                $row = ProviderAvailability::query()->create([
                    'provider_id' => $provider->id,
                    'is_available' => $isAvailable,
                    'unavailable_reason' => $unavailableReason,
                    'updated_by_user_id' => $actor->id,
                ]);
            } else {
                $row->forceFill([
                    'is_available' => $isAvailable,
                    'unavailable_reason' => $unavailableReason,
                    'updated_by_user_id' => $actor->id,
                ])->save();
            }

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'availability.updated',
                targetType: $row,
                targetId: $row->id,
                reason: $isAvailable ? 'set_available' : 'set_unavailable',
                metadata: [
                    'provider_id' => $provider->id,
                    'is_available' => $isAvailable,
                    'unavailable_reason' => $unavailableReason,
                ],
            );

            $row->refresh();

            return [
                'is_available' => $row->is_available,
                'unavailable_reason' => $row->unavailable_reason,
                'label' => $row->plainLanguageLabel(),
            ];
        });
    }
}
