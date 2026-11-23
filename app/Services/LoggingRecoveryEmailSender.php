<?php

namespace App\Services;

use App\Contracts\RecoveryEmailSender;
use Illuminate\Support\Facades\Log;

/**
 * Dev-only email stub: writes the verification token to the application log.
 */
class LoggingRecoveryEmailSender implements RecoveryEmailSender
{
    public function send(string $email, string $token): void
    {
        Log::info('Recovery email verification token (dev stub)', [
            'email' => $email,
            'token' => $token,
        ]);
    }
}
