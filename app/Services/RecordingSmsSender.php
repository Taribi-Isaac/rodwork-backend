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

    public function send(string $phone, string $code): void
    {
        $this->codesByPhone[$phone] = $code;
    }

    public function lastCodeFor(string $phone): ?string
    {
        return $this->codesByPhone[$phone] ?? null;
    }
}
