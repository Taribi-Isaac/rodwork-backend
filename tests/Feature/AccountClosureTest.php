<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Models\AuditEvent;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\AccountClosureService;
use App\Services\RecordingSmsSender;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountClosureTest extends TestCase
{
    use RefreshDatabase;

    private RecordingSmsSender $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->sms = $this->app->make(SmsSender::class);
        $this->assertInstanceOf(RecordingSmsSender::class, $this->sms);
    }

    public function test_close_account_enters_pending_closure_grace(): void
    {
        $user = User::factory()->create(['account_status' => 'active', 'phone' => '+2348011110001']);
        $token = $user->createToken('mobile')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/account/close', ['reason' => 'No longer needed'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['expires_at']);

        $fresh = $user->fresh();
        $this->assertSame('pending_closure', $fresh->account_status);
        $this->assertNotNull($fresh->closure_requested_at);
        $this->assertSame('No longer needed', $fresh->closure_reason);
        $this->assertGreaterThan(0, $user->tokens()->count());
        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'account.closure_requested')
                ->where('actor_user_id', $user->id)
                ->exists()
        );
        $this->assertNotNull($this->sms->lastMessageFor('+2348011110001'));
    }

    public function test_close_account_hides_provider_but_keeps_onboarding_state(): void
    {
        $user = User::factory()->create(['account_status' => 'active']);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        Sanctum::actingAs($user);
        $this->postJson('/api/account/close', ['reason' => 'Privacy concerns'])->assertOk();

        $fresh = $profile->fresh();
        $this->assertSame(ProviderProfile::STATE_DISCOVERABLE, $fresh->onboarding_state);
        $this->assertFalse((bool) $fresh->is_discoverable);
        $this->assertSame('pending_closure', $user->fresh()->account_status);
    }

    public function test_cancel_closure_restores_active_and_discoverable(): void
    {
        $user = User::factory()->create([
            'account_status' => 'pending_closure',
            'closure_requested_at' => now()->subDay(),
            'closure_reason' => 'leaving',
        ]);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => false,
        ]);

        Sanctum::actingAs($user);
        $this->postJson('/api/account/cancel-closure')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('active', $user->fresh()->account_status);
        $this->assertNull($user->fresh()->closure_requested_at);
        $this->assertTrue((bool) $profile->fresh()->is_discoverable);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'account.closure_cancelled')->exists()
        );
    }

    public function test_pending_closure_user_can_login(): void
    {
        $phone = '+2348011110002';
        User::factory()->create([
            'phone' => $phone,
            'account_status' => 'pending_closure',
            'closure_requested_at' => now()->subDays(2),
            'closure_reason' => 'leaving',
        ]);

        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
        $code = $this->sms->lastCodeFor($phone);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $code,
        ])->assertOk()
            ->assertJsonPath('pending_closure', true)
            ->assertJsonPath('user.account_status', 'pending_closure')
            ->assertJsonStructure(['closure_expires_at']);
    }

    public function test_hard_close_after_30_days_anonymizes_pii(): void
    {
        Carbon::setTestNow('2026-11-28 12:00:00');

        $user = User::factory()->create([
            'phone' => '+2348011110003',
            'recovery_email' => 'gone@example.com',
            'recovery_email_verified_at' => now()->subMonth(),
            'account_status' => 'pending_closure',
            'closure_requested_at' => now()->subDays(AccountClosureService::GRACE_DAYS)->subHour(),
            'closure_reason' => 'No longer needed',
            'name' => 'Leaving User',
        ]);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => false,
            'profile_photo_path' => null,
        ]);

        Artisan::call('rodwork:hard-close-accounts');

        $fresh = $user->fresh();
        $this->assertSame('closed', $fresh->account_status);
        $this->assertNull($fresh->phone);
        $this->assertNull($fresh->recovery_email);
        $this->assertNull($fresh->recovery_email_verified_at);
        $this->assertNull($fresh->name);
        $this->assertSame(ProviderProfile::STATE_CLOSED, $profile->fresh()->onboarding_state);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'account.hard_closed')->exists()
        );
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_close_account_requires_reason_and_auth(): void
    {
        $this->postJson('/api/account/close')->assertUnauthorized();

        $user = User::factory()->create(['account_status' => 'active']);
        Sanctum::actingAs($user);
        $this->postJson('/api/account/close', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');
    }
}
