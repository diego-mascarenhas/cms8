<?php

namespace App\Mail;

use App\Enums\WhatsAppPauseReason;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WhatsAppAutoReplyPaused extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public string $teamName,
        public string $phone,
        public WhatsAppPauseReason $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'WhatsApp: asistente desactivado para un contacto · '.$this->teamName,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.whatsapp-auto-reply-paused',
        );
    }
}
