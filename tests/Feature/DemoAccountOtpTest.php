<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OtpService;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class DemoAccountOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear(md5('otp-verify'.'otp-verify-ip:127.0.0.1'));
        RateLimiter::clear('otp-verify:otp-verify-ip:127.0.0.1');
        foreach (OtpService::DEMO_PHONES as $phone) {
            RateLimiter::clear(md5('otp-verify'.'otp-verify-phone:'.$phone));
            RateLimiter::clear('otp-verify:otp-verify-phone:'.$phone);
        }
        RateLimiter::clear(md5('otp-verify'.'otp-verify-phone:+2348019999999'));
        RateLimiter::clear('otp-verify:otp-verify-phone:+2348019999999');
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
