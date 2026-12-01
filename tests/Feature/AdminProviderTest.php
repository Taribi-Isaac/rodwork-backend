<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_admin_can_list_providers_with_pagination_and_filters(): void
    {
        $admin = $this->makeAdminWithPermission('provider.suspend');

        ProviderProfile::factory()->create([
            'display_name' => 'Alpha Mobile',
            'onboarding_state' => ProviderProfile::STATE_DETAILS_SUBMITTED,
            'is_mobile' => true,
        ]);
        ProviderProfile::factory()->create([
            'display_name' => 'Beta Workshop',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_mobile' => false,
        ]);
        ProviderProfile::factory()->create([
            'display_name' => 'Gamma Pending',
            'onboarding_state' => ProviderProfile::STATE_REGISTERED,
            'is_mobile' => true,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/providers?per_page=2')
            ->assertOk()
            ->assertJsonPath('per_page', 2)
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure([
                'data' => [
                    ['id', 'display_name', 'onboarding_state', 'is_mobile', 'account_status', 'created_at'],
                ],
                'current_page',
                'total',
            ]);

        $filtered = $this->getJson('/api/admin/providers?onboarding_state=details_submitted')
            ->assertOk();

        $this->assertSame(1, $filtered->json('total'));
        $this->assertSame('Alpha Mobile', $filtered->json('data.0.display_name'));

        $search = $this->getJson('/api/admin/providers?q=Beta')
            ->assertOk();
        $this->assertSame(1, $search->json('total'));
        $this->assertSame('Beta Workshop', $search->json('data.0.display_name'));
    }

    public function test_non_admin_cannot_list_providers(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/admin/providers')
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_admin_can_view_provider_detail(): void
    {
        $admin = $this->makeAdminWithPermission('provider.suspend');
        $provider = ProviderProfile::factory()->create([
            'display_name' => 'Detail Provider',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_mobile' => true,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/providers/'.$provider->id)
            ->assertOk()
            ->assertJsonPath('provider.id', $provider->id)
            ->assertJsonPath('provider.display_name', 'Detail Provider')
            ->assertJsonStructure([
                'provider' => [
                    'id',
                    'display_name',
                    'onboarding_state',
                    'is_mobile',
                    'user' => ['id', 'phone', 'email', 'account_status'],
                    'coverage_areas',
                    'services',
                ],
            ]);
    }

    public function test_suspend_requires_permission(): void
    {
        $provider = ProviderProfile::factory()->create([
            'display_name' => 'To Suspend',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_mobile' => true,
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/admin/providers/'.$provider->id.'/suspend')
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');

        $provider->refresh();
        $this->assertSame(ProviderProfile::STATE_DISCOVERABLE, $provider->onboarding_state);
    }

    public function test_admin_can_suspend_provider(): void
    {
        $admin = $this->makeAdminWithPermission('provider.suspend');
        $provider = ProviderProfile::factory()->create([
            'display_name' => 'Live Provider',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_mobile' => false,
        ]);
        $this->assertSame('active', $provider->user->account_status);

        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/providers/'.$provider->id.'/suspend', [
            'reason' => 'policy_violation',
        ])
            ->assertOk()
            ->assertJsonPath('state', 'suspended')
            ->assertJsonPath('provider.onboarding_state', 'suspended')
            ->assertJsonPath('provider.account_status', 'suspended');

        $provider->refresh();
        $this->assertSame(ProviderProfile::STATE_SUSPENDED, $provider->onboarding_state);
        $this->assertFalse($provider->is_discoverable);
        $this->assertSame('suspended', $provider->user->fresh()->account_status);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'provider.suspended')->exists()
        );
    }

    public function test_admin_can_reinstate_provider(): void
    {
        $admin = $this->makeAdminWithPermission('provider.reinstate');
        $provider = ProviderProfile::factory()->create([
            'display_name' => 'Suspended Provider',
            'onboarding_state' => ProviderProfile::STATE_SUSPENDED,
            'is_discoverable' => false,
            'is_mobile' => true,
        ]);
        $provider->user->forceFill(['account_status' => 'suspended'])->save();

        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/providers/'.$provider->id.'/reinstate', [
            'reason' => 'appeal_upheld',
        ])
            ->assertOk()
            ->assertJsonPath('state', 'details_submitted')
            ->assertJsonPath('provider.onboarding_state', 'details_submitted')
            ->assertJsonPath('provider.account_status', 'active');

        $provider->refresh();
        $this->assertSame(ProviderProfile::STATE_DETAILS_SUBMITTED, $provider->onboarding_state);
        $this->assertFalse($provider->is_discoverable);
        $this->assertSame('active', $provider->user->fresh()->account_status);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'provider.reinstated')->exists()
        );
    }

    public function test_account_status_filter(): void
    {
        $admin = $this->makeAdminWithPermission('provider.suspend');

        $active = ProviderProfile::factory()->create([
            'display_name' => 'Active One',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
        ]);
        $suspended = ProviderProfile::factory()->create([
            'display_name' => 'Suspended One',
            'onboarding_state' => ProviderProfile::STATE_SUSPENDED,
        ]);
        $suspended->user->forceFill(['account_status' => 'suspended'])->save();

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/providers?account_status=suspended')
            ->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame($suspended->id, $response->json('data.0.id'));
        $this->assertNotSame($active->id, $response->json('data.0.id'));
    }

    private function makeAdminWithPermission(string $permission): User
    {
        $admin = User::factory()->create([
            'email' => 'staff-'.uniqid('', true).'@rodworkapp.com',
            'phone' => '+23480'.random_int(10000000, 99999999),
        ]);

        $permissionId = DB::table('permissions')->where('name', $permission)->value('id');
        $this->assertNotNull($permissionId);

        DB::table('user_permission')->insert([
            'user_id' => $admin->id,
            'permission_id' => $permissionId,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $admin;
    }
}
