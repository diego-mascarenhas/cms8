<?php

namespace App\Services\Communications;

use App\Contracts\WhatsAppGateway;
use App\Enums\CommunicationChannel;
use App\Exceptions\MissingCommunicationAttachmentException;
use App\Mail\CommunicationMail;
use App\Models\Communication;
use App\Models\Team;
use App\Services\MailBabyService;
use App\Services\WhatsApp\LocalWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppMessageService;
use App\Support\MediaFetchSignature;
use App\Traits\ConfiguresTeamMail;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class CommunicationSender
{
    use ConfiguresTeamMail;

    public function send(Communication $communication): void
    {
        $team = $communication->team;
        if (! $team)
        {
            throw new RuntimeException('Communication is missing a team.');
        }

        match ($communication->channel)
        {
            CommunicationChannel::Email => $this->sendEmail($communication, $team),
            CommunicationChannel::WhatsApp => $this->sendWhatsApp($communication, $team),
            CommunicationChannel::Sms => $this->sendSms($communication, $team),
        };
    }

    public function sendEmail(Communication $communication, Team $team): void
    {
        if (! $communication->recipient_email)
        {
            throw new RuntimeException('Recipient email is required for email communications.');
        }

        $this->rememberStoredSender($communication, $team);
        $sender = $this->resolveEmailSender($communication);
        $attachments = $this->mailBabyAttachments($communication);

        if (config('services.mailbaby.enabled') && config('services.mailbaby.api_key'))
        {
            try
            {
                $this->sendEmailViaMailBaby($communication, $sender, $attachments);

                return;
            } catch (\Throwable $exception)
            {
                Log::warning('Communications MailBaby API failed, falling back to SMTP', [
                    'communication_id' => $communication->id,
                    'error' => $exception->getMessage(),
                ]);

                if (! config('services.email.fallback_to_smtp', true))
                {
                    throw $exception;
                }
            }
        }

        $this->assertAttachmentsAreLocal($communication);
        $this->configureMailForTeam($team, false);
        Config::set('mail.from.address', $sender['from_address']);
        Config::set('mail.from.name', $sender['from_name']);
        Mail::purge('smtp');

        Mail::to($communication->recipient_email, $communication->recipient_name)
            ->send(new CommunicationMail($communication));
    }

    /**
     * Keep the From captured when the row was queued. Older rows without it
     * take the team sender once and store it, so a later send cannot pick up
     * another team's address from the worker.
     */
    private function rememberStoredSender(Communication $communication, Team $team): void
    {
        if (trim((string) $communication->from_address) !== '')
        {
            return;
        }

        $sender = $team->getCommunicationEmailSender();
        if ($sender['from_address'] === '')
        {
            return;
        }

        $communication->forceFill([
            'from_name' => $sender['from_name'] !== '' ? $sender['from_name'] : null,
            'from_address' => $sender['from_address'],
        ])->save();
    }

    /**
     * @return array{from_name: string, from_address: string}
     */
    private function resolveEmailSender(Communication $communication): array
    {
        $sender = [
            'from_name' => trim((string) $communication->from_name),
            'from_address' => trim((string) $communication->from_address),
        ];

        if ($sender['from_address'] === '')
        {
            throw new RuntimeException(__('Configurá el remitente de email en Configuración antes de enviar.'));
        }

        return $sender;
    }

    /**
     * @param  array{from_name: string, from_address: string}  $sender
     * @param  list<array{filename: string, data: string}>  $attachments
     */
    private function sendEmailViaMailBaby(Communication $communication, array $sender, array $attachments): void
    {
        $from = $sender['from_name'] !== ''
            ? $sender['from_name'].' <'.$sender['from_address'].'>'
            : $sender['from_address'];

        $emailData = [
            'to' => $communication->recipient_email,
            'from' => $from,
            'subject' => $communication->subject ?: __('Communications'),
            'body' => view('emails.communication', ['communication' => $communication])->render(),
            'message_id' => 'communication-'.$communication->id,
            'attachments' => $attachments,
        ];

        $result = app(MailBabyService::class)->sendEmail($emailData);
        if (! ($result['success'] ?? false))
        {
            throw new RuntimeException('MailBaby API request failed: '.($result['error'] ?? 'Unknown error'));
        }

        $communication->storeProviderTracking(
            'mailbaby',
            is_string($result['message_id'] ?? null) ? $result['message_id'] : null,
        );
    }

    /**
     * @return list<array{filename: string, data: string}>
     */
    private function mailBabyAttachments(Communication $communication): array
    {
        $attachments = [];

        foreach ($communication->getMedia('attachments') as $media)
        {
            $bytes = $this->attachmentBytes($communication, $media);
            if ($bytes === null)
            {
                throw new MissingCommunicationAttachmentException(
                    'No se pudo leer el adjunto '.$media->file_name.'.',
                );
            }

            $attachments[] = [
                'filename' => $media->file_name,
                'data' => base64_encode($bytes),
            ];
        }

        return $attachments;
    }

    private function assertAttachmentsAreLocal(Communication $communication): void
    {
        foreach ($communication->getMedia('attachments') as $media)
        {
            $path = $media->getPath();
            if (! is_string($path) || $path === '' || ! is_file($path))
            {
                throw new MissingCommunicationAttachmentException(
                    'No se pudo leer el adjunto '.$media->file_name.'.',
                );
            }
        }
    }

    private function attachmentBytes(Communication $communication, Media $media): ?string
    {
        $path = $media->getPath();
        if (is_string($path) && $path !== '' && is_file($path))
        {
            $bytes = file_get_contents($path);

            return is_string($bytes) ? $bytes : null;
        }

        $origin = trim((string) config('services.media.origin'));
        if ($origin === '')
        {
            return null;
        }

        $url = MediaFetchSignature::url($origin, $communication->id, $media->id);
        try
        {
            $response = Http::timeout(20)
                ->withHeaders(['Accept' => 'application/octet-stream'])
                ->get($url);
        } catch (\Throwable $exception)
        {
            Log::warning('Communications attachment fetch failed', [
                'communication_id' => $communication->id,
                'media_id' => $media->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful() || str_contains((string) $response->header('Content-Type'), 'application/json'))
        {
            Log::warning('Communications attachment fetch failed', [
                'communication_id' => $communication->id,
                'media_id' => $media->id,
                'status' => $response->status(),
            ]);

            return null;
        }

        $body = $response->body();
        if ($body === '' || strlen($body) > 10 * 1024 * 1024)
        {
            return null;
        }

        return $body;
    }

    public function sendWhatsApp(Communication $communication, Team $team): void
    {
        $to = (string) $communication->recipient_phone;
        if ($to === '')
        {
            throw new RuntimeException('Recipient phone is required for WhatsApp communications.');
        }

        $service = new WhatsAppMessageService($team);
        $attachments = $communication->getMedia('attachments');
        if ($attachments->isEmpty())
        {
            $service->sendWhatsApp($to, $communication->message, [
                'source' => 'communications',
                'communication_id' => $communication->id,
            ]);

            return;
        }

        $gateway = $this->whatsAppGateway($team, $service);

        foreach ($attachments->values() as $index => $media)
        {
            $caption = $index === 0 && trim($communication->message) !== ''
                ? $communication->message
                : null;

            if (! $gateway->sendMedia($to, $this->whatsAppMediaPath($media), $caption))
            {
                throw new RuntimeException(__('No se pudo enviar el archivo.'));
            }
        }
    }

    private function whatsAppGateway(Team $team, WhatsAppMessageService $service): WhatsAppGateway
    {
        if ($team->usesLocalWhatsApp() && $team->getWhatsAppServiceBaseUrl() !== '')
        {
            return new LocalWhatsAppGateway(
                $team->getWhatsAppServiceBaseUrl(),
                (string) config('whatsapp.local.webhook_secret'),
                $team->id,
            );
        }

        if (app()->bound(WhatsAppGateway::class))
        {
            return app(WhatsAppGateway::class);
        }

        return $service;
    }

    private function whatsAppMediaPath(Media $media): string
    {
        return 'storage/'.$media->getPathRelativeToRoot();
    }

    public function sendSms(Communication $communication, Team $team): void
    {
        $to = (string) $communication->recipient_phone;
        if ($to === '')
        {
            throw new RuntimeException('Recipient phone is required for SMS communications.');
        }

        $service = new WhatsAppMessageService($team);
        $service->sendSms($to, $communication->message);
    }
}
