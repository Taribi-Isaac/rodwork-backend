<?php

namespace Tests\Unit;

use App\Exceptions\SmsDeliveryException;
use App\Services\Sms\RobaseSmsSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RobaseSmsSenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.robase.api_key' => 'robe_test_key',
            'services.robase.base_url' => 'https://api.robase.dev',
            'services.robase.otp_ttl_seconds' => 600,
        ]);
    }

    public function test_send_success_posts_otp_to_robase(): void
    {
        Http::fake([
            'api.robase.dev/v1/otp/send' => Http::response([
                'id' => 'otp_123',
                'status' => 'pending',
            ], 200),
        ]);

        (new RobaseSmsSender)->send('+2348012345678', '123456');

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://api.robase.dev/v1/otp/send'
                && $request->hasHeader('Authorization', 'Bearer robe_test_key')
                && ($data['phone_number'] ?? null) === '+2348012345678'
                && ($data['code'] ?? null) === '123456'
                && ($data['code_length'] ?? null) === 6
                && ($data['ttl_seconds'] ?? null) === 600;
        });
    }

    public function test_provider_error_throws_sms_delivery_exception(): void
    {
        Http::fake([
            'api.robase.dev/v1/otp/send' => Http::response([
                'error' => [
                    'type' => 'insufficient_credits',
                    'message' => 'Not enough credits',
                ],
            ], 402),
        ]);

        try {
            (new RobaseSmsSender)->send('+2348012345678', '999999');
            $this->fail('Expected SmsDeliveryException');
        } catch (SmsDeliveryException $e) {
            $this->assertSame('sms_insufficient_balance', $e->codeKey);
        }
    }

    public function test_network_error_maps_to_plain_language_exception(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        try {
            (new RobaseSmsSender)->send('+2348012345678', '111222');
            $this->fail('Expected SmsDeliveryException');
        } catch (SmsDeliveryException $e) {
            $this->assertSame('sms_network_error', $e->codeKey);
            $this->assertStringContainsString('Could not reach', $e->getMessage());
        }
    }

    public function test_missing_api_key_fails_fast(): void
    {
        config(['services.robase.api_key' => '']);

        try {
            (new RobaseSmsSender)->send('+2348012345678', '000000');
            $this->fail('Expected SmsDeliveryException');
        } catch (SmsDeliveryException $e) {
            $this->assertSame('sms_not_configured', $e->codeKey);
        }
    }
}
