<?php

namespace Tests\Feature;

use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderMultiServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_patch_expands_one_service_to_three(): void
    {
        [$user, $profile, $cats] = $this->providerWithServices(1);
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => $profile->display_name,
            'service_category_ids' => [$cats[0], $cats[1], $cats[2]],
        ])->assertOk()
            ->assertJsonPath('profile.service_category_ids.0', $cats[0])
            ->assertJsonCount(3, 'profile.service_category_ids');

        $this->assertSame(
            3,
            ProviderCoverageArea::query()
                ->where('provider_id', $profile->id)
                ->whereNotNull('service_category_id')
                ->count(),
        );
    }

    public function test_patch_reduces_three_services_to_one(): void
    {
        [$user, $profile, $cats] = $this->providerWithServices(3);
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => $profile->display_name,
            'service_category_ids' => [$cats[1]],
        ])->assertOk()
            ->assertJsonPath('profile.service_category_ids', [$cats[1]]);

        $rows = ProviderCoverageArea::query()
            ->where('provider_id', $profile->id)
            ->whereNotNull('service_category_id')
            ->get();
        $this->assertCount(1, $rows);
        $this->assertSame($cats[1], (int) $rows->first()->service_category_id);
    }

    public function test_invalid_service_id_rejected(): void
    {
        [$user, $profile] = $this->providerWithServices(1);
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => $profile->display_name,
            'service_category_ids' => [999999],
        ])->assertStatus(422);
    }

    public function test_empty_array_rejected(): void
    {
        [$user, $profile] = $this->providerWithServices(1);
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => $profile->display_name,
            'service_category_ids' => [],
        ])->assertStatus(422);
    }

    public function test_more_than_five_rejected(): void
    {
        [$user, $profile, $cats] = $this->providerWithServices(1, 6);
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => $profile->display_name,
            'service_category_ids' => $cats,
        ])->assertStatus(422);
    }

    public function test_null_service_array_rejected(): void
    {
        [$user, $profile] = $this->providerWithServices(1);
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => $profile->display_name,
            'service_category_ids' => null,
        ])->assertStatus(422);
    }

    public function test_discovery_matches_each_declared_service_only(): void
    {
        $electric = ServiceCategory::query()->create([
            'slug' => 'electrician-ms',
            'name' => 'Electrician',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $solar = ServiceCategory::query()->create([
            'slug' => 'solar-ms',
            'name' => 'Solar Installer',
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $plumber = ServiceCategory::query()->create([
            'slug' => 'plumber-ms',
            'name' => 'Plumber',
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $user = User::factory()->create(['phone' => '+2348012222001']);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Solar & Electric Pro',
            'profile_type' => 'individual',
            'is_mobile' => true,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $profile->id,
            'is_available' => true,
            'unavailable_reason' => null,
            'updated_by_user_id' => $user->id,
        ]);
        foreach ([$electric->id, $solar->id] as $cid) {
            ProviderCoverageArea::query()->create([
                'provider_id' => $profile->id,
                'service_category_id' => $cid,
                'area_type' => 'radius',
                'centroid_lat' => 6.52,
                'centroid_lng' => 3.37,
                'radius_meters' => 15000,
                'is_active' => true,
            ]);
        }

        $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 6.52,
            'lng' => 3.37,
            'service_category_id' => $electric->id,
        ]))->assertOk()->assertJsonFragment(['provider_id' => $profile->id]);

        $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 6.52,
            'lng' => 3.37,
            'service_category_id' => $solar->id,
        ]))->assertOk()->assertJsonFragment(['provider_id' => $profile->id]);

        $plumberSearch = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 6.52,
            'lng' => 3.37,
            'service_category_id' => $plumber->id,
        ]))->assertOk();
        $ids = collect($plumberSearch->json('data'))->pluck('provider_id')->all();
        $this->assertNotContains($profile->id, $ids);
    }

    public function test_null_all_services_row_preserved_when_syncing(): void
    {
        [$user, $profile, $cats] = $this->providerWithServices(1);
        ProviderCoverageArea::query()->create([
            'provider_id' => $profile->id,
            'service_category_id' => null,
            'area_type' => 'radius',
            'centroid_lat' => 6.5,
            'centroid_lng' => 3.4,
            'radius_meters' => 8000,
            'is_active' => true,
        ]);
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => $profile->display_name,
            'service_category_ids' => [$cats[0], $cats[1]],
        ])->assertOk();

        $this->assertSame(
            1,
            ProviderCoverageArea::query()
                ->where('provider_id', $profile->id)
                ->whereNull('service_category_id')
                ->count(),
        );
        $this->assertSame(
            2,
            ProviderCoverageArea::query()
                ->where('provider_id', $profile->id)
                ->whereNotNull('service_category_id')
                ->count(),
        );
    }

    /**
     * @return array{0: User, 1: ProviderProfile, 2: list<int>}
     */
    private function providerWithServices(int $initialCount, int $totalCats = 5): array
    {
        $cats = [];
        for ($i = 0; $i < $totalCats; $i++) {
            $cats[] = ServiceCategory::query()->create([
                'slug' => 'svc-'.$i.'-'.uniqid(),
                'name' => 'Service '.$i,
                'is_active' => true,
                'sort_order' => $i + 1,
            ])->id;
        }

        $user = User::factory()->create([
            'phone' => '+234801'.random_int(1000000, 9999999),
            'recovery_email' => 'ms'.uniqid().'@example.com',
        ]);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Multi Pro',
            'profile_type' => 'individual',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        for ($i = 0; $i < $initialCount; $i++) {
            ProviderCoverageArea::query()->create([
                'provider_id' => $profile->id,
                'service_category_id' => $cats[$i],
                'area_type' => 'radius',
                'centroid_lat' => 6.45,
                'centroid_lng' => 3.39,
                'radius_meters' => 10000,
                'is_active' => true,
            ]);
        }

        return [$user, $profile, $cats];
    }
}
