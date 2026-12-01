<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(AdminUserSeeder::class);
    }

    public function test_admin_login_success_returns_token_and_user(): void
    {
        $response = $this->postJson('/api/admin/login', [
            'email' => 'admin@rodworkapp.com',
            'password' => 'password',
        ])->assertOk();

        $response->assertJsonStructure([
            'token',
            'user' => ['id', 'email', 'phone', 'account_status', 'roles'],
        ]);
        $this->assertSame('admin@rodworkapp.com', $response->json('user.email'));
        $this->assertContains('Super Administrator', $response->json('user.roles'));
        $this->assertNotEmpty($response->json('token'));
    }

    public function test_admin_login_wrong_password_returns_401(): void
    {
        $this->postJson('/api/admin/login', [
            'email' => 'admin@rodworkapp.com',
            'password' => 'wrong-password',
        ])->assertStatus(401)
            ->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_admin_login_unknown_email_returns_401(): void
    {
        $this->postJson('/api/admin/login', [
            'email' => 'nobody@rodworkapp.com',
            'password' => 'password',
        ])->assertStatus(401)
            ->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_mobile_otp_user_without_staff_role_cannot_admin_login(): void
    {
        User::query()->forceCreate([
            'phone' => '+2348111111111',
            'email' => 'customer@example.com',
            'password' => Hash::make('password'),
            'account_status' => 'active',
        ]);

        $this->postJson('/api/admin/login', [
            'email' => 'customer@example.com',
            'password' => 'password',
        ])->assertStatus(401)
            ->assertJsonPath('code', 'not_staff');
    }

    public function test_email_password_columns_nullable_for_otp_users(): void
    {
        $user = User::factory()->create([
            'email' => null,
            'password' => null,
        ]);

        $this->assertNull($user->fresh()->email);
        $this->assertNull($user->fresh()->password);
    }
}
