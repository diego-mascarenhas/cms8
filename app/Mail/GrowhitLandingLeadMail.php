<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class GrowhitLandingLeadMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $leadName,
        public string $sourceLabel,
        public string $submittedAt,
        public ?string $leadSurname = null,
        public ?string $leadEmail = null,
        public ?string $leadPhone = null,
        public ?string $leadBusiness = null,
    ) {}

    public function envelope(): Envelope
    {
        $who = trim($this->leadName.' '.($this->leadSurname ?? ''));

        return new Envelope(
            subject: $this->sourceLabel.' — '.$who,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.growhit-landing-lead',
        );
    }

    /**
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
