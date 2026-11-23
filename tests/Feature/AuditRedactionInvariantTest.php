<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ContactReference;
use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditRedactionInvariantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_no_audit_event_metadata_contains_coordinates_or_raw_phone(): void
    {
        [$customer, $provider] = $this->pair();
        $contact = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now()->subDay(),
            'provider_facing_visible_until' => now()->addDays(29),
            'ordinary_reference_expires_at' => now()->addDays(179),
            'revoked_at' => null,
        ]);

        Sanctum::actingAs($customer);
        $token = $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'audit-redact-1',
            'customer_lat' => 4.8156,
            'customer_lng' => 7.0498,
        ])->json('authorisation_token');

        $this->postJson('/api/calls/'.$token.'/handoff')->assertOk();

        foreach (AuditEvent::query()->cursor() as $event) {
            $encoded = json_encode($event->metadata ?? []);
            $this->assertIsString($encoded);
            $this->assertStringNotContainsString('latitude', $encoded);
            $this->assertStringNotContainsString('longitude', $encoded);
            $this->assertStringNotContainsString('"phone"', $encoded);
            $this->assertStringNotContainsString('tel:', $encoded);
            $this->assertStringNotContainsString($provider->user->phone, $encoded);
        }
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function pair(): array
    {
        $customer = User::factory()->create(['phone' => '+2348094000001']);
        $providerUser = User::factory()->create([
            'phone' => '+2348094000002',
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Audit Pro',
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
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 50000,
            'is_active' => true,
        ]);

        return [$customer, $provider];
    }
}
