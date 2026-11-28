<?php

namespace App\Services;

use App\Contracts\SmsSender;
use App\Exceptions\SmsDeliveryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Termii Messaging API sender.
 *
 * Note: Packagist has no package named `termii/termii-php`. This implementation
 * calls Termii's HTTP API directly via Laravel's HTTP client.
 */
class TermiiSmsSender implements SmsSender
{
    public function send(string $phone, string $code): void
    {
        $this->sendMessage(
            $phone,
            "Your Rodwork verification code is {$code}. It expires in 10 minutes.",
        );
    }

    public function sendMessage(string $phone, string $message): void
    {
        $apiKey = (string) config('termii.api_key');
        if ($apiKey === '') {
            throw new SmsDeliveryException(
                'SMS is not configured. Missing Termii API key.',
                'sms_not_configured',
            );
        }

        $to = $this->normalizePhone($phone);

        try {
            $response = Http::baseUrl((string) config('termii.base_url'))
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post('/api/sms/send', [
                    'api_key' => $apiKey,
                    'to' => $to,
                    'from' => (string) config('termii.sender_id', 'Rodwork'),
                    'sms' => $message,
                    'type' => 'plain',
                    'channel' => (string) config('termii.channel', 'generic'),
                ]);
        } catch (ConnectionException $e) {
            throw new SmsDeliveryException(
                'Could not reach the SMS provider. Check your connection and try again.',
                'sms_network_error',
                previous: $e,
            );
        }

        if ($response->successful()) {
            $body = $response->json();
            $messageText = is_array($body) ? (string) ($body['message'] ?? '') : '';
            if ($messageText !== '' && stripos($messageText, 'successfully') !== false) {
                return;
            }
            // Some Termii success payloads omit the word "Successfully" but still 200.
            if (is_array($body) && isset($body['message_id'])) {
                return;
            }
            if ($response->status() === 200 && is_array($body) && ! isset($body['code'])) {
                return;
            }
        }

        throw $this->mapFailure($response->status(), $response->json());
    }

    /**
     * Termii expects international format without a leading '+'.
     */
    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return $digits !== '' ? $digits : $phone;
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function mapFailure(int $status, ?array $body): SmsDeliveryException
    {
        $code = is_array($body) ? (string) ($body['code'] ?? $body['message'] ?? '') : '';
        $rawMessage = is_array($body) ? (string) ($body['message'] ?? '') : '';

        $normalized = strtolower($code.' '.$rawMessage);

        if (str_contains($normalized, 'api key') || str_contains($normalized, 'unauthorized') || $status === 401) {
            return new SmsDeliveryException(
                'SMS provider rejected the API key. Check TERMII_API_KEY.',
                'sms_invalid_api_key',
                $status,
            );
        }

        if (str_contains($normalized, 'insufficient') || str_contains($normalized, 'balance')) {
            return new SmsDeliveryException(
                'SMS provider balance is too low to send messages.',
                'sms_insufficient_balance',
                $status,
            );
        }

        if (str_contains($normalized, 'sender') || str_contains($normalized, 'from')) {
            return new SmsDeliveryException(
                'SMS sender ID is invalid or not approved.',
                'sms_invalid_sender',
                $status,
            );
        }

        if ($status >= 500) {
            return new SmsDeliveryException(
                'SMS provider is temporarily unavailable. Try again shortly.',
                'sms_provider_unavailable',
                $status,
            );
        }

        return new SmsDeliveryException(
            $rawMessage !== '' ? $rawMessage : 'SMS could not be delivered.',
            'sms_delivery_failed',
            $status,
        );
    }
}
