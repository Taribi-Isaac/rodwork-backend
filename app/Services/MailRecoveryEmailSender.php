<?php

namespace App\Services;

use App\Contracts\RecoveryEmailSender;
use App\Mail\RecoveryEmailMailable;
use Illuminate\Support\Facades\Mail;

class MailRecoveryEmailSender implements RecoveryEmailSender
{
    public function send(string $email, string $token): void
    {
        $verifyUrl = rtrim((string) config('app.url'), '/')
            .'/api/provider/onboarding/recovery-email/verify?token='
            .urlencode($token);

        Mail::to($email)->send(new RecoveryEmailMailable($token, $verifyUrl));
    }
}
