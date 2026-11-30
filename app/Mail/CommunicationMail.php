<?php

namespace App\Mail;

use App\Models\Communication;
use App\Models\Team;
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
        $sender = $this->teamSender();

        return new Envelope(
            from: new Address($sender['from_address'], $sender['from_name'] !== '' ? $sender['from_name'] : null),
            subject: $this->communication->subject ?: __('Communications'),
        );
    }

    /**
     * @return array{from_name: string, from_address: string}
     */
    private function teamSender(): array
    {
        $team = $this->communication->team;
        $sender = $team instanceof Team
            ? $team->getCommunicationEmailSender()
            : ['from_name' => '', 'from_address' => ''];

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
