<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

class ComposeMessage extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $subjectLine,
        public string $plainBody,
        public ?string $originalMessageId = null,
    ) {}

    public function headers(): Headers
    {
        $id = trim((string) $this->originalMessageId, ' <>');
        if (! filter_var($id, FILTER_VALIDATE_EMAIL))
        {
            return new Headers;
        }

        return new Headers(references: [$id], text: ['In-Reply-To' => '<'.$id.'>']);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: nl2br(e($this->plainBody)),
        );
    }
}
