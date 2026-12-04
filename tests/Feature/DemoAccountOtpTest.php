<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Models\User;
use App\Services\OtpService;
use App\Services\RecordingSmsSender;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class DemoAccountOtpTest extends TestCase
{
    use RefreshDatabase;

    private RecordingSmsSender $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sms = $this->app->make(SmsSender::class);
        $this->assertInstanceOf(RecordingSmsSender::class, $this->sms);

        RateLimiter::clear(md5('otp-verify'.'otp-verify-ip:127.0.0.1'));
        RateLimiter::clear('otp-verify:otp-verify-ip:127.0.0.1');
        RateLimiter::clear(md5('otp-request'.'otp-ip:127.0.0.1'));
        RateLimiter::clear('otp-request:otp-ip:127.0.0.1');
        foreach (OtpService::DEMO_PHONES as $phone) {
            RateLimiter::clear(md5('otp-verify'.'otp-verify-phone:'.$phone));
            RateLimiter::clear('otp-verify:otp-verify-phone:'.$phone);
            RateLimiter::clear(md5('otp-request'.'otp-phone:'.$phone));
            RateLimiter::clear('otp-request:otp-phone:'.$phone);
        }
        RateLimiter::clear(md5('otp-verify'.'otp-verify-phone:+2348019999999'));
        RateLimiter::clear('otp-verify:otp-verify-phone:+2348019999999');
    }

    public function test_demo_otp_request_skips_sms_and_verify_accepts_fixed_code(): void
    {
        Mail::fake();
        $this->seed(DemoAccountSeeder::class);

        $phone = OtpService::DEMO_PHONES[0];

        $this->postJson('/api/auth/otp/request', ['phone' => $phone])
            ->assertOk()
            ->assertJsonPath('status', 'sent')
            ->assertJsonPath('expires_in_seconds', 600);

        $this->assertNull($this->sms->lastCodeFor($phone));
        $this->assertSame([], $this->sms->messages);
        Mail::assertNothingSent();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => OtpService::DEMO_OTP_CODE,
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'phone', 'account_status']])
            ->assertJsonPath('user.phone', $phone);
    }

    public function test_demo_account_accepts_fixed_otp_code(): void
    {
        $this->seed(DemoAccountSeeder::class);

        $phone = OtpService::DEMO_PHONES[0];

        $response = $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => OtpService::DEMO_OTP_CODE,
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'phone', 'account_status']])
            ->assertJsonPath('user.phone', $phone);

        $this->assertTrue(
            User::query()->where('phone', $phone)->where('is_demo', true)->exists()
        );
    }

    public function test_non_demo_account_rejects_fixed_otp_code(): void
    {
        $phone = '+2348019999999';
        User::query()->forceCreate([
            'phone' => $phone,
            'name' => 'Regular User',
            'account_status' => 'active',
            'is_demo' => false,
        ]);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => OtpService::DEMO_OTP_CODE,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid');
    }

    public function test_demo_phone_without_is_demo_flag_rejects_bypass(): void
    {
        $phone = OtpService::DEMO_PHONES[0];
        User::query()->forceCreate([
            'phone' => $phone,
            'name' => 'Not Flagged',
            'account_status' => 'active',
            'is_demo' => false,
        ]);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => OtpService::DEMO_OTP_CODE,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'otp_invalid');
    }
}
