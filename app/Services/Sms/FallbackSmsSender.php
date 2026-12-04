<?php

namespace App\Services\Sms;

use App\Contracts\SmsSender;
use App\Exceptions\SmsDeliveryException;
use Illuminate\Support\Facades\Log;

/**
 * Tries the primary SMS driver, then an optional fallback on SmsDeliveryException.
 */
class FallbackSmsSender implements SmsSender
{
    public function __construct(
        private readonly SmsSender $primary,
        private readonly ?SmsSender $fallback = null,
    ) {}

    public function send(string $phone, string $code): void
    {
        try {
            $this->primary->send($phone, $code);
        } catch (SmsDeliveryException $e) {
            $this->tryFallback(
                operation: 'send',
                phone: $phone,
                primaryError: $e,
                call: fn (SmsSender $sender) => $sender->send($phone, $code),
            );
        }
    }

    public function sendMessage(string $phone, string $message): void
    {
        try {
            $this->primary->sendMessage($phone, $message);
        } catch (SmsDeliveryException $e) {
            $this->tryFallback(
                operation: 'sendMessage',
                phone: $phone,
                primaryError: $e,
                call: fn (SmsSender $sender) => $sender->sendMessage($phone, $message),
            );
        }
    }

    /**
     * @param  callable(SmsSender): void  $call
     */
    private function tryFallback(
        string $operation,
        string $phone,
        SmsDeliveryException $primaryError,
        callable $call,
    ): void {
        if ($this->fallback === null) {
            throw $primaryError;
        }

        Log::warning('Primary SMS driver failed; attempting fallback', [
            'operation' => $operation,
            'phone' => $phone,
            'primary_code' => $primaryError->codeKey,
            'primary_message' => $primaryError->getMessage(),
            'fallback' => $this->fallback::class,
        ]);

        try {
            $call($this->fallback);
        } catch (SmsDeliveryException $fallbackError) {
            Log::warning('Fallback SMS driver also failed', [
                'operation' => $operation,
                'phone' => $phone,
                'fallback_code' => $fallbackError->codeKey,
                'fallback_message' => $fallbackError->getMessage(),
            ]);

            throw $fallbackError;
        }
    }
}
