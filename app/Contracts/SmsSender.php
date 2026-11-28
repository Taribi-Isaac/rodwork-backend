<?php

namespace App\Contracts;

interface SmsSender
{
    /**
     * Deliver a plaintext OTP code to the given phone.
     * Production vendors are deferred (ARCH-D08); implementations may log only.
     */
    public function send(string $phone, string $code): void;

    /**
     * Deliver a free-form transactional SMS (reminders, closure notices, etc.).
     */
    public function sendMessage(string $phone, string $message): void;
}
