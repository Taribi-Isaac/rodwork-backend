<?php

namespace Tests\Unit;

use App\Exceptions\SmsDeliveryException;
use App\Services\TermiiSmsSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TermiiSmsSenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'termii.api_key' => 'test_termii_key',
            'termii.sender_id' => 'Rodwork',
            'termii.channel' => 'generic',
            'termii.base_url' => 'https://api.ng.termii.com',
        ]);
    }

    public function test_send_success_posts_to_termii(): void
    {
        Http::fake([
            'api.ng.termii.com/api/sms/send' => Http::response([
                'message_id' => '12345',
                'message' => 'Successfully Sent',
                'balance' => 100,
                'user' => 'rodwork',
            ], 200),
        ]);

        (new TermiiSmsSender)->send('+2348091112233', '123456');

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://api.ng.termii.com/api/sms/send'
                && ($data['api_key'] ?? null) === 'test_termii_key'
                && ($data['to'] ?? null) === '2348091112233'
                && ($data['from'] ?? null) === 'Rodwork'
                && str_contains((string) ($data['sms'] ?? ''), '123456');
        });
    }

    public function test_invalid_api_key_maps_to_plain_language_exception(): void
    {
        Http::fake([
            'api.ng.termii.com/api/sms/send' => Http::response([
                'message' => 'Invalid API key',
                'code' => 'ok',
            ], 401),
        ]);

        try {
            (new TermiiSmsSender)->send('+2348091112233', '999999');
            $this->fail('Expected SmsDeliveryException');
        } catch (SmsDeliveryException $e) {
            $this->assertSame('sms_invalid_api_key', $e->codeKey);
            $this->assertStringContainsString('API key', $e->getMessage());
        }
    }

    public function test_network_error_maps_to_plain_language_exception(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        try {
            (new TermiiSmsSender)->send('+2348091112233', '111222');
            $this->fail('Expected SmsDeliveryException');
        } catch (SmsDeliveryException $e) {
            $this->assertSame('sms_network_error', $e->codeKey);
            $this->assertStringContainsString('Could not reach', $e->getMessage());
        }
    }

    public function test_missing_api_key_fails_fast(): void
    {
        config(['termii.api_key' => '']);

        try {
            (new TermiiSmsSender)->send('+2348091112233', '000000');
            $this->fail('Expected SmsDeliveryException');
        } catch (SmsDeliveryException $e) {
            $this->assertSame('sms_not_configured', $e->codeKey);
        }
    }
}
