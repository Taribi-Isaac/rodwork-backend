<?php

namespace Tests\Feature;

use App\Models\ContactReference;
use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Decision 1B deny-label specificity + account-status non-leak.
 */
class DenyLabelLeakTest extends TestCase
{
    use RefreshDatabase;

    private const INSIDE_LAT = 4.8156;

    private const INSIDE_LNG = 7.0498;

    private const OUTSIDE_LAT = 6.5244;

    private const OUTSIDE_LNG = 3.3792;

    private const NOT_TAKING_CALLS = 'This provider is not taking calls right now. Try again later.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_paused_provider_gets_specific_label(): void
    {
        [$customer, $provider, $contact] = $this->readyPair(1);
        ProviderAvailability::query()->where('provider_id', $provider->id)->update([
            'is_available' => false,
            'unavailable_reason' => 'paused',
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->payload($provider, $contact, 'deny-paused'))
            ->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'provider_unavailable')
            ->assertJsonPath('provider_unavailable_label', self::NOT_TAKING_CALLS);
    }

    public function test_offline_provider_gets_specific_label(): void
    {
        [$customer, $provider, $contact] = $this->readyPair(2);
        ProviderAvailability::query()->where('provider_id', $provider->id)->update([
            'is_available' => false,
            'unavailable_reason' => 'offline',
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->payload($provider, $contact, 'deny-offline'))
            ->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'provider_unavailable')
            ->assertJsonPath('provider_unavailable_label', self::NOT_TAKING_CALLS);
    }

    public function test_suspended_provider_gets_generic_label_without_account_leak(): void
    {
        [$customer, $provider, $contact] = $this->readyPair(3);
        $provider->user->forceFill(['account_status' => 'suspended'])->save();

        Sanctum::actingAs($customer);
        $response = $this->postJson('/api/calls/authorize', $this->payload($provider, $contact, 'deny-susp'))
            ->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'provider_unavailable')
            ->assertJsonPath('provider_unavailable_label', 'Provider unavailable');

        $this->assertStringNotContainsString('account_suspended', $response->getContent());
    }

    public function test_outside_coverage_gets_generic_label(): void
    {
        [$customer, $provider, $contact] = $this->readyPair(4);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->payload(
            $provider,
            $contact,
            'deny-outside',
            self::OUTSIDE_LAT,
            self::OUTSIDE_LNG,
        ))->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'outside_declared_coverage')
            ->assertJsonPath('provider_unavailable_label', 'Provider unavailable');
    }

    /**
     * @return array{0: User, 1: ProviderProfile, 2: ContactReference}
     */
    private function readyPair(int $n): array
    {
        $customer = User::factory()->create(['phone' => '+23480941000'.sprintf('%02d', $n)]);
        $providerUser = User::factory()->create([
            'phone' => '+23480942000'.sprintf('%02d', $n),
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Deny Label Pro',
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
        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => null,
            'area_type' => 'radius',
            'centroid_lat' => self::INSIDE_LAT,
            'centroid_lng' => self::INSIDE_LNG,
            'radius_meters' => 50000,
            'is_active' => true,
        ]);
        $contact = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now()->subDay(),
            'provider_facing_visible_until' => now()->addDays(29),
            'ordinary_reference_expires_at' => now()->addDays(179),
            'revoked_at' => null,
        ]);

        return [$customer, $provider, $contact];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(
        ProviderProfile $provider,
        ContactReference $contact,
        string $key,
        float $lat = self::INSIDE_LAT,
        float $lng = self::INSIDE_LNG,
    ): array {
        return [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => $key,
            'customer_lat' => $lat,
            'customer_lng' => $lng,
        ];
    }
}
