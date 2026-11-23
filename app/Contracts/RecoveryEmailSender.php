<?php

namespace App\Contracts;

interface RecoveryEmailSender
{
    /**
     * Deliver a recovery-email verification token.
     * No production email vendor yet — implementations may log only.
     */
    public function send(string $email, string $token): void;
}
