<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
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

class CallHandoffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_handoff_releases_phone_once_and_authorize_never_does(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);
        $phone = $provider->user->phone;
        $this->assertNotEmpty($phone);

        Sanctum::actingAs($customer);
        $auth = $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'handoff-allow-1',
            'customer_lat' => 4.8156,
            'customer_lng' => 7.0498,
        ])->assertOk();

        $authBody = $auth->getContent();
        $this->assertStringNotContainsString($phone, $authBody);
        $this->assertStringNotContainsString('tel:', $authBody);

        $token = $auth->json('authorisation_token');
        $this->assertNotEmpty($token);

        $handoff = $this->postJson('/api/calls/'.$token.'/handoff')
            ->assertOk()
            ->assertJsonPath('dialler_handoff_state', 'attempted')
            ->assertJsonStructure(['tel_uri', 'dialler_handoff_state', 'handoff_token']);

        $this->assertSame('tel:'.$phone, $handoff->json('tel_uri'));
        $this->assertStringContainsString($phone, $handoff->getContent());

        $this->assertTrue(
            AuditEvent::query()->where('action', 'dialler_handoff_attempted')->exists()
        );
        $meta = AuditEvent::query()->where('action', 'dialler_handoff_attempted')->value('metadata');
        $this->assertIsArray($meta);
        $this->assertArrayHasKey('provider_id', $meta);
        $this->assertArrayHasKey('attempt_id', $meta);
        $this->assertArrayNotHasKey('tel_uri', $meta);
        $this->assertArrayNotHasKey('phone', $meta);

        // Second handoff = consumed.
        $this->postJson('/api/calls/'.$token.'/handoff')
            ->assertStatus(422)
            ->assertJsonPath('code', 'token_consumed');
    }

    public function test_handoff_rejects_expired_token(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $auth = $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'handoff-exp-1',
            'customer_lat' => 4.8156,
            'customer_lng' => 7.0498,
        ])->assertOk();

        $token = $auth->json('authorisation_token');
        CallAuthorisationAttempt::query()
            ->where('authorisation_token_hash', hash('sha256', $token))
            ->update([
                'authorisation_expires_at' => now()->subSecond(),
                'requested_at' => now()->subMinutes(2),
            ]);

        $this->postJson('/api/calls/'.$token.'/handoff')
            ->assertStatus(422)
            ->assertJsonPath('code', 'token_expired');
    }

    public function test_handoff_rejects_deny_decision(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider, expired: true);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'handoff-deny-1',
            'customer_lat' => 4.8156,
            'customer_lng' => 7.0498,
        ])->assertOk()->assertJsonPath('decision', 'deny');

        $this->postJson('/api/calls/not-a-real-token/handoff')
            ->assertStatus(422)
            ->assertJsonPath('code', 'token_expired');
    }

    public function test_handoff_outcome_records_best_effort_evidence(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $token = $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'handoff-out-1',
            'customer_lat' => 4.8156,
            'customer_lng' => 7.0498,
        ])->json('authorisation_token');

        $handoffToken = $this->postJson('/api/calls/'.$token.'/handoff')
            ->assertOk()
            ->json('handoff_token');

        $this->postJson('/api/calls/handoff-outcome', [
            'handoff_token' => $handoffToken,
            'outcome' => 'user_confirmed_call',
        ])->assertOk()
            ->assertJsonPath('status', 'recorded')
            ->assertJsonPath('dialler_handoff_state', 'user_confirmed_call');

        $attempt = CallAuthorisationAttempt::query()->first();
        $this->assertSame('user_confirmed_call', $attempt->dialler_handoff_state);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'dialler_handoff_outcome')->exists()
        );
    }

    public function test_handoff_ownership_enforced(): void
    {
        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $other = User::factory()->create(['phone' => '+2348090000098']);
        $contact = $this->contact($customer, $provider);

        Sanctum::actingAs($customer);
        $token = $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'handoff-own-1',
            'customer_lat' => 4.8156,
            'customer_lng' => 7.0498,
        ])->json('authorisation_token');

        Sanctum::actingAs($other);
        $this->postJson('/api/calls/'.$token.'/handoff')
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function customerAndDiscoverableProvider(): array
    {
        $customer = User::factory()->create(['phone' => '+2348091000001']);
        $providerUser = User::factory()->create([
            'phone' => '+2348091000002',
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Handoff Pro',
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
}
