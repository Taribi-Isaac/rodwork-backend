<?php

namespace Database\Seeders;

use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\ServiceSynonym;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Local/dev sample taxonomy + Lagos-area providers (spread across the city).
 * Gate with SEED_TEST_DATA=true — never run unconditionally in production.
 */
class RodworkTestSeeder extends Seeder
{
    public function run(): void
    {
        if (! filter_var(env('SEED_TEST_DATA', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->command?->warn('RodworkTestSeeder skipped (set SEED_TEST_DATA=true to run).');

            return;
        }

        $categories = [
            ['slug' => 'electrician', 'name' => 'Electrician', 'synonyms' => ['electric', 'wiring guy', 'wire man', 'light man']],
            ['slug' => 'plumber', 'name' => 'Plumber', 'synonyms' => ['plumbing', 'pipe repair', 'sink is leaking', 'leaking pipe', 'pipe man', 'water man']],
            ['slug' => 'mechanic', 'name' => 'Mechanic', 'synonyms' => ['auto mechanic', 'car repair', 'car doctor', 'motor mechanic']],
            ['slug' => 'cleaner', 'name' => 'Cleaner', 'synonyms' => ['cleaning', 'house cleaning', 'house help']],
            ['slug' => 'ac-technician', 'name' => 'AC Technician', 'synonyms' => ['air conditioning', 'ac repair']],
        ];

        $categoryIds = [];
        foreach ($categories as $i => $row) {
            $cat = ServiceCategory::query()->updateOrCreate(
                ['slug' => $row['slug']],
                [
                    'name' => $row['name'],
                    'is_active' => true,
                    'sort_order' => $i + 1,
                    'description' => $row['name'].' services',
                ],
            );
            $categoryIds[$row['slug']] = $cat->id;
            foreach ($row['synonyms'] as $term) {
                ServiceSynonym::query()->updateOrCreate(
                    [
                        'service_category_id' => $cat->id,
                        'term' => $term,
                    ],
                );
            }
        }

        // Realistic Lagos coverage for varied distance UI. service_category_id
        // NULL = all services so /calls/authorize (no category) can match.
        $this->seedProvider(
            phone: '+2348011111001',
            name: 'Lagos Sparks Electric',
            categoryId: $categoryIds['electrician'],
            coverage: [
                'area_type' => 'radius',
                'centroid_lat' => 6.4541,
                'centroid_lng' => 3.3947,
                'radius_meters' => 15000,
                'service_category_id' => null,
            ],
            isMobile: true,
        );

        // Ikeja workshop (fixed).
        $this->seedProvider(
            phone: '+2348011111002',
            name: 'Ikeja Pipes Plumbing',
            categoryId: $categoryIds['plumber'],
            coverage: [
                'area_type' => 'radius',
                'centroid_lat' => 6.6018,
                'centroid_lng' => 3.3515,
                'radius_meters' => 10000,
                'service_category_id' => null,
            ],
            isMobile: false,
        );

        // Yaba fixed workshop (named_area + radius for lat/lng discovery).
        $this->seedProvider(
            phone: '+2348011111003',
            name: 'Yaba Auto Workshop',
            categoryId: $categoryIds['mechanic'],
            coverage: [
                'area_type' => 'radius',
                'centroid_lat' => 6.5095,
                'centroid_lng' => 3.3711,
                'radius_meters' => 5000,
                'named_area' => 'Yaba',
                'service_category_id' => null,
            ],
            isMobile: false,
            profileType: 'business',
        );

        $this->command?->info('RodworkTestSeeder: 5 categories + 3 Lagos providers ready (Island / Ikeja / Yaba).');
    }

    /**
     * @param  array<string, mixed>  $coverage
     */
    private function seedProvider(
        string $phone,
        string $name,
        int $categoryId,
        array $coverage,
        bool $isMobile,
        string $profileType = 'individual',
    ): void {
        $user = User::query()->updateOrCreate(
            ['phone' => $phone],
            [
                'account_status' => 'active',
            ],
        );
        // Force active even if the row already existed with another status.
        $user->forceFill(['account_status' => 'active'])->save();

        $provider = ProviderProfile::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'display_name' => $name,
                'profile_type' => $profileType,
                'is_mobile' => $isMobile,
                'onboarding_state' => 'discoverable',
                'is_discoverable' => true,
            ],
        );
        $provider->forceFill([
            'display_name' => $name,
            'profile_type' => $profileType,
            'is_mobile' => $isMobile,
            'onboarding_state' => 'discoverable',
            'is_discoverable' => true,
        ])->save();

        ProviderAvailability::query()->updateOrCreate(
            ['provider_id' => $provider->id],
            [
                'is_available' => true,
                'unavailable_reason' => null,
                'updated_by_user_id' => $user->id,
            ],
        );
        ProviderAvailability::query()->where('provider_id', $provider->id)->update([
            'is_available' => true,
            'unavailable_reason' => null,
        ]);

        // Replace coverage so area_type / centroid changes from prior seeds apply.
        ProviderCoverageArea::query()->where('provider_id', $provider->id)->delete();
        ProviderCoverageArea::query()->create(array_merge([
            'provider_id' => $provider->id,
            'service_category_id' => $categoryId,
            'is_active' => true,
            'centroid_lat' => null,
            'centroid_lng' => null,
            'radius_meters' => null,
            'polygon_json' => null,
            'named_area' => null,
        ], $coverage));
    }
}
