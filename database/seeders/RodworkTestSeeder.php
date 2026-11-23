<?php

namespace Database\Seeders;

use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\ServiceSynonym;
use App\Models\User;
use App\Support\GeoMath;
use Illuminate\Database\Seeder;

/**
 * Local/dev sample taxonomy + Lagos-area providers.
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
            ['slug' => 'electrician', 'name' => 'Electrician', 'synonyms' => ['electric', 'wiring guy']],
            ['slug' => 'plumber', 'name' => 'Plumber', 'synonyms' => ['plumbing', 'pipe repair']],
            ['slug' => 'mechanic', 'name' => 'Mechanic', 'synonyms' => ['auto mechanic', 'car repair']],
            ['slug' => 'cleaner', 'name' => 'Cleaner', 'synonyms' => ['cleaning', 'house cleaning']],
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

        // Lagos approximate centre.
        $lagosLat = 6.524;
        $lagosLng = 3.379;

        $this->seedProvider(
            phone: '+2348011111001',
            name: 'Lagos Sparks Electric',
            categoryId: $categoryIds['electrician'],
            coverage: [
                'area_type' => 'radius',
                'centroid_lat' => $lagosLat,
                'centroid_lng' => $lagosLng,
                'radius_meters' => 25000,
            ],
            isMobile: true,
        );

        $polygon = [
            ['lat' => 6.50, 'lng' => 3.35],
            ['lat' => 6.50, 'lng' => 3.42],
            ['lat' => 6.55, 'lng' => 3.42],
            ['lat' => 6.55, 'lng' => 3.35],
        ];
        $centroid = GeoMath::polygonCentroid($polygon);
        $this->seedProvider(
            phone: '+2348011111002',
            name: 'Island Pipes Plumbing',
            categoryId: $categoryIds['plumber'],
            coverage: [
                'area_type' => 'polygon',
                'polygon_json' => $polygon,
                'centroid_lat' => $centroid['lat'] ?? $lagosLat,
                'centroid_lng' => $centroid['lng'] ?? $lagosLng,
            ],
            isMobile: false,
        );

        $this->seedProvider(
            phone: '+2348011111003',
            name: 'Yaba Auto Workshop',
            categoryId: $categoryIds['mechanic'],
            coverage: [
                'area_type' => 'radius',
                'centroid_lat' => 6.515,
                'centroid_lng' => 3.386,
                'radius_meters' => 8000,
            ],
            isMobile: false,
            profileType: 'business',
        );

        $this->command?->info('RodworkTestSeeder: 5 categories + 3 Lagos providers ready.');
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
            ['account_status' => 'active'],
        );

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

        ProviderAvailability::query()->updateOrCreate(
            ['provider_id' => $provider->id],
            [
                'is_available' => true,
                'unavailable_reason' => null,
                'updated_by_user_id' => $user->id,
            ],
        );

        ProviderCoverageArea::query()->updateOrCreate(
            [
                'provider_id' => $provider->id,
                'service_category_id' => $categoryId,
                'area_type' => $coverage['area_type'],
            ],
            array_merge([
                'is_active' => true,
                'centroid_lat' => null,
                'centroid_lng' => null,
                'radius_meters' => null,
                'polygon_json' => null,
                'named_area' => null,
            ], $coverage),
        );
    }
}
