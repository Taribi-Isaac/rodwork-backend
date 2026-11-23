<?php

namespace Tests\Feature;

use App\Models\CallAuthorisationAttempt;
use App\Models\ContactReference;
use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CallAuthorisationTest extends TestCase
{
    use RefreshDatabase;

    /** Inside default PH coverage centroid (radius 50km). */
    private const INSIDE_LAT = 4.8156;

    private const INSIDE_LNG = 7.0498;

    /** Lagos — outside PH 50km radius. */
    private const OUTSIDE_LAT = 6.5244;

    private const OUTSIDE_LNG = 3.3792;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_absent_customer_location_returns_location_required(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'idem-no-loc-1',
        ])->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('code', 'location_required')
            ->assertJsonPath(
                'message',
                'We need your location to check which providers serve your area.',
            );
    }

    public function test_customer_inside_coverage_allows(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->authPayload($provider, $contact, 'idem-inside-1'))
            ->assertOk()
            ->assertJsonPath('decision', 'allow')
            ->assertJsonStructure(['authorisation_token', 'expires_at']);
    }

    public function test_customer_outside_coverage_denies_with_generic_label(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->authPayload(
            $provider,
            $contact,
            'idem-outside-1',
            self::OUTSIDE_LAT,
            self::OUTSIDE_LNG,
        ))->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'outside_declared_coverage')
            ->assertJsonPath('provider_unavailable_label', 'Provider unavailable');
    }

    public function test_paused_provider_denies_with_specific_label(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);

        ProviderAvailability::query()->where('provider_id', $provider->id)->update([
            'is_available' => false,
            'unavailable_reason' => 'paused',
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->authPayload($provider, $contact, 'idem-paused-1'))
            ->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'provider_unavailable')
            ->assertJsonPath(
                'provider_unavailable_label',
                'This provider is not taking calls right now. Try again later.',
            );
    }

    public function test_offline_provider_denies_with_specific_label(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);

        ProviderAvailability::query()->where('provider_id', $provider->id)->update([
            'is_available' => false,
            'unavailable_reason' => 'offline',
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->authPayload($provider, $contact, 'idem-offline-1'))
            ->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'provider_unavailable')
            ->assertJsonPath(
                'provider_unavailable_label',
                'This provider is not taking calls right now. Try again later.',
            );
    }

    public function test_expired_contact_reference_denies(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider, expired: true);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->authPayload($provider, $contact, 'idem-expired-1'))
            ->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'contact_expired');

        $this->assertSame(1, CallAuthorisationAttempt::query()->where('server_decision', 'deny')->count());
    }

    public function test_contact_belonging_to_other_customer_is_forbidden(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $other = User::factory()->create(['phone' => '+2348090000099']);
        $contact = $this->contact($customer, $provider);

        Sanctum::actingAs($other);
        $this->postJson('/api/calls/authorize', $this->authPayload($provider, $contact, 'idem-idor-1'))
            ->assertStatus(403)->assertJsonPath('code', 'forbidden');
    }

    public function test_provider_suspended_denies_with_generic_label(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);
        $provider->user->forceFill(['account_status' => 'suspended'])->save();

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', $this->authPayload($provider, $contact, 'idem-susp-1'))
            ->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'provider_unavailable')
            ->assertJsonPath('provider_unavailable_label', 'Provider unavailable');
    }

    public function test_allowed_authorisation_returns_opaque_token_masked_phone_no_raw_phone(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);

        Sanctum::actingAs($customer);
        $response = $this->postJson('/api/calls/authorize', $this->authPayload($provider, $contact, 'idem-allow-1'))
            ->assertOk()
            ->assertJsonPath('decision', 'allow')
            ->assertJsonStructure(['authorisation_token', 'expires_at', 'provider' => ['id', 'display_name', 'phone_masked']]);

        $body = $response->getContent();
        $this->assertStringNotContainsString($provider->user->phone, $body);
        $this->assertStringStartsWith('***', $response->json('provider.phone_masked'));
        $this->assertNotEmpty($response->json('authorisation_token'));
    }

    public function test_idempotency_returns_same_response_without_duplicate_rows(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $payload = $this->authPayload($provider, $contact, 'idem-same-key');

        $first = $this->postJson('/api/calls/authorize', $payload)->assertOk();
        $second = $this->postJson('/api/calls/authorize', $payload)->assertOk();

        $this->assertSame($first->json('authorisation_token'), $second->json('authorisation_token'));
        $this->assertSame(1, CallAuthorisationAttempt::query()->count());
    }

    public function test_deny_always_writes_attempt_row(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider, expired: true);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', $this->authPayload($provider, $contact, 'idem-deny-row'))
            ->assertOk()->assertJsonPath('decision', 'deny');

        $this->assertSame(1, CallAuthorisationAttempt::query()->where('server_decision', 'deny')->count());
    }

    public function test_contact_initiate_creates_reference(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        Sanctum::actingAs($customer);

        $this->postJson('/api/contacts/initiate', [
            'provider_id' => $provider->id,
        ])->assertCreated()
            ->assertJsonStructure(['contact_reference_id', 'provider' => ['id', 'display_name']]);
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function customerAndDiscoverableProvider(): array
    {
        $customer = User::factory()->create(['phone' => '+2348090000001']);
        $providerUser = User::factory()->create([
            'phone' => '+2348090000002',
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Call Pro',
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

        return [$customer, $provider];
    }

    private function contact(User $customer, ProviderProfile $provider, bool $expired = false): ContactReference
    {
        $now = now();

        return ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => $now->copy()->subDays($expired ? 200 : 1),
            'provider_facing_visible_until' => $expired ? $now->copy()->subDays(170) : $now->copy()->addDays(29),
            'ordinary_reference_expires_at' => $expired ? $now->copy()->subDay() : $now->copy()->addDays(179),
            'revoked_at' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function authPayload(
        ProviderProfile $provider,
        ContactReference $contact,
        string $idempotencyKey,
        float $lat = self::INSIDE_LAT,
        float $lng = self::INSIDE_LNG,
    ): array {
        return [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => $idempotencyKey,
            'customer_lat' => $lat,
            'customer_lng' => $lng,
        ];
    }
}
