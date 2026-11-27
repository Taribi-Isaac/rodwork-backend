<?php

namespace App\Services;

use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccountClosureService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Close the user account, revoke tokens, and close any provider profile.
     */
    public function close(User $user, ?string $reason = null): void
    {
        DB::transaction(function () use ($user, $reason) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->account_status !== 'closed') {
                $locked->forceFill(['account_status' => 'closed'])->save();
            }

            $profile = ProviderProfile::query()
                ->where('user_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($profile !== null) {
                $profile->forceFill([
                    'onboarding_state' => ProviderProfile::STATE_CLOSED,
                    'is_discoverable' => false,
                ])->save();
            }

            $this->auditLogger->write(
                actorUserId: $locked->id,
                action: 'account.closed',
                targetType: $locked,
                targetId: $locked->id,
                reason: $reason,
                metadata: [
                    'provider_id' => $profile?->id,
                    'onboarding_state' => $profile?->onboarding_state,
                ],
            );

            $locked->tokens()->delete();
        });
    }
}
