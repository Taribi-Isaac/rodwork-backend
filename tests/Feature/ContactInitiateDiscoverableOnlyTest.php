<?php

namespace Tests\Feature;

use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContactInitiateDiscoverableOnlyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    /**
     * M5-2 / M6-0a: contact_initiate must succeed without a customer lat/lng
     * and without geo-matching declared coverage. Geo belongs at /calls/authorize.
     */
    public function test_contact_initiate_succeeds_when_coverage_would_not_match_hypothetical_customer_location(): void
    {
        $customer = User::factory()->create(['phone' => '+2348092000001']);
        $providerUser = User::factory()->create([
            'phone' => '+2348092000002',
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Far Coverage Pro',
            'profile_type' => 'individual',
            'is_mobile' => false,
            'onboarding_state' => 'discoverable',
            'is_discoverable' => true,
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => true,
            'updated_by_user_id' => $providerUser->id,
        ]);

        // Coverage is a tiny radius around Lagos; a hypothetical PH customer
        // at Port Harcourt would NOT match — but initiate must still succeed.
        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => null,
            'area_type' => 'radius',
            'centroid_lat' => 6.5244,
            'centroid_lng' => 3.3792,
            'radius_meters' => 1000,
            'is_active' => true,
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/contacts/initiate', [
            'provider_id' => $provider->id,
        ])->assertCreated()
            ->assertJsonStructure(['contact_reference_id', 'provider' => ['id', 'display_name']]);
    }
}
