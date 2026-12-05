<?php

namespace App\Mail;

use App\Auth\StaffPasswordReset;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class StaffPasswordResetMail extends Mailable
{
    public function __construct(
        public string $staffName,
        public string $organizationName,
        public string $resetUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset your Lingofy Admin password');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.staff-password-reset',
            text: 'emails.staff-password-reset-text',
            with: ['minutes' => StaffPasswordReset::LIFETIME_MINUTES],
        );
    }
}
