<?php

namespace App\Http\Controllers;

use App\Contracts\WhatsAppGateway;
use App\Jobs\FetchWhatsAppProfilePhotoJob;
use App\Models\Conversation;
use App\Models\Prospect;
use App\Models\Team;
use App\Services\WhatsApp\LocalWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppChatArchiveService;
use App\Services\WhatsApp\WhatsAppInboundMessageService;
use App\Services\WhatsApp\WhatsAppMeetingContributionService;
use App\Services\WhatsApp\WhatsAppProfilePhotoStore;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Transcription;

class WhatsAppLocalWebhookController extends Controller
{
    /**
     * Handle incoming message webhook from the local Node.js WhatsApp service (Baileys).
     * Normalizes the payload to Twilio-like format and reuses the WhatsApp orchestrator pipeline.
     */
    public function handleIncomingMessage(Request $request)
    {
        $secret = config('whatsapp.local.webhook_secret');
        if ($secret && $request->header('X-Webhook-Secret') !== $secret)
        {
            Log::warning('WhatsApp local webhook: invalid or missing secret');

            return response('Unauthorized', 401);
        }

        $payload = $request->all();
        $meetings = app(WhatsAppMeetingContributionService::class);
        if ($meetings->consume($request, $payload))
        {
            return response()->json(['status' => 'success']);
        }

        $rawBody = $request->getContent();
        Log::info('WhatsApp webhook raw body (pre-parse)', [
            'bytes' => strlen($rawBody),
            'body' => $this->rawWebhookBodyForLog($rawBody),
        ]);

        Log::info('WhatsApp inbound payload', [
            'from' => $payload['from'] ?? null,
            'to' => $payload['to'] ?? null,
            'body_preview' => isset($payload['body']) ? \Illuminate\Support\Str::limit((string) $payload['body'], 80) : null,
            'push_name' => $payload['push_name'] ?? $payload['pushName'] ?? null,
            'team_id' => $payload['team_id'] ?? null,
            'id' => $payload['id'] ?? $payload['messageId'] ?? null,
        ]);

        if (! empty($payload['audio_base64']) && config('ai.providers.openai.key'))
        {
            $team = $this->resolveTeam($request);
            if ($team === null)
            {
                return response()->json(['status' => 'ignored', 'reason' => 'unresolved_team'], 202);
            }
            app(\App\Services\Billing\AiWallet::class)->assertCanSpend($team->id);
            $transcript = $this->transcribeIncomingAudio(
                $payload['audio_base64'],
                $payload['audio_content_type'] ?? 'audio/ogg',
            );
            if ($transcript !== null && $transcript !== '')
            {
                $payload['body'] = '[Audio]: '.$transcript;
                $payload['transcribed_audio'] = true;
                $payload['transcription_usage'] = $this->estimateTranscriptionUsage($transcript);
                if ($meetings->consume($request, $payload))
                {
                    return response()->json(['status' => 'success']);
                }
            }
        }

        $normalized = $this->normalizePayload($payload);
        if ($normalized === null)
        {
            Log::debug('WhatsApp local webhook: payload ignored (missing from/body)', ['payload' => $payload]);

            return response()->json(['error' => 'Invalid payload: from and body required'], 422);
        }

        $team ??= $this->resolveTeam($request);
        if ($team === null)
        {
            Log::warning('WhatsApp local webhook: unresolved team', [
                'team_id' => $payload['team_id'] ?? null,
                'to' => $payload['to'] ?? null,
                'message_id' => $payload['id'] ?? $payload['messageId'] ?? null,
            ]);

            return response()->json(['status' => 'ignored', 'reason' => 'unresolved_team'], 202);
        }

        $isPing = WhatsAppInboundMessageService::isWhatsAppPing($normalized['Body'], (int) $normalized['NumMedia']);
        if ($isPing)
        {
            $pingId = $payload['id'] ?? $payload['messageId'] ?? null;
            $reason = match (true)
            {
                ! empty($payload['from_me']) => 'outbound_ping',
                ($payload['is_direct_chat'] ?? null) !== true || ! empty($payload['is_group']) => 'not_direct_chat',
                ! $team->usesLocalWhatsApp() => 'wrong_whatsapp_driver',
                (string) $team->id !== (string) ($payload['team_id'] ?? '') => 'team_mismatch',
                ! is_string($pingId) || trim($pingId) === '' => 'missing_ping_id',
                default => null,
            };
            if ($reason !== null)
            {
                return response()->json(['status' => 'ignored', 'reason' => $reason]);
            }
        }

        if (filter_var($payload['from_me'] ?? false, FILTER_VALIDATE_BOOLEAN))
        {
            return $this->storePhoneSentMessage($team, $payload);
        }

        $cleanFrom = preg_replace('/[^0-9]/', '', (string) str_replace('whatsapp:', '', $normalized['From'] ?? ''));
        if (! $isPing && strlen($cleanFrom) >= 8 && $team)
        {
            Prospect::captureFromWhatsApp($cleanFrom, $team->id);
            $this->persistWhatsAppProfilePhoto($team, $cleanFrom, $payload);
        }

        $inboundMessageService = new WhatsAppInboundMessageService($team);
        $gateway = $team && $team->usesLocalWhatsApp() && $team->getWhatsAppServiceBaseUrl() !== ''
            ? new LocalWhatsAppGateway($team->getWhatsAppServiceBaseUrl(), config('whatsapp.local.webhook_secret'), $team->id)
            : app(WhatsAppGateway::class);

        $fakeRequest = Request::create('/', 'POST', $normalized);
        Log::info('WhatsApp local webhook routed', [
            'team_id' => $team->id,
            'message_sid' => $normalized['MessageSid'] ?? null,
            'from' => $normalized['From'] ?? null,
            'to' => $normalized['To'] ?? null,
        ]);

        return $inboundMessageService->processIncomingMessage($fakeRequest, $gateway);
    }

