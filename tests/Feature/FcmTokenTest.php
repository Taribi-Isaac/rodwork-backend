<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FcmTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_authenticated_user_can_store_fcm_token(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/user/fcm-token', [
            'token' => str_repeat('a', 40),
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertSame(str_repeat('a', 40), $user->fresh()->fcm_token);
    }

    public function test_fcm_token_requires_auth(): void
    {
        $this->postJson('/api/user/fcm-token', [
            'token' => str_repeat('b', 40),
        ])->assertUnauthorized();
    }
}
