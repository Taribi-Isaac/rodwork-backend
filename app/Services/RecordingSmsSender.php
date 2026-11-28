<?php

namespace App\Services;

use App\Contracts\SmsSender;

/**
 * Test double that records the last OTP sent per phone.
 */
class RecordingSmsSender implements SmsSender
{
    /** @var array<string, string> */
    public array $codesByPhone = [];

    /** @var list<array{phone: string, message: string}> */
    public array $messages = [];

    public function send(string $phone, string $code): void
    {
        $this->codesByPhone[$phone] = $code;
    }

    public function sendMessage(string $phone, string $message): void
    {
        $this->messages[] = ['phone' => $phone, 'message' => $message];
        $this->codesByPhone[$phone] = $message;
    }

    public function lastCodeFor(string $phone): ?string
    {
        return $this->codesByPhone[$phone] ?? null;
    }

    public function lastMessageFor(string $phone): ?string
    {
        for ($i = count($this->messages) - 1; $i >= 0; $i--) {
            if ($this->messages[$i]['phone'] === $phone) {
                return $this->messages[$i]['message'];
            }
        }

        return null;
    }
}
