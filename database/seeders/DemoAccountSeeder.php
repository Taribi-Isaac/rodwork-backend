<?php

namespace Database\Seeders;

use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Database\Seeder;

/**
 * Store-reviewer demo accounts (OTP code 000000 via OtpService demo bypass).
 *
 * Phones are fixed to OtpService::DEMO_PHONES — do not expand without also
 * updating that allow-list.
 */
class DemoAccountSeeder extends Seeder
{
    public function run(): void
    {
        $customerPhone = OtpService::DEMO_PHONES[0];
        $providerPhone = OtpService::DEMO_PHONES[1];

        $customer = User::query()->updateOrCreate(
            ['phone' => $customerPhone],
            [
                'name' => 'Demo Customer',
                'account_status' => 'active',
            ],
        );
        $customer->forceFill([
            'name' => 'Demo Customer',
            'account_status' => 'active',
            'is_demo' => true,
        ])->save();

        $providerUser = User::query()->updateOrCreate(
            ['phone' => $providerPhone],
            [
                'name' => 'Demo Provider',
                'account_status' => 'active',
            ],
        );
        $providerUser->forceFill([
            'name' => 'Demo Provider',
            'account_status' => 'active',
            'is_demo' => true,
        ])->save();

        $provider = ProviderProfile::query()->updateOrCreate(
            ['user_id' => $providerUser->id],
            [
                'display_name' => 'Demo Provider',
                'profile_type' => 'individual',
                'is_mobile' => true,
            ],
        );
        $provider->forceFill([
            'display_name' => 'Demo Provider',
            'profile_type' => 'individual',
            'is_mobile' => true,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ])->save();

        ProviderAvailability::query()->updateOrCreate(
            ['provider_id' => $provider->id],
            [
                'is_available' => true,
                'unavailable_reason' => null,
                'updated_by_user_id' => $providerUser->id,
            ],
        );

        $serviceNames = ['Electrician', 'Plumber'];
        $categoryIds = [];
        foreach ($serviceNames as $i => $name) {
            $slug = strtolower($name);
            $category = ServiceCategory::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'is_active' => true,
                    'sort_order' => $i + 1,
                    'description' => $name.' services',
                ],
            );
            $categoryIds[] = $category->id;
        }

        ProviderCoverageArea::query()->where('provider_id', $provider->id)->delete();
        foreach ($categoryIds as $categoryId) {
            ProviderCoverageArea::query()->create([
                'provider_id' => $provider->id,
                'service_category_id' => $categoryId,
                'is_active' => true,
                'area_type' => 'radius',
                'centroid_lat' => 6.5244,
                'centroid_lng' => 3.3792,
                'radius_meters' => 15000,
                'polygon_json' => null,
                'named_area' => 'Lagos (demo)',
            ]);
        }

        $this->command?->info("DemoAccountSeeder: customer {$customerPhone}, provider {$providerPhone} (OTP 000000).");
    }
}