    /**
     * Normalize Node/Baileys webhook payload to Twilio-like keys for processIncomingMessage.
     *
     * @return array<string, mixed>|null
     */
    private function normalizePayload(array $payload): ?array
    {
        $from = $payload['from'] ?? $payload['remoteJid'] ?? null;
        $to = $payload['to'] ?? $payload['ourJid'] ?? '';
        $body = $payload['body'] ?? $payload['message'] ?? $payload['text'] ?? '';
        $messageId = $payload['id'] ?? $payload['messageId'] ?? $payload['key'] ?? uniqid('wa_', true);

        if ($from === null)
        {
            return null;
        }

        $from = preg_replace('/:\d+$/', '', (string) $from);
        $to = preg_replace('/:\d+$/', '', (string) $to);
        $cleanFrom = preg_replace('/[^0-9]/', '', $from);
        $cleanTo = preg_replace('/[^0-9]/', '', $to);

        if ($cleanFrom === '' || strlen($cleanFrom) < 8)
        {
            Log::debug('WhatsApp local webhook: payload ignored (invalid or missing sender number)', ['payload' => $payload]);

            return null;
        }

        $body = (string) $body;
        if ($body === '')
        {
            $body = ' '; // allow media-only messages so conversation appears in chat list
        }

        $incomingMediaBase64 = $payload['media_base64'] ?? null;
        $incomingMediaContentType = $payload['media_content_type'] ?? null;
        $incomingMediaFileName = $payload['media_file_name'] ?? null;
        if (is_string($incomingMediaBase64) && trim($incomingMediaBase64) !== '')
        {
            $storedMediaUrl = $this->persistInboundMediaAsPublicUrl(
                $incomingMediaBase64,
                is_string($incomingMediaContentType) ? $incomingMediaContentType : null,
                is_string($incomingMediaFileName) ? $incomingMediaFileName : null,
            );
            if ($storedMediaUrl !== null)
            {
                $payload['mediaUrl'] = $storedMediaUrl;
                $payload['mediaContentType'] = is_string($incomingMediaContentType) && trim($incomingMediaContentType) !== ''
                    ? trim($incomingMediaContentType)
                    : 'application/octet-stream';
            }
        }

        $normalized = [
            'MessageSid' => is_string($messageId) ? $messageId : json_encode($messageId),
            'From' => 'whatsapp:'.$cleanFrom,
            'To' => 'whatsapp:'.$cleanTo,
            'Body' => $body,
            'NumMedia' => $payload['numMedia'] ?? $payload['hasMedia'] ?? 0,
        ];

        if (! empty($payload['transcribed_audio']) || preg_match('/^\s*\[audio\]\s*:?\s+\S/iu', $body) === 1)
        {
            $normalized['TranscribedAudio'] = '1';
            if (is_array($payload['transcription_usage'] ?? null))
            {
                $normalized['transcription_usage'] = $payload['transcription_usage'];
            }
        }

        $mediaEntries = $this->extractMediaEntries($payload);
        if ($mediaEntries !== [])
        {
            $normalized['NumMedia'] = count($mediaEntries);
            foreach ($mediaEntries as $index => $entry)
            {
                $normalized['MediaUrl'.$index] = $entry['url'];
                $normalized['MediaContentType'.$index] = $entry['content_type'] ?? 'application/octet-stream';
            }
        }

        $peerTeamId = $payload['peer_linked_team_id'] ?? $payload['peer_team_id'] ?? null;
        if (is_numeric($peerTeamId) && (int) $peerTeamId > 0)
        {
            $normalized['peer_linked_team_id'] = (int) $peerTeamId;
        }

        $profileKeys = ['push_name', 'pushName', 'profile_name'];
        foreach ($profileKeys as $key)
        {
            $raw = $payload[$key] ?? null;
            if (is_string($raw) && trim($raw) !== '')
            {
                $normalized['WaProfileName'] = mb_substr(trim($raw), 0, 255);

                break;
            }
        }

        return $normalized;
    }

