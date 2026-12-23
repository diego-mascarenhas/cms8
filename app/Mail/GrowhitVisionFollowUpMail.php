<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class GrowhitVisionFollowUpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $summary,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Resumen de tu charla en Growhit',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.growhit-vision-follow-up',
        );
    }
}
