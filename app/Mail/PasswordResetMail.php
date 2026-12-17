<?php

namespace App\Mail;

use App\Support\GrowhitGameMail;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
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
            from: $this->usesGrowhitShell()
                ? new Address((string) config('mail.from.address'), 'Growhit Game')
                : null,
            subject: __('Reset Password Notification'),
        );
    }

    public function content(): Content
    {
        if ($this->usesGrowhitShell())
        {
            return new Content(
                view: 'emails.growhit-game-password-reset',
                with: array_merge(GrowhitGameMail::viewData(), [
                    'resetUrl' => $this->resetUrl,
                    'expireMinutes' => $this->expireMinutes,
                    'notice' => 'Este enlace vence en '.$this->expireMinutes.' minutos. Si no pediste restablecer la contraseña, no hace falta hacer nada.',
                ]),
            );
        }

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

    private function usesGrowhitShell(): bool
    {
        return ($this->brand['key'] ?? '') === 'growhit';
    }
}