    private function persistInboundMediaAsPublicUrl(string $mediaBase64, ?string $contentType = null, ?string $originalFileName = null): ?string
    {
        $decoded = base64_decode($mediaBase64, true);
        if ($decoded === false || $decoded === '')
        {
            return null;
        }

        $contentType = is_string($contentType) && trim($contentType) !== '' ? trim($contentType) : 'application/octet-stream';
        $extension = match ($contentType)
        {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'application/pdf' => 'pdf',
            default => pathinfo((string) ($originalFileName ?? ''), PATHINFO_EXTENSION) ?: 'bin',
        };

        $safeExtension = preg_replace('/[^a-z0-9]/i', '', strtolower((string) $extension));
        $safeExtension = $safeExtension !== '' ? $safeExtension : 'bin';

        $relativePath = 'whatsapp-inbound/'.now()->format('Y/m/d').'/'.Str::uuid().'.'.$safeExtension;
        Storage::disk('public')->put($relativePath, $decoded);

        return url('storage/'.$relativePath);
    }

    /**
     * @return array<int, array{url: string, content_type: string}>
     */
    private function extractMediaEntries(array $payload): array
    {
        $entries = [];

        $addEntry = function (?string $url, ?string $contentType = null) use (&$entries): void
        {
            $cleanUrl = is_string($url) ? trim($url) : '';
            if ($cleanUrl === '')
            {
                return;
            }
            $entries[] = [
                'url' => $cleanUrl,
                'content_type' => is_string($contentType) && trim($contentType) !== '' ? trim($contentType) : 'application/octet-stream',
            ];
        };

        $addEntry($payload['mediaUrl'] ?? null, $payload['mediaContentType'] ?? null);
        $addEntry($payload['imageUrl'] ?? null, $payload['imageContentType'] ?? 'image/jpeg');
        $addEntry($payload['documentUrl'] ?? null, $payload['documentContentType'] ?? 'application/pdf');
        $addEntry($payload['fileUrl'] ?? null, $payload['fileContentType'] ?? null);

        if (isset($payload['media']) && is_array($payload['media']))
        {
            foreach ($payload['media'] as $mediaItem)
            {
                if (! is_array($mediaItem))
                {
                    continue;
                }
                $addEntry(
                    $mediaItem['url'] ?? $mediaItem['mediaUrl'] ?? $mediaItem['link'] ?? null,
                    $mediaItem['content_type'] ?? $mediaItem['contentType'] ?? $mediaItem['mimetype'] ?? null,
                );
            }
        }

        foreach (['image', 'document', 'file', 'attachment'] as $nestedKey)
        {
            $nested = $payload[$nestedKey] ?? null;
            if (! is_array($nested))
            {
                continue;
            }
            $addEntry(
                $nested['url'] ?? $nested['link'] ?? null,
                $nested['content_type'] ?? $nested['contentType'] ?? $nested['mimetype'] ?? null,
            );
        }

        $unique = [];
        foreach ($entries as $entry)
        {
            $unique[$entry['url']] = $entry;
        }

        return array_values($unique);
    }

    /**
     * @return array{model: string, prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    private function estimateTranscriptionUsage(string $transcript): array
    {
        $tokens = max(1, (int) ceil(str_word_count($transcript) * 1.3));

        return [
            'model' => 'whisper-1',
            'prompt_tokens' => $tokens,
            'completion_tokens' => 0,
            'total_tokens' => $tokens,
        ];
    }

    /**
     * Decode base64 audio from webhook and transcribe via Laravel AI (OpenAI). Returns transcript or null on failure.
     */
    private function transcribeIncomingAudio(string $audioBase64, string $contentType): ?string
    {
        $tmpDir = storage_path('app/temp');
        if (! is_dir($tmpDir))
        {
            @mkdir($tmpDir, 0755, true);
        }
        $extension = $contentType === 'audio/ogg' ? 'ogg' : (str_contains($contentType, 'webm') ? 'webm' : 'ogg');
        $tmpPath = $tmpDir.'/incoming_audio_'.uniqid('', true).'.'.$extension;
        $decoded = base64_decode($audioBase64, true);
        if ($decoded === false || @file_put_contents($tmpPath, $decoded) === false)
        {
            return null;
        }
        try
        {
            $file = new UploadedFile($tmpPath, 'audio.'.$extension, $contentType, 0, true);
            $transcript = (string) Transcription::fromUpload($file)->generate(provider: Lab::OpenAI);
            @unlink($tmpPath);

            return trim($transcript) !== '' ? trim($transcript) : null;
        } catch (\Throwable $e)
        {
            Log::warning('WhatsApp local webhook: transcription failed', ['error' => $e->getMessage()]);
            @unlink($tmpPath);

            return null;
        }
    }

