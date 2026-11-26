<?php

namespace Tests\Feature;

use App\Models\LocationShare;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocationShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_customer_can_create_location_share(): void
    {
        [$customer, $provider] = $this->seedCustomerAndProvider();
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/location/share', [
            'provider_id' => $provider->id,
            'duration_minutes' => 30,
            'lat' => 6.5244,
            'lng' => 3.3792,
        ])->assertCreated();

        $token = $response->json('share_token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);
        $this->assertNotNull($response->json('expires_at'));

        $this->assertDatabaseHas('location_shares', [
            'customer_user_id' => $customer->id,
            'provider_id' => $provider->id,
            'token' => $token,
        ]);
    }

    public function test_track_returns_coordinates_while_active(): void
    {
        [$customer, $provider] = $this->seedCustomerAndProvider('Ada Lovelace');
        $share = LocationShare::query()->create([
            'customer_user_id' => $customer->id,
            'provider_id' => $provider->id,
            'token' => '11111111-1111-1111-1111-111111111111',
            'lat' => 6.5,
            'lng' => 3.4,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->getJson('/api/location/track/'.$share->token)
            ->assertOk()
            ->assertJsonPath('lat', 6.5)
            ->assertJsonPath('lng', 3.4)
            ->assertJsonPath('customer_first_name', 'Ada');
    }

    public function test_track_returns_410_when_expired(): void
    {
        [$customer, $provider] = $this->seedCustomerAndProvider();
        $share = LocationShare::query()->create([
            'customer_user_id' => $customer->id,
            'provider_id' => $provider->id,
            'token' => '22222222-2222-2222-2222-222222222222',
            'lat' => 6.5,
            'lng' => 3.4,
            'expires_at' => now()->subMinute(),
        ]);

        $this->getJson('/api/location/track/'.$share->token)
            ->assertStatus(410)
            ->assertJsonPath('code', 'location_share_gone');
    }

    public function test_customer_can_revoke_share(): void
    {
        [$customer, $provider] = $this->seedCustomerAndProvider();
        $share = LocationShare::query()->create([
            'customer_user_id' => $customer->id,
            'provider_id' => $provider->id,
            'token' => '33333333-3333-3333-3333-333333333333',
            'lat' => 6.5,
            'lng' => 3.4,
            'expires_at' => now()->addHour(),
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/location/revoke/'.$share->token)
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertNotNull($share->fresh()->revoked_at);

        $this->getJson('/api/location/track/'.$share->token)
            ->assertStatus(410);
    }

    public function test_provider_active_shares_lists_only_active(): void
    {
        [$customer, $provider] = $this->seedCustomerAndProvider('Chioma');
        $providerUser = User::query()->findOrFail($provider->user_id);

        LocationShare::query()->create([
            'customer_user_id' => $customer->id,
            'provider_id' => $provider->id,
            'token' => '44444444-4444-4444-4444-444444444444',
            'lat' => 6.51,
            'lng' => 3.41,
            'expires_at' => now()->addMinutes(45),
        ]);
        LocationShare::query()->create([
            'customer_user_id' => $customer->id,
            'provider_id' => $provider->id,
            'token' => '55555555-5555-5555-5555-555555555555',
            'lat' => 6.52,
            'lng' => 3.42,
            'expires_at' => now()->subMinutes(5),
        ]);

        Sanctum::actingAs($providerUser);
        $this->getJson('/api/provider/active-shares')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.token', '44444444-4444-4444-4444-444444444444')
            ->assertJsonPath('data.0.customer_first_name', 'Chioma');
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function seedCustomerAndProvider(?string $customerName = null): array
    {
        $customer = User::factory()->create([
            'phone' => '+2348097000001',
            'name' => $customerName,
        ]);
        $providerUser = User::factory()->create(['phone' => '+2348097000002']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'display_name' => 'Test Provider',
        ]);

        return [$customer, $provider];
    }
}
