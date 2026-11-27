<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RecoveryEmailMailable extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $token,
        public readonly string $verifyUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Verify your Rodwork recovery email',
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.recovery-email',
            with: [
                'token' => $this->token,
                'verifyUrl' => $this->verifyUrl,
            ],
        );
    }
}