    /**
     * Raw POST body for logs: JSON as received, with audio_base64 replaced by length only (avoids huge log lines).
     */
    private function rawWebhookBodyForLog(string $rawBody): string
    {
        if ($rawBody === '')
        {
            return '';
        }

        $decoded = json_decode($rawBody, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded))
        {
            if (! empty($decoded['audio_base64']) && is_string($decoded['audio_base64']))
            {
                $decoded['audio_base64'] = '[base64 omitted, '.strlen($decoded['audio_base64']).' bytes]';
            }

            $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded !== false ? $encoded : $rawBody;
        }

        if (strlen($rawBody) > 65536)
        {
            return substr($rawBody, 0, 65536).'...[truncated, '.strlen($rawBody).' bytes total]';
        }

        return $rawBody;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function persistWhatsAppProfilePhoto(Team $team, string $phone, array $payload): void
    {
        $store = app(WhatsAppProfilePhotoStore::class);
        $base64 = $payload['profile_pic_base64'] ?? $payload['profilePicBase64'] ?? null;
        if (is_string($base64) && trim($base64) !== '')
        {
            $contentType = $payload['profile_pic_content_type'] ?? $payload['profilePicContentType'] ?? 'image/jpeg';
            $store->storeFromBase64(
                (int) $team->id,
                $phone,
                $base64,
                is_string($contentType) ? $contentType : 'image/jpeg',
            );

            return;
        }

        $url = $payload['profile_pic_url'] ?? $payload['profilePicUrl'] ?? null;
        if (is_string($url) && trim($url) !== '')
        {
            FetchWhatsAppProfilePhotoJob::dispatchForPhone((int) $team->id, $phone, $url);
        }
    }

    /**
     * A reply typed on the business handset. Same WhatsApp id as a CRM send, so a duplicate is ignored.
     */
    private function storePhoneSentMessage(Team $team, array $payload): \Illuminate\Http\JsonResponse
    {
        $messageSid = trim((string) ($payload['id'] ?? $payload['messageId'] ?? ''));
        $from = preg_replace('/[^0-9]/', '', (string) ($payload['from'] ?? ''));
        $to = preg_replace('/[^0-9]/', '', (string) ($payload['to'] ?? ''));
        $body = trim((string) ($payload['body'] ?? ''));

        if ($from === '')
        {
            $from = preg_replace('/[^0-9]/', '', (string) $team->getWhatsAppFrom());
        }

        if ($messageSid === '' || strlen($from) < 8 || strlen($to) < 8 || $body === '')
        {
            return response()->json(['status' => 'ignored', 'reason' => 'invalid_phone_sent'], 202);
        }

        $existing = Conversation::query()->where('message_sid', $messageSid)->first();
        if ($existing !== null)
        {
            return response()->json([
                'status' => 'success',
                'conversation_id' => $existing->id,
                'duplicate' => true,
            ]);
        }

        $conversation = Conversation::query()->create([
            'message_sid' => $messageSid,
            'channel' => 'whatsapp',
            'from' => $from,
            'to' => $to,
            'body' => $body,
            'status' => 'sent',
            'direction' => 'outbound',
            'metadata' => ['source' => 'whatsapp_phone'],
        ]);

        app(WhatsAppChatArchiveService::class)->unarchive((int) $team->id, $to);

        return response()->json([
            'status' => 'success',
            'conversation_id' => $conversation->id,
        ]);
    }

    private function resolveTeam(Request $request): ?Team
    {
        $payload = $request->all();
        if (filter_var($payload['from_me'] ?? false, FILTER_VALIDATE_BOOLEAN))
        {
            $from = preg_replace('/[^0-9]/', '', (string) ($payload['from'] ?? ''));
            if ($from !== '')
            {
                $team = Team::findByWhatsAppNumber($from);
                if ($team !== null)
                {
                    return $team;
                }
            }

            $teamId = $request->input('team_id');
            if ($teamId)
            {
                return Team::find($teamId);
            }

            return null;
        }

        $to = $payload['to'] ?? $payload['ourJid'] ?? null;
        if (! empty($to))
        {
            $normalized = preg_replace('/[^0-9]/', '', (string) $to);
            if ($normalized !== '')
            {
                $team = Team::findByWhatsAppNumber($normalized);
                if ($team !== null)
                {
                    return $team;
                }
            }
        }

        $teamId = $request->input('team_id');
        if ($teamId)
        {
            return Team::find($teamId);
        }

        $hash = $request->route('hash') ?? $request->input('webhook_hash');
        if ($hash)
        {
            return Team::findByWebhookHash($hash);
        }

        return null;
    }
}
