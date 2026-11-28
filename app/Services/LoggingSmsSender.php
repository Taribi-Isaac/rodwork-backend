<?php

namespace App\Services;

use App\Contracts\SmsSender;
use Illuminate\Support\Facades\Log;

/**
 * Dev-only SMS stub: writes the OTP code to the application log.
 */
class LoggingSmsSender implements SmsSender
{
    public function send(string $phone, string $code): void
    {
        Log::info('OTP SMS (dev stub)', [
            'phone' => $phone,
            'code' => $code,
        ]);
    }

    public function sendMessage(string $phone, string $message): void
    {
        Log::info('Transactional SMS (dev stub)', [
            'phone' => $phone,
            'message' => $message,
        ]);
    }
}
