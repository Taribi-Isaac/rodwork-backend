<?php

namespace Tests\Feature;

use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\ServiceSynonym;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class DiscoveryQuerySearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        RateLimiter::clear('discovery-ip:127.0.0.1');
    }

    public function test_q_matches_category_name_exactly(): void
    {
        $cat = $this->category('electrician', 'Electrician');
        $provider = $this->providerWithCategory('+2348071000001', $cat->id);

        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'q' => 'Electrician',
            'lat' => 6.524,
            'lng' => 3.379,
            'radius_km' => 30,
        ]))->assertOk();

        $this->assertNotNull(
            collect($response->json('data'))->firstWhere('provider_id', $provider->id)
        );
    }

    public function test_q_matches_synonym(): void
    {
        $cat = $this->category('electrician', 'Electrician');
        ServiceSynonym::query()->create([
            'service_category_id' => $cat->id,
            'term' => 'wiring guy',
        ]);
        $provider = $this->providerWithCategory('+2348071000002', $cat->id);

        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'q' => 'wiring guy',
            'lat' => 6.524,
            'lng' => 3.379,
            'radius_km' => 30,
        ]))->assertOk();

        $this->assertNotNull(
            collect($response->json('data'))->firstWhere('provider_id', $provider->id)
        );
    }

    public function test_q_with_no_match_returns_empty_200(): void
    {
        $cat = $this->category('plumber', 'Plumber');
        $this->providerWithCategory('+2348071000003', $cat->id);

        $this->getJson('/api/discovery/providers?'.http_build_query([
            'q' => 'astronaut',
            'lat' => 6.524,
            'lng' => 3.379,
        ]))->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_q_matching_two_categories_returns_union(): void
    {
        $a = $this->category('handyman-a', 'Handyman A');
        $b = $this->category('handyman-b', 'Handyman B');
        ServiceSynonym::query()->create(['service_category_id' => $a->id, 'term' => 'fixit']);
        ServiceSynonym::query()->create(['service_category_id' => $b->id, 'term' => 'fixit']);

        $pa = $this->providerWithCategory('+2348071000004', $a->id);
        $pb = $this->providerWithCategory('+2348071000005', $b->id);

        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'q' => 'fixit',
            'lat' => 6.524,
            'lng' => 3.379,
            'radius_km' => 30,
        ]))->assertOk();

        $ids = collect($response->json('data'))->pluck('provider_id');
        $this->assertTrue($ids->contains($pa->id));
        $this->assertTrue($ids->contains($pb->id));
    }

    public function test_q_whitespace_only_returns_query_empty(): void
    {
        $this->getJson('/api/discovery/providers?'.http_build_query([
            'q' => "   \t  ",
            'lat' => 6.524,
            'lng' => 3.379,
        ]))->assertStatus(422)
            ->assertJsonPath('code', 'query_empty');
    }

    public function test_q_excludes_suspended_provider(): void
    {
        $cat = $this->category('cleaner', 'Cleaner');
        $provider = $this->providerWithCategory('+2348071000006', $cat->id);
        $provider->user->forceFill(['account_status' => 'suspended'])->save();

        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'q' => 'Cleaner',
            'lat' => 6.524,
            'lng' => 3.379,
            'radius_km' => 30,
        ]))->assertOk();

        $this->assertNull(
            collect($response->json('data'))->firstWhere('provider_id', $provider->id)
        );
    }

    private function category(string $slug, string $name): ServiceCategory
    {
        return ServiceCategory::query()->create([
            'slug' => $slug,
            'name' => $name,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function providerWithCategory(string $phone, int $categoryId): ProviderProfile
    {
        $user = User::factory()->create([
            'phone' => $phone,
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Q Pro '.$phone,
            'profile_type' => 'individual',
            'onboarding_state' => 'discoverable',
            'is_discoverable' => true,
            'is_mobile' => false,
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => true,
            'updated_by_user_id' => $user->id,
        ]);
        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => $categoryId,
            'area_type' => 'radius',
            'centroid_lat' => 6.524,
            'centroid_lng' => 3.379,
            'radius_meters' => 30000,
            'is_active' => true,
        ]);

        return $provider;
    }
}
