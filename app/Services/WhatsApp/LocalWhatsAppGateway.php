<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppGateway;
use App\Helpers\WhatsAppOutboundText;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Team;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class LocalWhatsAppGateway implements WhatsAppGateway
{
    private ?string $lastSentMessageId = null;

    public function __construct(
        protected string $baseUrl,
        protected ?string $webhookSecret = null,
        protected ?int $teamId = null,
    ) {}

    public function lastSentMessageId(): ?string
    {
        return $this->lastSentMessageId;
    }

    private function statusUrl(): string
    {
        $url = rtrim($this->baseUrl, '/').'/status';
        if ($this->teamId !== null)
        {
            $url .= (str_contains($url, '?') ? '&' : '?').'team_id='.$this->teamId;
        }

        return $url;
    }

    private function sendBody(array $payload): array
    {
        if ($this->teamId !== null)
        {
            $payload['team_id'] = $this->teamId;
        }

        return $payload;
    }

    /** Return a diagnostic failure code, or null when the originating socket confirmed the ping. */
    public function acknowledgePing(string $to, string $messageId): ?string
    {
        try
        {
            $response = Http::timeout(10)
                ->post(rtrim($this->baseUrl, '/').'/send-message', $this->sendBody([
                    'to' => $to,
                    'ping_id' => $messageId,
                ]));
        } catch (ConnectionException)
        {
            return 'callback_unreachable';
        }

        if (! $response->successful())
        {
            return 'callback_http_'.$response->status();
        }

        return $response->json('ping') === true ? null : 'invalid_callback_response';
    }

    public function sendMessage(string $to, string $message, ?array $metadata = null, ?int $userId = null): mixed
    {
        if (! $this->isConfigured())
        {
            throw new \RuntimeException('Local WhatsApp service is not configured (check WHATSAPP_LOCAL_BASE_URL).');
        }

        app(WhatsAppCustomerServiceWindow::class)->assertOpen($to);

        $message = WhatsAppOutboundText::sanitize($message);

        $cleanTo = preg_replace('/[^0-9]/', '', $to);
        $response = Http::timeout(15)
            ->post(rtrim($this->baseUrl, '/').'/send-message', $this->sendBody([
                'to' => $cleanTo,
                'body' => $message,
            ]));

        if (! $response->successful())
        {
            Log::error('Local WhatsApp send failed', [
                'to' => $cleanTo,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            $reason = 'Local WhatsApp send failed: '.$response->body();
            $this->recordWhatsAppAttempt($cleanTo, $message, $reason, false);

            throw new \RuntimeException($reason);
        }

        $data = $response->json() ?? [];
        if (filter_var($data['skipped'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || (isset($metadata['client_message_id']) && ! app(WhatsAppInboxTextSender::class)->accepted($data)))
        {
            return $data;
        }

        $messageId = $data['id'] ?? $data['messageId'] ?? null;
        // message_sid is unique: use a fallback so we never insert duplicate null
        $messageSid = $messageId !== null && $messageId !== '' ? (string) $messageId : 'wa_'.uniqid('', true);

        $cleanFrom = '';
        if ($this->teamId !== null)
        {
            $teamNumber = Team::find($this->teamId)?->getWhatsAppFrom();
            $cleanFrom = $teamNumber !== null && $teamNumber !== '' ? preg_replace('/[^0-9]/', '', (string) $teamNumber) : '';
        }

        $conversation = Conversation::query()->firstOrCreate(
            ['message_sid' => $messageSid],
            [
                'channel' => 'whatsapp',
                'from' => $cleanFrom,
                'to' => $cleanTo,
                'body' => $message,
                'status' => 'sent',
                'direction' => 'outbound',
                'user_id' => $userId ?? auth()->id(),
                'metadata' => array_merge($metadata ?? [], ['source' => 'local_whatsapp']),
            ],
        );

        if (! $conversation->wasRecentlyCreated && isset($metadata['client_message_id'])
            && $conversation->direction === 'outbound' && $conversation->from === $cleanFrom && $conversation->to === $cleanTo
            && ! isset($conversation->metadata['client_message_id']))
        {
            $conversation->update(['metadata' => array_merge($conversation->metadata ?? [], $metadata)]);
        }

        $this->recordWhatsAppAttempt($cleanTo, $message, null, true);

        return $data;
    }

    public function sendMedia(string $to, string $mediaPath, ?string $caption = null): bool
    {
        if (! $this->isConfigured())
        {
            Log::error('Local WhatsApp send-media failed', [
                'reason' => 'not_configured',
                'to' => preg_replace('/[^0-9]/', '', $to),
            ]);

            return false;
        }

        app(WhatsAppCustomerServiceWindow::class)->assertOpen($to);

        $cleanTo = preg_replace('/[^0-9]/', '', $to);
        $url = str_starts_with($mediaPath, 'http') ? $mediaPath : url($mediaPath);
        $payload = [
            'to' => $cleanTo,
            'mediaUrl' => $url,
            'caption' => $caption,
        ];

        $absolutePath = $this->absolutePathForMedia($mediaPath);
        if ($absolutePath !== null)
        {
            $payload['media_base64'] = base64_encode((string) file_get_contents($absolutePath));
            $payload['media_content_type'] = mime_content_type($absolutePath) ?: '';
            $payload['media_file_name'] = basename($absolutePath);
        }

        $this->lastSentMessageId = null;
        $response = Http::timeout(30)
            ->post(rtrim($this->baseUrl, '/').'/send-media', $this->sendBody($payload));

        if (! $response->successful())
        {
            Log::error('Local WhatsApp send-media failed', [
                'to' => $cleanTo,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        }

        $messageId = $response->json('id');
        $this->lastSentMessageId = is_string($messageId) && $messageId !== '' ? $messageId : null;

        return true;
    }

    public function deleteMessage(string $to, string $messageId): bool
    {
        if (! $this->isConfigured() || $messageId === '')
        {
            return false;
        }

        $cleanTo = preg_replace('/[^0-9]/', '', $to);
        $response = Http::timeout(15)
            ->post(rtrim($this->baseUrl, '/').'/delete-message', $this->sendBody([
                'to' => $cleanTo,
                'id' => $messageId,
            ]));

        if (! $response->successful())
        {
            Log::error('Local WhatsApp delete-message failed', [
                'to' => $cleanTo,
                'id' => $messageId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
        }

        return $response->successful();
    }

    private function absolutePathForMedia(string $mediaPath): ?string
    {
        if (str_starts_with($mediaPath, 'http://') || str_starts_with($mediaPath, 'https://'))
        {
            return null;
        }

        $relative = str_starts_with($mediaPath, 'storage/')
            ? substr($mediaPath, strlen('storage/'))
            : $mediaPath;

        if (Storage::disk('public')->exists($relative))
        {
            return Storage::disk('public')->path($relative);
        }

        $publicPath = public_path($mediaPath);

        return is_file($publicPath) ? $publicPath : null;
    }

    public function isConfigured(): bool
    {
        return ! empty($this->baseUrl);
    }

    public function getQrUrl(): ?string
    {
        if (! $this->isConfigured())
        {
            return null;
        }

        $url = rtrim($this->baseUrl, '/').'/qr';
        if ($this->teamId !== null)
        {
            $url .= '?team_id='.$this->teamId;
        }

        return $url;
    }

    public function getConnectionStatus(): ?array
    {
        return $this->readStatus(false);
    }

    /** @return array{absence?: string, prompt?: string, funnel?: string} */
    public function profileDirective(string $number): array
    {
        if (! $this->teamId || $number === '')
        {
            return [];
        }

        $status = $this->readStatus(true);
        if (($status['status'] ?? null) !== 'connected' || ($status['number'] ?? null) !== $number)
        {
            return [];
        }

        $mode = $status['availability'] ?? null;
        $since = $status['info_updated_at'] ?? null;
        if ($mode === 'away' && is_string($since) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $since))
        {
            return ['absence' => $this->teamId.':'.$since];
        }

        $name = $status['route_name'] ?? null;

        return in_array($mode, ['prompt', 'funnel'], true) && is_string($name) && trim($name) !== ''
            ? [$mode => trim($name)] : [];
    }

    private function readStatus(bool $includeAvailability): ?array
    {
        if (! $this->isConfigured())
        {
            return null;
        }

        try
        {
            $response = Http::timeout($includeAvailability ? 3 : 5)
                ->get($this->statusUrl().($includeAvailability ? '&availability=1' : ''));
        } catch (\Throwable)
        {
            return ['status' => 'unreachable'];
        }

        if (! $response->successful())
        {
            return ['status' => 'unreachable'];
        }

        $status = $response->json();

        return is_array($status) ? $status : ['status' => 'unreachable'];
    }

    /**
     * @param  array<int, string>  $phones
     * @return array<string, array{profile_pic_base64?: string, profile_pic_content_type?: string, profile_pic_url?: string}>
     */
    public function fetchProfilePictures(array $phones): array
    {
        if (! $this->isConfigured() || $phones === [])
        {
            return [];
        }

        try
        {
            $response = Http::timeout(8)
                ->post(rtrim($this->baseUrl, '/').'/profile-pictures', $this->sendBody([
                    'phones' => array_values($phones),
                ]));
        } catch (\Throwable)
        {
            return [];
        }

        if (! $response->successful())
        {
            return [];
        }

        $pictures = $response->json('pictures');

        return is_array($pictures) ? $pictures : [];
    }

    private function recordWhatsAppAttempt(string $phone, string $message, ?string $reason, bool $sent): void
    {
        if ($this->teamId === null || $phone === '')
        {
            return;
        }

        $permanent = is_string($reason) && Contact::whatsAppFailureIsPermanent($reason);
        $valid = $sent ? true : ($permanent ? false : null);

        Contact::withoutGlobalScopes()
            ->where('team_id', $this->teamId)
            ->where('phone', $phone)
            ->get()
            ->each(function (Contact $contact) use ($phone, $message, $reason, $valid, $sent, $permanent): void
            {
                $contact->recordOutboundChannel(
                    'whatsapp',
                    $phone,
                    $valid,
                    $sent ? 'sent' : 'failed',
                    $sent ? $message : (string) $reason,
                    $permanent ? $reason : null,
                );
            });
    }
}
