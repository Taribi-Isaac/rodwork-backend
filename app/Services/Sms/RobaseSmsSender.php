<?php

namespace App\Services\Sms;

use App\Contracts\SmsSender;
use App\Exceptions\SmsDeliveryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Robase OTP + transactional SMS (https://api.robase.dev).
 *
 * OTP send accepts our generated `code` so Laravel's hashed challenge stays authoritative.
 */
class RobaseSmsSender implements SmsSender
{
    public function send(string $phone, string $code): void
    {
        $apiKey = (string) config('services.robase.api_key');
        if ($apiKey === '') {
            throw new SmsDeliveryException(
                'SMS is not configured. Missing Robase API key.',
                'sms_not_configured',
            );
        }

        $payload = [
            'phone_number' => $phone,
            'code' => $code,
            'code_length' => strlen($code),
            'ttl_seconds' => (int) config('services.robase.otp_ttl_seconds', 600),
        ];

        $this->postJson('/v1/otp/send', $payload, $apiKey);
    }

    public function sendMessage(string $phone, string $message): void
    {
        $apiKey = (string) config('services.robase.api_key');
        if ($apiKey === '') {
            throw new SmsDeliveryException(
                'SMS is not configured. Missing Robase API key.',
                'sms_not_configured',
            );
        }

        $this->postJson('/v1/sms/send', [
            'phone_number' => $phone,
            'message' => $message,
        ], $apiKey);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postJson(string $path, array $payload, string $apiKey): void
    {
        $baseUrl = rtrim((string) config('services.robase.base_url', 'https://api.robase.dev'), '/');

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'Idempotency-Key' => (string) Str::uuid(),
                ])
                ->timeout(15)
                ->post($path, $payload);
        } catch (ConnectionException $e) {
            throw new SmsDeliveryException(
                'Could not reach the SMS provider. Check your connection and try again.',
                'sms_network_error',
                previous: $e,
            );
        }

        if ($response->successful()) {
            $body = $response->json();
            if (is_array($body) && (($body['status'] ?? null) === 'pending' || isset($body['id']))) {
                return;
            }
            if ($response->status() === 200) {
                return;
            }
        }

        throw $this->mapFailure($response->status(), $response->json());
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function mapFailure(int $status, ?array $body): SmsDeliveryException
    {
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $type = (string) ($error['type'] ?? '');
        $rawMessage = (string) ($error['message'] ?? '');

        return match ($type) {
            'unauthorized' => new SmsDeliveryException(
                'SMS provider rejected the API key. Check ROBASE_API_KEY.',
                'sms_invalid_api_key',
                $status,
            ),
            'insufficient_credits' => new SmsDeliveryException(
                'SMS provider balance is too low to send messages.',
                'sms_insufficient_balance',
                $status,
            ),
            'invalid_phone', 'validation_error' => new SmsDeliveryException(
                $rawMessage !== '' ? $rawMessage : 'SMS phone number is invalid.',
                'sms_invalid_phone',
                $status,
            ),
            'rate_limited' => new SmsDeliveryException(
                'SMS provider rate limit exceeded. Try again shortly.',
                'sms_rate_limited',
                $status,
            ),
            'sender_id_required' => new SmsDeliveryException(
                'SMS sender ID is invalid or not approved.',
                'sms_invalid_sender',
                $status,
            ),
            default => new SmsDeliveryException(
                $rawMessage !== '' ? $rawMessage : 'SMS could not be delivered.',
                $status >= 500 ? 'sms_provider_unavailable' : 'sms_delivery_failed',
                $status,
            ),
        };
    }
}
