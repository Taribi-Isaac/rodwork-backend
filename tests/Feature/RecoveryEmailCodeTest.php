<?php

namespace Tests\Feature;

use App\Contracts\RecoveryEmailSender;
use App\Models\RecoveryEmailChallenge;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\RecordingRecoveryEmailSender;
use App\Services\RecoveryEmailService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RecoveryEmailCodeTest extends TestCase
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

    public function test_recovery_code_is_six_digits_and_expires_in_ten_minutes(): void
    {
        Carbon::setTestNow('2026-11-28 12:00:00');

        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/provider/onboarding/recovery-email/request', [
            'email' => 'chi@example.com',
        ])->assertOk()
            ->assertJsonPath('expires_in_seconds', 600);

        $code = $this->mail->lastTokenFor('chi@example.com');
        $this->assertNotNull($code);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);

        $challenge = RecoveryEmailChallenge::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertTrue(
            $challenge->expires_at->equalTo(now()->addMinutes(RecoveryEmailService::EXPIRES_MINUTES)),
        );
        $this->assertSame(0, (int) $challenge->attempts);
    }

    public function test_five_failed_attempts_invalidate_the_code(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/provider/onboarding/recovery-email/request', [
            'email' => 'attempts@example.com',
        ])->assertOk();

        $real = (string) $this->mail->lastTokenFor('attempts@example.com');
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

        try {
            $service->consume($user, $real);
            $this->fail('Expected invalidated recovery code to throw.');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame('recovery_token_invalid', $e->errorCode);
        }
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function providerUser(): array
    {
        $user = User::factory()->create(['phone' => '+2348055550101']);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Recovery Provider',
            'onboarding_state' => ProviderProfile::STATE_DETAILS_SUBMITTED,
        ]);

        return [$user, $profile];
    }
}
