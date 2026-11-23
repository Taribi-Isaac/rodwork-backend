<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ProviderAvailability;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\EligibilityService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_availability_put_requires_reason_when_unavailable_and_clears_when_available(): void
    {
        [$user] = $this->providerReady('+2348050000001');
        Sanctum::actingAs($user);

        $this->putJson('/api/provider/availability', [
            'is_available' => false,
        ])->assertStatus(422)->assertJsonPath('code', 'unavailable_reason_required');

        $this->putJson('/api/provider/availability', [
            'is_available' => false,
            'unavailable_reason' => 'paused',
        ])->assertOk()
            ->assertJsonPath('is_available', false)
            ->assertJsonPath('unavailable_reason', 'paused')
            ->assertJsonPath('label', config('availability_labels.paused'));

        $this->putJson('/api/provider/availability', [
            'is_available' => true,
        ])->assertOk()
            ->assertJsonPath('is_available', true)
            ->assertJsonPath('unavailable_reason', null)
            ->assertJsonPath('label', config('availability_labels.available'));
    }

    public function test_availability_returns_correct_labels_for_each_state(): void
    {
        [$user, $provider] = $this->providerReady('+2348050000002');
        Sanctum::actingAs($user);

        foreach (ProviderAvailability::REASONS as $reason) {
            $this->putJson('/api/provider/availability', [
                'is_available' => false,
                'unavailable_reason' => $reason,
            ])->assertOk()
                ->assertJsonPath('label', config('availability_labels.'.$reason));
        }

        $this->putJson('/api/provider/availability', [
            'is_available' => true,
        ])->assertOk()->assertJsonPath('label', config('availability_labels.available'));

        $eval = app(EligibilityService::class)->evaluateAvailability($provider->refresh());
        $this->assertTrue($eval['is_available']);
        $this->assertNull($eval['reason_code']);
        $this->assertSame(config('availability_labels.available'), $eval['label']);
    }

    public function test_every_availability_change_writes_audit_event(): void
    {
        [$user] = $this->providerReady('+2348050000003');
        Sanctum::actingAs($user);

        $before = AuditEvent::query()->where('action', 'availability.updated')->count();

        $this->putJson('/api/provider/availability', [
            'is_available' => false,
            'unavailable_reason' => 'offline',
        ])->assertOk();

        $this->assertSame(
            $before + 1,
            AuditEvent::query()->where('action', 'availability.updated')->count()
        );
    }

    public function test_get_availability_returns_label(): void
    {
        [$user] = $this->providerReady('+2348050000004');
        Sanctum::actingAs($user);

        $this->getJson('/api/provider/availability')
            ->assertOk()
            ->assertJsonStructure(['is_available', 'unavailable_reason', 'label']);
    }

    public function test_first_availability_put_creates_row_transactionally_with_audit(): void
    {
        [$user, $provider] = $this->providerReady('+2348050000005');
        Sanctum::actingAs($user);

        $this->assertDatabaseMissing('provider_availability', [
            'provider_id' => $provider->id,
        ]);

        $this->putJson('/api/provider/availability', [
            'is_available' => true,
        ])->assertOk()->assertJsonPath('is_available', true);

        $this->assertDatabaseHas('provider_availability', [
            'provider_id' => $provider->id,
            'is_available' => 1,
        ]);
        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'availability.updated')
                ->where('actor_user_id', $user->id)
                ->exists()
        );
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function providerReady(string $phone): array
    {
        $user = User::factory()->create(['phone' => $phone]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Avail Pro',
            'profile_type' => 'individual',
            'onboarding_state' => 'details_submitted',
        ]);

        return [$user, $provider];
    }
}
