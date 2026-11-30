<?php

namespace App\Mail;

use App\Models\Communication;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class CommunicationMail extends Mailable
{
    use SerializesModels;

    public function __construct(public Communication $communication) {}

    public function envelope(): Envelope
    {
        $sender = $this->storedSender();

        return new Envelope(
            from: new Address($sender['from_address'], $sender['from_name'] !== '' ? $sender['from_name'] : null),
            subject: $this->communication->subject ?: __('Communications'),
        );
    }

    /**
     * @return array{from_name: string, from_address: string}
     */
    private function storedSender(): array
    {
        $sender = [
            'from_name' => trim((string) $this->communication->from_name),
            'from_address' => trim((string) $this->communication->from_address),
        ];

        if ($sender['from_address'] === '')
        {
            throw new RuntimeException(__('Configurá el remitente de email en Configuración antes de enviar.'));
        }

        return $sender;
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.communication',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $attachments = [];

        foreach ($this->communication->getMedia('attachments') as $media)
        {
            $path = $media->getPath();
            if (! is_string($path) || $path === '' || ! file_exists($path))
            {
                continue;
            }

            $attachments[] = Attachment::fromPath($path)
                ->as($media->file_name)
                ->withMime($media->mime_type);
        }

        return $attachments;
    }
}
