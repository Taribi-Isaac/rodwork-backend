<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Models\AuditEvent;
use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\OtpService;
use App\Services\RecordingSmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class OtpAuthTest extends TestCase
{
    use RefreshDatabase;

    private RecordingSmsSender $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sms = $this->app->make(SmsSender::class);
        $this->assertInstanceOf(RecordingSmsSender::class, $this->sms);
        RateLimiter::clear('otp-phone:+2348010000001');
        RateLimiter::clear('otp-ip:127.0.0.1');
        $this->clearOtpVerifyLimits();
    }

    private function clearOtpVerifyLimits(?string $phone = null): void
    {
        // Named limiter keys are md5(limiterName + Limit::by key) when hashing is on.
        RateLimiter::clear(md5('otp-verify'.'otp-verify-ip:127.0.0.1'));
        RateLimiter::clear('otp-verify:otp-verify-ip:127.0.0.1');
        if ($phone !== null) {
            RateLimiter::clear(md5('otp-verify'.'otp-verify-phone:'.$phone));
            RateLimiter::clear('otp-verify:otp-verify-phone:'.$phone);
        }
    }

    public function test_otp_request_creates_hashed_code_not_plaintext(): void
    {
        $phone = '+2348010000001';

        $response = $this->postJson('/api/auth/otp/request', ['phone' => $phone]);

        $response->assertOk()
            ->assertJsonPath('status', 'sent')
            ->assertJsonPath('expires_in_seconds', 600);

        $challenge = OtpChallenge::query()->where('phone', $phone)->first();
        $this->assertNotNull($challenge);
        $this->assertNotSame($this->sms->lastCodeFor($phone), $challenge->code_hash);
        $this->assertTrue(Hash::check($this->sms->lastCodeFor($phone), $challenge->code_hash));
        $this->assertDatabaseMissing('otp_challenges', ['code_hash' => $this->sms->lastCodeFor($phone)]);
    }

    public function test_otp_request_rate_limits_per_phone_and_ip(): void
    {
        $phone = '+2348010000002';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
        }

        $this->postJson('/api/auth/otp/request', ['phone' => $phone])
            ->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests');
    }

    public function test_otp_verify_with_correct_code_issues_token_and_creates_user(): void
    {
        $phone = '+2348010000003';
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
        $code = $this->sms->lastCodeFor($phone);

        $response = $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $code,
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'phone', 'account_status']]);
        $this->assertDatabaseHas('users', ['phone' => $phone, 'account_status' => 'active']);
        $this->assertNotNull(OtpChallenge::query()->where('phone', $phone)->whereNotNull('consumed_at')->first());
    }

    public function test_otp_verify_with_incorrect_code_fails(): void
    {
        $phone = '+2348010000004';
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => '000000',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid')
            ->assertJsonPath('message', 'That code is incorrect.')
            ->assertJsonPath('attempts_remaining', 4);
    }

    public function test_otp_verify_with_expired_code_fails(): void
    {
        $phone = '+2348010000005';
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
        $code = $this->sms->lastCodeFor($phone);

        OtpChallenge::query()->where('phone', $phone)->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $code,
        ])->assertStatus(422)->assertJsonPath('status', 'error');
    }

    public function test_otp_verify_over_attempted_code_fails(): void
    {
        $phone = '+2348010000006';
        $this->clearOtpVerifyLimits($phone);
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
        $real = $this->sms->lastCodeFor($phone);
        $wrong = $real === '000000' ? '000001' : '000000';

        for ($i = 0; $i < OtpService::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/auth/otp/verify', [
                'phone' => $phone,
                'code' => $wrong,
            ])->assertStatus(422);
        }

        $challenge = OtpChallenge::query()->where('phone', $phone)->orderByDesc('id')->first();
        $this->assertNotNull($challenge);
        $this->assertNotNull($challenge->consumed_at);
        $this->assertSame(OtpService::MAX_ATTEMPTS, (int) $challenge->attempts);

        // Attempt-exhaustion path needs one more verify; clear IP throttle (5/min).
        $this->clearOtpVerifyLimits($phone);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $real,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'otp_attempts_exceeded')
            ->assertJsonPath('attempts_remaining', 0);
    }

    public function test_otp_verify_surfaces_attempts_remaining_countdown(): void
    {
        $phone = '+2348010000099';
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => '111111',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid')
            ->assertJsonPath('attempts_remaining', 4);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => '222222',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid')
            ->assertJsonPath('attempts_remaining', 3);
    }

    public function test_otp_verify_is_idempotent_for_same_still_valid_code(): void
    {
        $phone = '+2348010000007';
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
        $code = $this->sms->lastCodeFor($phone);

        $first = $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $code,
        ])->assertOk();

        $second = $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $code,
        ])->assertOk();

        $this->assertSame(1, User::query()->where('phone', $phone)->count());
        $this->assertSame(1, OtpChallenge::query()->where('phone', $phone)->whereNotNull('consumed_at')->count());

        $user = User::query()->where('phone', $phone)->first();
        $this->assertSame(1, $user->tokens()->where('name', 'mobile')->count());
        $this->assertNotSame($first->json('token'), $second->json('token'));
    }

    public function test_otp_verify_rejects_suspended_and_closed_users(): void
    {
        foreach (['suspended' => '+2348010000091', 'closed' => '+2348010000092'] as $status => $phone) {
            User::factory()->create([
                'phone' => $phone,
                'account_status' => $status,
            ]);

            $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
            $code = $this->sms->lastCodeFor($phone);

            $this->postJson('/api/auth/otp/verify', [
                'phone' => $phone,
                'code' => $code,
            ])->assertStatus(403)->assertJsonPath('code', 'account_'.$status);
        }
    }

    public function test_new_otp_request_invalidates_prior_and_writes_audit(): void
    {
        $phone = '+2348010000008';
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
        $firstId = OtpChallenge::query()->where('phone', $phone)->value('id');

        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();

        $this->assertNotNull(
            OtpChallenge::query()->whereKey($firstId)->whereNotNull('consumed_at')->first()
        );
        $this->assertTrue(
            AuditEvent::query()->where('action', 'otp.challenge_invalidated')->exists()
        );
    }
}
