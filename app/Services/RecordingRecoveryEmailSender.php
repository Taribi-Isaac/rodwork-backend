<?php

namespace App\Services;

use App\Contracts\RecoveryEmailSender;

/**
 * Test double that records the last recovery-email token per address.
 */
class RecordingRecoveryEmailSender implements RecoveryEmailSender
{
    /** @var array<string, string> */
    public array $tokensByEmail = [];

    public function send(string $email, string $token): void
    {
        $this->tokensByEmail[$email] = $token;
    }

    public function lastTokenFor(string $email): ?string
    {
        return $this->tokensByEmail[$email] ?? null;
    }
}
