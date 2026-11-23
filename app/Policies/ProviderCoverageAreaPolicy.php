<?php

namespace App\Policies;

use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;

class ProviderCoverageAreaPolicy
{
    public function viewAny(User $user, ProviderProfile $provider): bool
    {
        return (int) $provider->user_id === (int) $user->id;
    }

    public function create(User $user, ProviderProfile $provider): bool
    {
        return (int) $provider->user_id === (int) $user->id;
    }

    public function update(User $user, ProviderCoverageArea $area): bool
    {
        return (int) $area->provider->user_id === (int) $user->id;
    }

    public function delete(User $user, ProviderCoverageArea $area): bool
    {
        return $this->update($user, $area);
    }
}
