<?php

namespace App\Policies;

use App\Models\ServiceCategory;
use App\Models\User;
use App\Services\PermissionService;

class ServiceCategoryPolicy
{
    public function manage(User $user, ?ServiceCategory $category = null): bool
    {
        return app(PermissionService::class)->userHas($user, 'taxonomy.manage');
    }

    public function viewAny(User $user): bool
    {
        return $this->manage($user);
    }

    public function create(User $user): bool
    {
        return $this->manage($user);
    }

    public function update(User $user, ServiceCategory $category): bool
    {
        return $this->manage($user, $category);
    }

    public function delete(User $user, ServiceCategory $category): bool
    {
        return $this->manage($user, $category);
    }
}
