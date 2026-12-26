<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppGateway;
use Illuminate\Support\Facades\Cache;

class WhatsAppInboxTextSender
{
    public function send(WhatsAppGateway $gateway, int $teamId, int $userId, string $phone, string $text, ?string $clientId, array $metadata = []): mixed
    {
        if ($clientId === null)
        {
            return $gateway->sendMessage($phone, $text, $metadata ?: null, $userId);
        }

        $recipient = preg_replace('/\D/', '', $phone);
        $key = "whatsapp:outbound:{$teamId}:{$userId}:{$recipient}:{$clientId}";
        $metadata['client_message_id'] = $clientId;

        return Cache::lock($key.':lock', 60)->block(2, function () use ($key, $gateway, $phone, $text, $metadata, $userId): mixed
        {
            if (Cache::has($key))
            {
                return ['success' => true, 'replayed' => true];
            }

            $result = $gateway->sendMessage($phone, $text, $metadata, $userId);
            if ($this->accepted($result))
            {
                Cache::put($key, true, now()->addDay());
            }

            return $result;
        });
    }

    public function accepted(mixed $result): bool
    {
        if (! is_array($result))
        {
            return (bool) $result;
        }

        $confirmed = $result['success'] ?? $result['ok'] ?? (! empty($result['id']) || ! empty($result['messageId']));

        return filter_var($confirmed, FILTER_VALIDATE_BOOLEAN)
            && ! filter_var($result['skipped'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && empty($result['error']);
    }
}
