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

class CallAuthAuditFidelityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_paused_deny_stores_unavailable_reason_on_attempt_and_audit_metadata(): void
    {
        [$customer, $provider, $contact] = $this->pausedOrOfflinePair('paused', '+2348096100001', '+2348096100002');

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'audit-fidelity-paused',
            'customer_lat' => 4.8156,
            'customer_lng' => 7.0498,
        ])->assertOk()->assertJsonPath('decision', 'deny');

        $attempt = CallAuthorisationAttempt::query()->orderByDesc('requested_at')->first();
        $this->assertNotNull($attempt);
        $this->assertSame('provider_unavailable', $attempt->reason_code);
        $this->assertSame('paused', $attempt->unavailable_reason_snapshot);

        $audit = AuditEvent::query()->where('action', 'call_denied')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('provider_unavailable', $audit->reason);
        $this->assertSame($provider->id, $audit->metadata['provider_id'] ?? null);
        $this->assertSame('paused', $audit->metadata['unavailable_reason'] ?? null);
    }

    public function test_offline_deny_audit_metadata_contains_unavailable_reason(): void
    {
        [$customer, $provider, $contact] = $this->pausedOrOfflinePair('offline', '+2348096100011', '+2348096100012');

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'audit-fidelity-offline',
            'customer_lat' => 4.8156,
            'customer_lng' => 7.0498,
        ])->assertOk()->assertJsonPath('decision', 'deny');

        $audit = AuditEvent::query()->where('action', 'call_denied')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($provider->id, $audit->metadata['provider_id'] ?? null);
        $this->assertSame('offline', $audit->metadata['unavailable_reason'] ?? null);
    }

    public function test_outside_coverage_deny_audit_metadata_has_null_unavailable_reason(): void
    {
        $customer = User::factory()->create(['phone' => '+2348096100021']);
        $providerUser = User::factory()->create([
            'phone' => '+2348096100022',
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Coverage Audit Pro',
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
        $contact = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now()->subDay(),
            'provider_facing_visible_until' => now()->addDays(29),
            'ordinary_reference_expires_at' => now()->addDays(179),
            'revoked_at' => null,
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'audit-fidelity-outside',
            'customer_lat' => 6.5244,
            'customer_lng' => 3.3792,
        ])->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'outside_declared_coverage');

        $audit = AuditEvent::query()->where('action', 'call_denied')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertIsArray($audit->metadata);
        $this->assertSame(
            [
                'provider_id' => $provider->id,
                'unavailable_reason' => null,
                'service_category_id' => null,
            ],
            $audit->metadata,
        );
        $this->assertArrayHasKey('unavailable_reason', $audit->metadata);
        $this->assertNull($audit->metadata['unavailable_reason']);
        $this->assertNotSame('null', $audit->metadata['unavailable_reason']);

        // Raw JSON must encode PHP null as JSON null, not the string "null".
        $raw = \Illuminate\Support\Facades\DB::table('audit_events')
            ->where('id', $audit->id)
            ->value('metadata');
        $this->assertIsString($raw);
        $decoded = json_decode($raw, true);
        $this->assertArrayHasKey('unavailable_reason', $decoded);
        $this->assertNull($decoded['unavailable_reason']);
        $this->assertStringContainsString('"unavailable_reason":null', preg_replace('/\s+/', '', $raw) ?? $raw);
    }

    /**
     * @return array{0: User, 1: ProviderProfile, 2: ContactReference}
     */
    private function pausedOrOfflinePair(string $reason, string $customerPhone, string $providerPhone): array
    {
        $customer = User::factory()->create(['phone' => $customerPhone]);
        $providerUser = User::factory()->create([
            'phone' => $providerPhone,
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
            'is_available' => false,
            'unavailable_reason' => $reason,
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
}
