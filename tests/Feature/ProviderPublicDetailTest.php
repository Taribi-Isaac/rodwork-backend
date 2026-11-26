<?php

namespace Tests\Feature;

use App\Models\ContactReference;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\Review;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProviderPublicDetailTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_provider_detail_returns_safe_payload(): void
    {
        $owner = User::factory()->create(['phone' => '+2348010000001']);
        $customer = User::factory()->create(['phone' => '+2348010000002']);
        $category = ServiceCategory::query()->create([
            'slug' => 'electrical',
            'name' => 'Electrical',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $provider = ProviderProfile::factory()->create([
            'user_id' => $owner->id,
            'display_name' => 'Lagos Sparks',
            'is_mobile' => true,
            'is_discoverable' => true,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
        ]);

        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => $category->id,
            'area_type' => 'named_area',
            'named_area' => 'Yaba',
            'centroid_lat' => 6.5095,
            'centroid_lng' => 3.3711,
            'is_active' => true,
        ]);

        $ref = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now(),
            'provider_facing_visible_until' => now()->addDays(30),
            'ordinary_reference_expires_at' => now()->addDays(180),
        ]);

        Review::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'contact_reference_id' => $ref->id,
            'rating' => 5,
            'text' => 'Fast and careful',
        ]);

        $response = $this->getJson('/api/providers/'.$provider->id)
            ->assertOk()
            ->assertJsonPath('provider.display_name', 'Lagos Sparks')
            ->assertJsonPath('provider.is_mobile', true)
            ->assertJsonPath('provider.average_rating', 5)
            ->assertJsonPath('provider.total_reviews', 1)
            ->assertJsonPath('provider.services.0.name', 'Electrical')
            ->assertJsonPath('provider.coverage_summary.named_areas.0', 'Yaba')
            ->assertJsonPath('provider.recent_reviews.0.rating', 5);

        $json = $response->json('provider');
        $encoded = json_encode($json);
        $this->assertStringNotContainsString('+2348010000001', $encoded);
        $this->assertStringNotContainsString('6.5095', $encoded);
        $this->assertStringNotContainsString('3.3711', $encoded);
        $this->assertArrayNotHasKey('phone', $json);
        $this->assertArrayNotHasKey('centroid_lat', $json);
    }

    public function test_unknown_provider_returns_404(): void
    {
        $this->getJson('/api/providers/99999')
            ->assertStatus(404)
            ->assertJsonPath('code', 'provider_not_found');
    }
}
