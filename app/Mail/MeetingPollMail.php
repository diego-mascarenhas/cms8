<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MeetingPollMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $dates
     */
    public function __construct(
        public string $guestName,
        public string $title,
        public array $dates,
        public string $url,
        public string $fromAddress,
        public string $fromName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->fromAddress, $this->fromName),
            subject: 'Disponibilidad: '.$this->title,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.meeting-poll',
            with: [
                'header' => 'Reunión',
            ],
        );
    }
}
