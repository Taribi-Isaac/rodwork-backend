<?php

namespace Tests\Unit;

use App\Contracts\SmsSender;
use App\Exceptions\SmsDeliveryException;
use App\Services\Sms\FallbackSmsSender;
use App\Services\Sms\RobaseSmsSender;
use App\Services\TermiiSmsSender;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FallbackSmsSenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.robase.api_key' => 'robe_test_key',
            'services.robase.base_url' => 'https://api.robase.dev',
            'services.robase.otp_ttl_seconds' => 600,
            'termii.api_key' => 'test_termii_key',
            'termii.sender_id' => 'Rodwork',
            'termii.channel' => 'generic',
            'termii.base_url' => 'https://api.ng.termii.com',
        ]);
    }

    public function test_falls_back_to_termii_when_robase_fails(): void
    {
        Http::fake([
            'api.robase.dev/v1/otp/send' => Http::response([
                'error' => [
                    'type' => 'rate_limited',
                    'message' => 'Too many requests',
                ],
            ], 429),
            'api.ng.termii.com/api/sms/send' => Http::response([
                'message_id' => 'termii-1',
                'message' => 'Successfully Sent',
            ], 200),
        ]);

        $sender = new FallbackSmsSender(
            primary: new RobaseSmsSender,
            fallback: new TermiiSmsSender,
        );

        $sender->send('+2348012345678', '654321');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.robase.dev/v1/otp/send');
        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://api.ng.termii.com/api/sms/send'
                && str_contains((string) ($data['sms'] ?? ''), '654321');
        });
    }

    public function test_rethrows_when_no_fallback_configured(): void
    {
        $primary = new class implements SmsSender
        {
            public function send(string $phone, string $code): void
            {
                throw new SmsDeliveryException('Primary failed', 'sms_delivery_failed');
            }

            public function sendMessage(string $phone, string $message): void
            {
                throw new SmsDeliveryException('Primary failed', 'sms_delivery_failed');
            }
        };

        $sender = new FallbackSmsSender(primary: $primary, fallback: null);

        $this->expectException(SmsDeliveryException::class);
        $this->expectExceptionMessage('Primary failed');
        $sender->send('+2348012345678', '111111');
    }

    public function test_rethrows_fallback_failure(): void
    {
        Http::fake([
            'api.robase.dev/v1/otp/send' => Http::response([
                'error' => [
                    'type' => 'unauthorized',
                    'message' => 'Bad key',
                ],
            ], 401),
            'api.ng.termii.com/api/sms/send' => Http::response([
                'message' => 'Invalid API key',
            ], 401),
        ]);

        $sender = new FallbackSmsSender(
            primary: new RobaseSmsSender,
            fallback: new TermiiSmsSender,
        );

        try {
            $sender->send('+2348012345678', '222222');
            $this->fail('Expected SmsDeliveryException');
        } catch (SmsDeliveryException $e) {
            $this->assertSame('sms_invalid_api_key', $e->codeKey);
        }
    }
}
