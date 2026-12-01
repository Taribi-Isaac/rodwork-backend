<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminStaffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(AdminUserSeeder::class);
    }

    public function test_admin_with_staff_manage_can_list_create_update_and_deactivate(): void
    {
        $admin = User::query()->where('email', 'admin@rodworkapp.com')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/roles')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Moderator']);

        $list = $this->getJson('/api/admin/staff')->assertOk();
        $this->assertGreaterThanOrEqual(1, count($list->json('data')));

        $created = $this->postJson('/api/admin/staff', [
            'name' => 'Mod User',
            'email' => 'mod@rodworkapp.com',
            'role' => 'Moderator',
            'password' => 'password123',
        ])->assertCreated();

        $staffId = $created->json('staff.id');
        $this->assertSame('Moderator', $created->json('staff.role'));
        $this->assertSame('active', $created->json('staff.account_status'));

        $this->patchJson('/api/admin/staff/'.$staffId, [
            'role' => 'Taxonomy Editor',
        ])->assertOk()
            ->assertJsonPath('staff.role', 'Taxonomy Editor');

        $this->patchJson('/api/admin/staff/'.$staffId, [
            'account_status' => 'suspended',
        ])->assertOk()
            ->assertJsonPath('staff.account_status', 'suspended');

        $this->deleteJson('/api/admin/staff/'.$staffId)
            ->assertOk()
            ->assertJsonPath('staff.account_status', 'suspended');
    }

    public function test_cannot_deactivate_last_super_admin(): void
    {
        $admin = User::query()->where('email', 'admin@rodworkapp.com')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->deleteJson('/api/admin/staff/'.$admin->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 'last_super_admin');
    }

    public function test_super_admin_can_create_another_super_admin(): void
    {
        $admin = User::query()->where('email', 'admin@rodworkapp.com')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/staff', [
            'name' => 'Second Super',
            'email' => 'super2@rodworkapp.com',
            'role' => 'Super Administrator',
            'password' => 'password123',
        ])
            ->assertCreated()
            ->assertJsonPath('staff.role', 'Super Administrator')
            ->assertJsonPath('staff.account_status', 'active');
    }

    public function test_staff_manage_required(): void
    {
        $user = User::factory()->create([
            'email' => 'plain@rodworkapp.com',
            'phone' => '+2348011111111',
        ]);
        $permId = DB::table('permissions')->where('name', 'moderation.review')->value('id');
        DB::table('user_permission')->insert([
            'user_id' => $user->id,
            'permission_id' => $permId,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/admin/staff')
            ->assertStatus(403);
    }

    public function test_me_permissions_returns_effective_permissions(): void
    {
        $admin = User::query()->where('email', 'admin@rodworkapp.com')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/me/permissions')
            ->assertOk()
            ->assertJsonPath('is_super_administrator', true)
            ->assertJsonFragment(['staff.manage']);
    }
}
