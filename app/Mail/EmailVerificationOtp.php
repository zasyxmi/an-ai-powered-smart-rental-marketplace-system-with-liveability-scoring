<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class EmailVerificationOtp extends Mailable
{
    public function __construct(
        #[\SensitiveParameter] public readonly string $code,
        public readonly string $recipientName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Verify your SmartRental email address');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.auth.email-otp', text: 'mail.auth.email-otp-text');
    }
}
