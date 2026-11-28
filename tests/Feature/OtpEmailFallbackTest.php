<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Exceptions\SmsDeliveryException;
use App\Mail\OtpEmailMailable;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OtpEmailFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_otp_falls_back_to_recovery_email_when_sms_fails(): void
    {
        Mail::fake();

        $this->app->instance(SmsSender::class, new class implements SmsSender
        {
            public function send(string $phone, string $code): void
            {
                throw new SmsDeliveryException('boom', 'sms_network_error');
            }

            public function sendMessage(string $phone, string $message): void
            {
                throw new SmsDeliveryException('boom', 'sms_network_error');
            }
        });

        User::factory()->create([
            'phone' => '+2348095550001',
            'recovery_email' => 'fallback@example.com',
        ]);

        $this->postJson('/api/auth/otp/request', ['phone' => '+2348095550001'])
            ->assertOk()
            ->assertJsonPath('status', 'sent');

        Mail::assertSent(OtpEmailMailable::class, function (OtpEmailMailable $mail) {
            return $mail->hasTo('fallback@example.com');
        });
    }
}
