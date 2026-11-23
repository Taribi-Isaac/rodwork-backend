<?php

namespace App\Policies;

use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\PermissionService;

class ProviderProfilePolicy
{
    /**
     * Owner may advance their own onboarding; admins with terminal permissions may act too.
     */
    public function update(User $user, ProviderProfile $profile): bool
    {
        if ((int) $profile->user_id === (int) $user->id) {
            return true;
        }

        $permissions = app(PermissionService::class);

        return $permissions->userHas($user, 'provider.suspend')
            || $permissions->userHas($user, 'provider.close')
            || $permissions->userHas($user, 'provider.reinstate');
    }

    public function view(User $user, ProviderProfile $profile): bool
    {
        return $this->update($user, $profile);
    }

    /** Owner-only availability read/write. */
    public function manageAvailability(User $user, ProviderProfile $profile): bool
    {
        return (int) $profile->user_id === (int) $user->id;
    }
}
