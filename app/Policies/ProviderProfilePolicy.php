<?php

namespace App\Policies;

use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\PermissionService;

class ProviderProfilePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isStaffAdmin($user);
    }

    /**
     * Owner may advance their own onboarding; admins with terminal permissions may act too.
     */
    public function update(User $user, ProviderProfile $profile): bool
    {
        if ((int) $profile->user_id === (int) $user->id) {
            return true;
        }

        return $this->isStaffAdmin($user);
    }

    public function view(User $user, ProviderProfile $profile): bool
    {
        return $this->update($user, $profile);
    }

    public function suspend(User $user, ProviderProfile $profile): bool
    {
        return app(PermissionService::class)->userHas($user, 'provider.suspend');
    }

    public function reinstate(User $user, ProviderProfile $profile): bool
    {
        return app(PermissionService::class)->userHas($user, 'provider.reinstate');
    }

    private function isStaffAdmin(User $user): bool
    {
        $permissions = app(PermissionService::class);

        return $permissions->userHas($user, 'provider.suspend')
            || $permissions->userHas($user, 'provider.close')
            || $permissions->userHas($user, 'provider.reinstate');
    }

    /** Owner-only availability read/write. */
    public function manageAvailability(User $user, ProviderProfile $profile): bool
    {
        return (int) $profile->user_id === (int) $user->id;
    }
}
