<?php

namespace Tests\Feature;

use App\Models\CallAuthorisationAttempt;
use App\Models\ContactReference;
use App\Models\ProviderLocationObservation;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RodworkPruneCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_dry_run_does_not_mutate(): void
    {
        $providerUser = User::factory()->create(['phone' => '+2348095000001']);
        $customer = User::factory()->create(['phone' => '+2348095000002']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'onboarding_state' => 'discoverable',
            'is_discoverable' => true,
        ]);

        ProviderLocationObservation::query()->create([
            'provider_id' => $provider->id,
            'lat' => 4.8,
            'lng' => 7.0,
            'accuracy_meters' => 10,
            'captured_at' => now()->subDays(2),
            'created_at' => now()->subDays(2),
        ]);

        $contact = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now()->subDays(200),
            'provider_facing_visible_until' => now()->subDays(170),
            'ordinary_reference_expires_at' => now()->subDay(),
            'revoked_at' => null,
            'pruned_at' => null,
        ]);

        CallAuthorisationAttempt::query()->create([
            'customer_user_id' => $customer->id,
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'requested_at' => now()->subDays(200),
            'server_decision' => 'deny',
            'reason_code' => 'contact_expired',
            'policy_version' => 'test',
            'client_idempotency_key' => 'prune-dry-1',
            'dialler_handoff_state' => 'not_attempted',
            'created_at' => now()->subDays(200),
        ]);

        $this->artisan('rodwork:prune', ['--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame(1, ProviderLocationObservation::query()->count());
        $this->assertSame(1, CallAuthorisationAttempt::query()->count());
        $this->assertNull($contact->fresh()->pruned_at);
    }
}
