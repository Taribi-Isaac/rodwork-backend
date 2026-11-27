<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountClosureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_close_account_sets_status_revokes_tokens_and_audits(): void
    {
        $user = User::factory()->create(['account_status' => 'active']);
        $token = $user->createToken('mobile')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/account/close', ['reason' => 'leaving'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('closed', $user->fresh()->account_status);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'account.closed')
                ->where('actor_user_id', $user->id)
                ->exists()
        );

        // Application auth guards persist across HTTP test calls; clear them
        // so the revoked bearer token is actually re-evaluated.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/contacts/recent')
            ->assertUnauthorized();
    }

    public function test_close_account_closes_provider_profile(): void
    {
        $user = User::factory()->create(['account_status' => 'active']);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        Sanctum::actingAs($user);
        $this->postJson('/api/account/close')->assertOk();

        $fresh = $profile->fresh();
        $this->assertSame(ProviderProfile::STATE_CLOSED, $fresh->onboarding_state);
        $this->assertFalse((bool) $fresh->is_discoverable);
        $this->assertSame('closed', $user->fresh()->account_status);
    }

    public function test_close_account_requires_auth(): void
    {
        $this->postJson('/api/account/close')->assertUnauthorized();
    }
}
