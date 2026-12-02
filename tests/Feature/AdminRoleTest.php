<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminRoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(AdminUserSeeder::class);
    }

    public function test_super_admin_can_create_role_with_permissions(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/admin/roles', [
            'name' => 'Support Lead',
            'permissions' => ['moderation.review', 'taxonomy.manage'],
        ])->assertCreated()
            ->assertJsonPath('role.name', 'Support Lead');

        $roleId = (int) $response->json('role.id');
        $this->assertDatabaseHas('roles', [
            'id' => $roleId,
            'name' => 'Support Lead',
            'is_super_administrator' => false,
        ]);

        $perms = $response->json('role.permissions');
        sort($perms);
        $this->assertSame(['moderation.review', 'taxonomy.manage'], $perms);

        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'role.created')
                ->where('target_type', 'role')
                ->where('target_id', $roleId)
                ->where('actor_user_id', $admin->id)
                ->exists()
        );
    }

    public function test_staff_manage_required(): void
    {
        $user = User::factory()->create([
            'email' => 'plain-role@rodworkapp.com',
            'phone' => '+2348011111199',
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

        $this->postJson('/api/admin/roles', [
            'name' => 'Should Fail',
            'permissions' => ['moderation.review'],
        ])->assertStatus(403);
    }

    public function test_update_role_name_works(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $role = Role::query()->where('name', 'Moderator')->firstOrFail();

        $this->patchJson('/api/admin/roles/'.$role->id, [
            'name' => 'Community Moderator',
        ])
            ->assertOk()
            ->assertJsonPath('role.name', 'Community Moderator');

        $this->assertDatabaseHas('roles', [
            'id' => $role->id,
            'name' => 'Community Moderator',
        ]);

        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'role.updated')
                ->where('target_id', $role->id)
                ->exists()
        );
    }

    public function test_full_permission_replace_works(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $role = Role::query()->where('name', 'Moderator')->firstOrFail();

        $this->patchJson('/api/admin/roles/'.$role->id, [
            'permissions' => ['taxonomy.manage', 'config.manage'],
        ])
            ->assertOk()
            ->assertJsonPath('role.permissions', ['config.manage', 'taxonomy.manage']);

        $attached = DB::table('role_permission')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('role_permission.role_id', $role->id)
            ->pluck('permissions.name')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['config.manage', 'taxonomy.manage'], $attached);

        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'role.updated')
                ->where('target_id', $role->id)
                ->exists()
        );
    }

    public function test_attach_already_attached_permission_is_idempotent(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $role = Role::query()->where('name', 'Moderator')->firstOrFail();
        $before = DB::table('role_permission')->where('role_id', $role->id)->count();

        $this->postJson('/api/admin/roles/'.$role->id.'/permissions', [
            'permissions' => ['moderation.review'],
        ])
            ->assertOk()
            ->assertJsonFragment(['moderation.review']);

        $after = DB::table('role_permission')->where('role_id', $role->id)->count();
        $this->assertSame($before, $after);

        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'role.permission_attached')
                ->where('target_id', $role->id)
                ->exists()
        );
    }

    public function test_delete_non_system_role_works(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $created = $this->postJson('/api/admin/roles', [
            'name' => 'Temporary Role',
            'permissions' => [],
        ])->assertCreated();

        $roleId = (int) $created->json('role.id');

        $this->deleteJson('/api/admin/roles/'.$roleId)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('roles', ['id' => $roleId]);

        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'role.deleted')
                ->where('target_id', $roleId)
                ->exists()
        );
    }

    public function test_delete_super_admin_role_rejected(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $role = Role::query()->where('is_super_administrator', true)->firstOrFail();

        $this->deleteJson('/api/admin/roles/'.$role->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 'system_role_protected');
    }

    public function test_detach_permission_from_super_admin_rejected(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $role = Role::query()->where('is_super_administrator', true)->firstOrFail();

        $this->deleteJson('/api/admin/roles/'.$role->id.'/permissions/staff.manage')
            ->assertStatus(422)
            ->assertJsonPath('code', 'system_role_protected');
    }

    public function test_delete_role_with_assigned_users_rejected(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $moderator = Role::query()->where('name', 'Moderator')->firstOrFail();

        $staff = User::factory()->create([
            'email' => 'mod-assigned@rodworkapp.com',
            'phone' => '+2348012222333',
            'account_status' => 'active',
        ]);
        DB::table('user_role')->insert([
            'user_id' => $staff->id,
            'role_id' => $moderator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->deleteJson('/api/admin/roles/'.$moderator->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 'role_has_users')
            ->assertJsonPath('assigned_users', 1);
    }

    public function test_mutations_write_audit_events(): void
    {
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $created = $this->postJson('/api/admin/roles', [
            'name' => 'Audit Role',
            'permissions' => ['config.manage'],
        ])->assertCreated();
        $roleId = (int) $created->json('role.id');

        $this->patchJson('/api/admin/roles/'.$roleId, [
            'name' => 'Audit Role Renamed',
        ])->assertOk();

        $this->postJson('/api/admin/roles/'.$roleId.'/permissions', [
            'permissions' => ['taxonomy.manage'],
        ])->assertOk();

        $this->deleteJson('/api/admin/roles/'.$roleId.'/permissions/config.manage')
            ->assertOk();

        $this->deleteJson('/api/admin/roles/'.$roleId)->assertOk();

        $actions = AuditEvent::query()
            ->where('target_type', 'role')
            ->where('target_id', $roleId)
            ->pluck('action')
            ->all();

        $this->assertContains('role.created', $actions);
        $this->assertContains('role.updated', $actions);
        $this->assertContains('role.permission_attached', $actions);
        $this->assertContains('role.permission_detached', $actions);
        $this->assertContains('role.deleted', $actions);
    }

    private function superAdmin(): User
    {
        return User::query()->where('email', 'admin@rodworkapp.com')->firstOrFail();
    }
}
