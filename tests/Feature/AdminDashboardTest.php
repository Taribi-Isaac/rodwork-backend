<?php

namespace Tests\Feature;

use App\Models\ContactReference;
use App\Models\ProviderProfile;
use App\Models\Report;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(AdminUserSeeder::class);
    }

    public function test_dashboard_returns_counts(): void
    {
        $customer = User::factory()->create(['phone' => '+2348022222222']);
        $providerUser = User::factory()->create(['phone' => '+2348033333333']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        $ref = ContactReference::query()->create([
            'customer_user_id' => $customer->id,
            'provider_id' => $provider->id,
            'initiated_at' => now(),
            'provider_facing_visible_until' => now()->addDays(30),
            'ordinary_reference_expires_at' => now()->addDays(180),
        ]);

        Review::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'contact_reference_id' => $ref->id,
            'rating' => 5,
            'text' => 'Great',
        ]);

        Report::query()->create([
            'reporter_user_id' => $customer->id,
            'reported_provider_id' => $provider->id,
            'reason_category' => 'other',
            'description' => 'test',
        ]);

        $admin = User::query()->where('email', 'admin@rodworkapp.com')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'total_customers',
                'total_providers',
                'active_providers',
                'pending_reports',
                'total_reviews',
            ])
            ->assertJsonPath('total_providers', 1)
            ->assertJsonPath('active_providers', 1)
            ->assertJsonPath('total_reviews', 1)
            ->assertJsonPath('pending_reports', 1);
    }

    public function test_non_admin_cannot_access_dashboard(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }
}
