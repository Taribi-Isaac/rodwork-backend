<?php

namespace Tests\Feature;

use App\Models\ProviderProfile;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_account_status_is_not_mass_assignable(): void
    {
        $user = User::query()->forceCreate([
            'phone' => '+2348099000001',
            'account_status' => 'active',
        ]);

        $user->fill(['account_status' => 'suspended'])->save();

        $this->assertSame('active', $user->fresh()->account_status);
    }

    public function test_provider_discoverable_flags_are_not_mass_assignable(): void
    {
        $owner = User::factory()->create();
        $profile = ProviderProfile::query()->forceCreate([
            'user_id' => $owner->id,
            'onboarding_state' => ProviderProfile::STATE_REGISTERED,
            'is_discoverable' => false,
        ]);

        $profile->fill([
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ])->save();

        $profile->refresh();
        $this->assertSame(ProviderProfile::STATE_REGISTERED, $profile->onboarding_state);
        $this->assertFalse($profile->is_discoverable);
    }

    public function test_reports_endpoint_is_rate_limited_per_user(): void
    {
        $customer = User::factory()->create();
        $owner = User::factory()->create();
        $provider = ProviderProfile::factory()->create([
            'user_id' => $owner->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        Sanctum::actingAs($customer);
        RateLimiter::clear(md5('reports'.'reports:'.$customer->id));
        RateLimiter::clear('reports:reports:'.$customer->id);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/reports', [
                'provider_id' => $provider->id,
                'reason_category' => 'other',
                'description' => 'limit test '.$i,
            ])->assertCreated();
        }

        $this->postJson('/api/reports', [
            'provider_id' => $provider->id,
            'reason_category' => 'other',
            'description' => 'over limit',
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests');
    }

    public function test_customer_without_admin_access_cannot_hit_admin_routes(): void
    {
        $customer = User::factory()->create();
        Sanctum::actingAs($customer);

        $this->getJson('/api/admin/providers')->assertForbidden();
        $this->getJson('/api/admin/reports')->assertForbidden();
    }
}
