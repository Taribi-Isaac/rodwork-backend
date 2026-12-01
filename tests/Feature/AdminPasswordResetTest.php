<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(AdminUserSeeder::class);
    }

    public function test_super_admin_can_reset_staff_password(): void
    {
        $admin = User::query()->where('email', 'admin@rodworkapp.com')->firstOrFail();
        $staff = $this->makeStaffMember('mod@rodworkapp.com', 'Moderator');

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/staff/{$staff->id}/reset-password", [
            'new_password' => 'NewSecure1',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonMissing(['new_password' => 'NewSecure1'])
            ->assertJsonMissingPath('password');

        $staff->refresh();
        $this->assertTrue(Hash::check('NewSecure1', $staff->password));
        $this->assertFalse(Hash::check('password', $staff->password));

        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'password_reset')
                ->where('actor_user_id', $admin->id)
                ->where('target_id', $staff->id)
                ->exists()
        );
    }

    public function test_non_admin_cannot_reset_password(): void
    {
        $plain = User::factory()->create([
            'email' => 'plain-user@example.com',
            'account_status' => 'active',
        ]);
        $staff = $this->makeStaffMember('target@rodworkapp.com', 'Moderator');

        Sanctum::actingAs($plain);
        $this->postJson("/api/admin/staff/{$staff->id}/reset-password", [
            'new_password' => 'Whatever12',
        ])->assertForbidden();
    }

    private function makeStaffMember(string $email, string $roleName): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'password' => 'password',
            'account_status' => 'active',
        ]);
        $roleId = DB::table('roles')->where('name', $roleName)->value('id');
        DB::table('user_role')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
