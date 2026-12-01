<?php

namespace Tests\Feature;

use App\Contracts\RecoveryEmailSender;
use App\Models\ProviderProfile;
use App\Models\RecoveryEmailChallenge;
use App\Models\User;
use App\Services\RecordingRecoveryEmailSender;
use App\Services\RecoveryEmailService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserRecoveryEmailTest extends TestCase
{
    use RefreshDatabase;

    private RecordingRecoveryEmailSender $mail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->mail = $this->app->make(RecoveryEmailSender::class);
        $this->assertInstanceOf(RecordingRecoveryEmailSender::class, $this->mail);
    }

    public function test_customer_can_request_and_verify_recovery_email(): void
    {
        $user = User::factory()->create(['phone' => '+2348012222001']);
        Sanctum::actingAs($user);

        $this->postJson('/api/user/recovery-email/request', [
            'email' => 'customer@example.com',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('expires_in', 600);

        $code = $this->mail->lastTokenFor('customer@example.com');
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);

        $this->postJson('/api/user/recovery-email/verify', [
            'email' => 'customer@example.com',
            'code' => $code,
        ])->assertOk()->assertJsonPath('success', true);

        $user->refresh();
        $this->assertSame('customer@example.com', $user->recovery_email);
        $this->assertNotNull($user->recovery_email_verified_at);
    }

    public function test_provider_can_request_and_verify_via_user_endpoint(): void
    {
        $user = User::factory()->create(['phone' => '+2348012222002']);
        ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DETAILS_SUBMITTED,
        ]);
        Sanctum::actingAs($user);

        $this->postJson('/api/user/recovery-email/request', [
            'email' => 'provider@example.com',
        ])->assertOk()->assertJsonPath('success', true);

        $code = $this->mail->lastTokenFor('provider@example.com');
        $this->postJson('/api/user/recovery-email/verify', [
            'email' => 'provider@example.com',
            'code' => $code,
        ])->assertOk()->assertJsonPath('success', true);

        $user->refresh();
        $this->assertSame('provider@example.com', $user->recovery_email);
        $this->assertNotNull($user->recovery_email_verified_at);
    }

    public function test_wrong_code_tracks_attempts_then_invalidates(): void
    {
        $user = User::factory()->create(['phone' => '+2348012222003']);
        Sanctum::actingAs($user);

        $this->postJson('/api/user/recovery-email/request', [
            'email' => 'attempts@example.com',
        ])->assertOk();

        // Exercise attempt tracking via service (avoids HTTP throttle on burst).
        $service = $this->app->make(RecoveryEmailService::class);
        for ($i = 0; $i < RecoveryEmailService::MAX_ATTEMPTS; $i++) {
            try {
                $service->consume($user, '000000');
                $this->fail('Expected invalid recovery code to throw.');
            } catch (\App\Exceptions\ApiException $e) {
                $this->assertSame('recovery_token_invalid', $e->errorCode);
            }
        }

        $challenge = RecoveryEmailChallenge::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertSame(RecoveryEmailService::MAX_ATTEMPTS, (int) $challenge->attempts);
        $this->assertNotNull($challenge->consumed_at);
    }

    public function test_invalid_email_format_rejected(): void
    {
        $user = User::factory()->create(['phone' => '+2348012222004']);
        Sanctum::actingAs($user);

        $this->postJson('/api/user/recovery-email/request', [
            'email' => 'not-an-email',
        ])->assertStatus(422);
    }

    public function test_expired_code_rejected(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');
        $user = User::factory()->create(['phone' => '+2348012222005']);
        Sanctum::actingAs($user);

        $this->postJson('/api/user/recovery-email/request', [
            'email' => 'expire@example.com',
        ])->assertOk();
        $code = $this->mail->lastTokenFor('expire@example.com');

        Carbon::setTestNow(now()->addMinutes(11));

        $this->postJson('/api/user/recovery-email/verify', [
            'email' => 'expire@example.com',
            'code' => $code,
        ])->assertStatus(422);
    }

    public function test_show_returns_recovery_email_status(): void
    {
        $user = User::factory()->create([
            'phone' => '+2348012222006',
            'recovery_email' => 'status@example.com',
            'recovery_email_verified_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/user/recovery-email')
            ->assertOk()
            ->assertJsonPath('recovery_email', 'status@example.com')
            ->assertJsonStructure(['recovery_email', 'recovery_email_verified_at']);
    }

    public function test_unauthenticated_request_rejected(): void
    {
        $this->postJson('/api/user/recovery-email/request', [
            'email' => 'anon@example.com',
        ])->assertUnauthorized();
    }
}
