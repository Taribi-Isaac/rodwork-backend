<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ProviderAvailability;
use App\Models\ProviderLocationObservation;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderLocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_mobile_available_provider_can_post_location(): void
    {
        [$user, $provider] = $this->mobileProvider('+2348080000001', available: true);
        Sanctum::actingAs($user);

        $this->postJson('/api/provider/location', [
            'lat' => 4.8156,
            'lng' => 7.0498,
            'accuracy_meters' => 12,
        ])->assertCreated()
            ->assertJsonPath('status', 'observed')
            ->assertJsonPath('provider_id', $provider->id)
            ->assertJsonPath('freshness_seconds', 0);

        $this->assertSame(1, ProviderLocationObservation::query()->count());
        $audit = AuditEvent::query()->where('action', 'provider_location_observed')->first();
        $this->assertNotNull($audit);
        $this->assertArrayHasKey('coarse_bucket', $audit->metadata);
        $this->assertArrayNotHasKey('lat', $audit->metadata);
        $this->assertArrayNotHasKey('lng', $audit->metadata);
    }

    public function test_unavailable_provider_cannot_post_location(): void
    {
        [$user] = $this->mobileProvider('+2348080000002', available: false);
        Sanctum::actingAs($user);

        $this->postJson('/api/provider/location', [
            'lat' => 4.8156,
            'lng' => 7.0498,
        ])->assertStatus(422)->assertJsonPath('code', 'provider_not_available');
    }

    public function test_fixed_workshop_cannot_post_location(): void
    {
        $user = User::factory()->create(['phone' => '+2348080000003']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'profile_type' => 'business',
            'is_mobile' => false,
            'display_name' => 'Shop',
            'onboarding_state' => 'discoverable',
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => true,
            'updated_by_user_id' => $user->id,
        ]);
        Sanctum::actingAs($user);

        $this->postJson('/api/provider/location', [
            'lat' => 4.8156,
            'lng' => 7.0498,
        ])->assertStatus(422)->assertJsonPath('code', 'not_mobile_provider');
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function mobileProvider(string $phone, bool $available): array
    {
        $user = User::factory()->create(['phone' => $phone]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'profile_type' => 'individual',
            'is_mobile' => true,
            'display_name' => 'Mobile',
            'onboarding_state' => 'discoverable',
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => $available,
            'unavailable_reason' => $available ? null : 'paused',
            'updated_by_user_id' => $user->id,
        ]);

        return [$user, $provider];
    }
}
