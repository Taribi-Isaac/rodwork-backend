<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\BlockedCustomer;
use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ModerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_customer_can_report_provider(): void
    {
        $customer = User::factory()->create();
        $provider = $this->makeDiscoverableProvider('+2348061000001');

        Sanctum::actingAs($customer);

        $this->postJson('/api/reports', [
            'provider_id' => $provider->id,
            'reason_category' => 'unprofessional',
            'description' => 'Rude on the call.',
        ])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('report.status', 'pending');

        $this->assertDatabaseHas('reports', [
            'reporter_user_id' => $customer->id,
            'reported_provider_id' => $provider->id,
            'reason_category' => 'unprofessional',
            'status' => 'pending',
        ]);
        $this->assertTrue(AuditEvent::query()->where('action', 'report_created')->exists());
    }

    public function test_provider_can_block_customer(): void
    {
        $customer = User::factory()->create();
        $provider = $this->makeDiscoverableProvider('+2348061000002');
        $owner = $provider->user;

        Sanctum::actingAs($owner);

        $this->postJson('/api/provider/block-customer', [
            'customer_user_id' => $customer->id,
        ])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('blocked.customer_user_id', $customer->id);

        $this->assertDatabaseHas('blocked_customers', [
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
        ]);
        $this->assertTrue(AuditEvent::query()->where('action', 'customer_blocked')->exists());
    }

    public function test_blocked_customer_gets_no_discovery_results_for_that_provider(): void
    {
        $customer = User::factory()->create();
        $provider = $this->makeDiscoverableProvider('+2348061000003', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 10000,
        ]);

        BlockedCustomer::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
        ]);

        // Unauthenticated discovery still sees the provider.
        $public = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.8156,
            'lng' => 7.0498,
        ]))->assertOk();
        $this->assertNotNull(
            collect($public->json('data'))->firstWhere('provider_id', $provider->id),
        );

        Sanctum::actingAs($customer);

        $blockedView = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.8156,
            'lng' => 7.0498,
        ]))->assertOk();

        $this->assertNull(
            collect($blockedView->json('data'))->firstWhere('provider_id', $provider->id),
            'Blocked customer must not see the blocking provider in discovery.',
        );
        $this->assertSame([], $blockedView->json('data'));
    }

    public function test_admin_can_resolve_report_with_suspend(): void
    {
        $customer = User::factory()->create();
        $provider = $this->makeDiscoverableProvider('+2348061000004');
        $admin = $this->makeAdminWithPermissions(['moderation.review', 'provider.suspend']);

        $report = Report::query()->forceCreate([
            'reporter_user_id' => $customer->id,
            'reported_provider_id' => $provider->id,
            'reason_category' => 'fraud',
            'description' => 'Asked for upfront cash.',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/reports')
            ->assertOk()
            ->assertJsonPath('data.0.id', $report->id)
            ->assertJsonPath('data.0.status', 'pending');

        $this->postJson('/api/admin/reports/'.$report->id.'/resolve', [
            'action' => 'suspend',
            'reason' => 'Confirmed fraud report',
        ])
            ->assertOk()
            ->assertJsonPath('report.status', 'resolved');

        $provider->refresh();
        $this->assertSame(ProviderProfile::STATE_SUSPENDED, $provider->onboarding_state);
        $this->assertSame('suspended', $provider->user->fresh()->account_status);
        $this->assertTrue(AuditEvent::query()->where('action', 'report_resolved')->exists());
    }

    public function test_admin_can_dismiss_report(): void
    {
        $customer = User::factory()->create();
        $provider = $this->makeDiscoverableProvider('+2348061000005');
        $admin = $this->makeAdminWithPermissions(['moderation.review']);

        $report = Report::query()->forceCreate([
            'reporter_user_id' => $customer->id,
            'reported_provider_id' => $provider->id,
            'reason_category' => 'other',
            'description' => 'Not sure',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/reports/'.$report->id.'/resolve', [
            'action' => 'dismiss',
            'reason' => 'Insufficient evidence',
        ])
            ->assertOk()
            ->assertJsonPath('report.status', 'dismissed');

        $provider->refresh();
        $this->assertSame(ProviderProfile::STATE_DISCOVERABLE, $provider->onboarding_state);
        $this->assertTrue(AuditEvent::query()->where('action', 'report_dismissed')->exists());
    }

    /**
     * @param  array<string, mixed>  $coverage
     */
    private function makeDiscoverableProvider(string $phone, array $coverage = []): ProviderProfile
    {
        $user = User::factory()->create([
            'phone' => $phone,
            'account_status' => 'active',
        ]);

        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Provider '.$phone,
            'profile_type' => 'individual',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => true,
            'unavailable_reason' => null,
            'updated_by_user_id' => $user->id,
        ]);

        $payload = array_merge([
            'provider_id' => $provider->id,
            'service_category_id' => null,
            'is_active' => true,
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 10000,
            'polygon_json' => null,
            'named_area' => null,
        ], $coverage);

        ProviderCoverageArea::query()->create($payload);

        return $provider->load('user');
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeAdminWithPermissions(array $permissions): User
    {
        $admin = User::factory()->create([
            'email' => 'mod-'.uniqid('', true).'@rodworkapp.com',
            'phone' => '+23480'.random_int(10000000, 99999999),
        ]);

        foreach ($permissions as $permission) {
            $permissionId = DB::table('permissions')->where('name', $permission)->value('id');
            $this->assertNotNull($permissionId, "Missing permission {$permission}");

            DB::table('user_permission')->insert([
                'user_id' => $admin->id,
                'permission_id' => $permissionId,
                'expires_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $admin;
    }
}
