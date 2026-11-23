<?php

namespace Database\Factories;

use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProviderProfile>
 */
class ProviderProfileFactory extends Factory
{
    protected $model = ProviderProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'onboarding_state' => ProviderProfile::STATE_REGISTERED,
            'profile_type' => null,
            'is_mobile' => false,
            'display_name' => null,
            'is_discoverable' => false,
        ];
    }
}
