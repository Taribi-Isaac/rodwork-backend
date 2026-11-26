<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin Paystack REST client.
 *
 * Note: Packagist has no `paystack/paystack-laravel` package. Rodwork uses
 * Laravel's HTTP client against the official Paystack API (same approach as
 * the related Rodnav backend).
 */
class PaystackService
{
    private const BASE_URL = 'https://api.paystack.co';

    public function secretKey(): string
    {
        $key = (string) config('services.paystack.secret_key', '');
        if ($key === '') {
            throw new ApiException(
                'paystack_not_configured',
                'Paystack secret key is not configured.',
                500,
            );
        }

        return $key;
    }

    public function publicKey(): string
    {
        return (string) config('services.paystack.public_key', '');
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{authorization_url: string, access_code: string, reference: string}
     */
    public function initialize(
        string $email,
        int $amountKobo,
        string $reference,
        string $callbackUrl,
        array $metadata = [],
    ): array {
        $response = Http::withToken($this->secretKey())
            ->acceptJson()
            ->post(self::BASE_URL.'/transaction/initialize', [
                'email' => $email,
                'amount' => $amountKobo,
                'reference' => $reference,
                'currency' => 'NGN',
                'callback_url' => $callbackUrl,
                'metadata' => $metadata,
            ]);

        if (! $response->successful() || ! ($response->json('status') === true)) {
            Log::warning('Paystack initialize failed', [
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            throw new ApiException(
                'paystack_initialize_failed',
                (string) ($response->json('message') ?? 'Could not start payment.'),
                502,
            );
        }

        $data = $response->json('data');
        if (! is_array($data)) {
            throw new ApiException('paystack_initialize_failed', 'Invalid Paystack response.', 502);
        }

        return [
            'authorization_url' => (string) ($data['authorization_url'] ?? ''),
            'access_code' => (string) ($data['access_code'] ?? ''),
            'reference' => (string) ($data['reference'] ?? $reference),
        ];
    }

    /**
     * @return array{status: string, amount: int|null, currency: string|null, reference: string|null, raw: array<string, mixed>}
     */
    public function verify(string $reference): array
    {
        $response = Http::withToken($this->secretKey())
            ->acceptJson()
            ->get(self::BASE_URL.'/transaction/verify/'.rawurlencode($reference));

        if (! $response->successful() || ! ($response->json('status') === true)) {
            Log::warning('Paystack verify failed', [
                'reference' => $reference,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            throw new ApiException(
                'paystack_verify_failed',
                (string) ($response->json('message') ?? 'Could not verify payment.'),
                502,
            );
        }

        $data = $response->json('data');
        if (! is_array($data)) {
            throw new ApiException('paystack_verify_failed', 'Invalid Paystack verify response.', 502);
        }

        return [
            'status' => (string) ($data['status'] ?? ''),
            'amount' => isset($data['amount']) ? (int) $data['amount'] : null,
            'currency' => isset($data['currency']) ? (string) $data['currency'] : null,
            'reference' => isset($data['reference']) ? (string) $data['reference'] : $reference,
            'raw' => $data,
        ];
    }

    public function signatureIsValid(string $rawBody, ?string $signatureHeader): bool
    {
        if ($signatureHeader === null || $signatureHeader === '') {
            return false;
        }

        $computed = hash_hmac('sha512', $rawBody, $this->secretKey());

        return hash_equals($computed, $signatureHeader);
    }
}
