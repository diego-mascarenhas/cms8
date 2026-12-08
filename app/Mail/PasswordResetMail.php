<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array{key: string, name: string, logo_url: string, home_url: string}  $brand
     */
    public function __construct(
        public string $resetUrl,
        public array $brand,
        public int $expireMinutes = 60,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('Reset Password Notification'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.password-reset',
            with: [
                'resetUrl' => $this->resetUrl,
                'appName' => $this->brand['name'],
                'logoUrl' => $this->brand['logo_url'],
                'homeUrl' => $this->brand['home_url'],
                'expireMinutes' => $this->expireMinutes,
            ],
        );
    }
}
