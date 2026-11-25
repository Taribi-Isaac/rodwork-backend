<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\BlockedCustomer;
use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BlockService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function isBlocked(int $providerId, int $customerUserId): bool
    {
        return BlockedCustomer::query()
            ->where('provider_id', $providerId)
            ->where('customer_user_id', $customerUserId)
            ->exists();
    }

    /**
     * @return list<int>
     */
    public function blockedProviderIdsForCustomer(int $customerUserId): array
    {
        return BlockedCustomer::query()
            ->where('customer_user_id', $customerUserId)
            ->pluck('provider_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function blockCustomer(User $actor, int $customerUserId): BlockedCustomer
    {
        $provider = ProviderProfile::query()->where('user_id', $actor->id)->first();
        if ($provider === null) {
            throw new ApiException(
                'provider_required',
                'Start provider onboarding before blocking customers.',
                422,
            );
        }

        if ((int) $customerUserId === (int) $actor->id) {
            throw new ApiException('invalid_customer', 'You cannot block yourself.', 422);
        }

        if (! User::query()->whereKey($customerUserId)->exists()) {
            throw new ApiException('customer_not_found', 'Customer not found.', 422);
        }

        return DB::transaction(function () use ($actor, $provider, $customerUserId) {
            $existing = BlockedCustomer::query()
                ->where('provider_id', $provider->id)
                ->where('customer_user_id', $customerUserId)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $block = BlockedCustomer::query()->create([
                'provider_id' => $provider->id,
                'customer_user_id' => $customerUserId,
            ]);

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'customer_blocked',
                targetType: $block,
                targetId: $block->id,
                reason: 'provider_block',
                metadata: [
                    'provider_id' => $provider->id,
                    'customer_user_id' => $customerUserId,
                ],
            );

            return $block;
        });
    }
}
