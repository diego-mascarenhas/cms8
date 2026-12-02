<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Prompt;
use App\Models\Team;
use App\Services\AgentConversationContextService;
use App\Services\AssistantChatService;
use App\Services\AssistantConversationGuideService;
use App\Services\ChatAssistantReplyService;
use Database\Seeders\PromptSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Audio;
use Laravel\Ai\Enums\Lab;

/**
 * Team assistant chat for mobile/API clients authenticated with Sanctum.
 * Uses the authenticated user's {@see User::$current_team_id} (same context as the web app).
 *
 * Text turns use {@see ChatAssistantReplyService} (tools + team flows). Image/audio uploads
 * keep the legacy vision path via {@see AssistantChatService}.
 */
class UserAssistantController extends Controller
{
    /**
     * Chat with the assistant. Uses Sanctum user auth.
     */
    public function chat(
        Request $request,
        ChatAssistantReplyService $replyService,
        AgentConversationContextService $conversationContext,
        AssistantChatService $legacyAssistant,
        AssistantConversationGuideService $guideService,
    ): JsonResponse {
        $request->validate([
            'message' => 'nullable|required_without_all:image,audio,attachment|string|max:16000',
            'prompt_key' => 'nullable|string|max:255',
            'image' => 'nullable|file|mimes:jpeg,jpg,png,gif,webp,bmp,svg|max:20480',
            'audio' => 'nullable|file|mimes:mp3,wav,m4a,webm,ogg,mp4,mpeg|max:25600',
            'attachment' => 'nullable|file|max:25600',
            'respond_with_voice' => 'nullable|boolean',
        ], [
            'image.mimes' => __('El archivo debe ser una imagen (JPG, PNG, GIF, WebP, BMP o SVG).'),
            'image.max' => __('La imagen no puede superar 20 MB.'),
            'audio.mimes' => __('El audio debe ser mp3, wav, m4a, webm u ogg.'),
            'audio.max' => __('El audio no puede superar 25 MB.'),
        ]);

        $user = $request->user();
        $teamId = $user->current_team_id;

        if (! $teamId)
        {
            return response()->json([
                'success' => false,
                'message' => __('No hay equipo actual. Selecciona un equipo en Humano.'),
            ], 422);
        }

        $team = Team::query()->find($teamId);

        if ($team === null || ! $user->belongsToTeam($team))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tenés acceso a este equipo.'),
            ], 403);
        }

        $promptKeyRaw = $request->input('prompt_key');
        $promptKey = \is_string($promptKeyRaw) && trim($promptKeyRaw) !== ''
            ? trim($promptKeyRaw)
            : null;

        $message = trim((string) $request->input('message', ''));
        $image = $request->file('image');
        $audio = $request->file('audio');
        $attachment = $request->file('attachment');
        if ($attachment instanceof UploadedFile)
        {
            $this->storeAssistantUpload($attachment);
            $note = '📎 Documento adjunto: '.$attachment->getClientOriginalName();
            $message = $message !== '' ? $message."\n\n".$note : $note;
        }
        $respondWithVoice = $request->boolean('respond_with_voice');
        $teamIdInt = (int) $teamId;

        if ($image instanceof UploadedFile || $audio instanceof UploadedFile)
        {
            $this->ensureGeneralRouterPrompt($teamIdInt);

            $userAttachments = $image instanceof UploadedFile
                ? [$this->storeAssistantUpload($image)]
                : [];

            $result = $legacyAssistant->run(
                $message,
                $teamIdInt,
                $image instanceof UploadedFile ? $image : null,
                $audio instanceof UploadedFile ? $audio : null,
                $respondWithVoice,
                $promptKey,
            );

            if ($message !== '')
            {
                $userContent = $message;
            } elseif ($image instanceof UploadedFile)
            {
                $userContent = '📎 Documento adjunto: '.$image->getClientOriginalName();
            } else
            {
                $userContent = __('El usuario ha enviado un audio.');
            }

            $conversationContext->persistMessages(
                $user->id,
                $userContent,
                (string) ($result['response'] ?? ''),
                $result['routed_to'] ?? null,
                $result['usage'] ?? [],
                [],
                $result['tool_calls'] ?? [],
                $result['tool_results'] ?? [],
                $teamIdInt,
                false,
                null,
                $userAttachments,
            );

            $active = $conversationContext->getAssistantConversationForUser($user->id, $teamIdInt);

            $payload = [
                'success' => true,
                'response' => $result['response'],
                'routed_to' => $result['routed_to'] ?? null,
                'attachments' => $userAttachments,
                'conversation' => $active ? $conversationContext->conversationPayload($active) : null,
                'guide' => $guideService->forTeam(
                    $teamIdInt,
                    $active?->assistant_tool_flow_routing_key,
                    $team->name,
                    $guideService->exampleFromAssistantReply((string) ($result['response'] ?? '')),
                ),
            ];
            if (! empty($result['audio_base64']))
            {
                $payload['audio_base64'] = $result['audio_base64'];
                $payload['audio_mime'] = $result['audio_mime'] ?? 'audio/mpeg';
            }

            return response()->json($payload);
        }

        $history = $conversationContext->getHistoryForPrompt(
            $user->id,
            AgentConversationContextService::DEFAULT_HISTORY_LIMIT,
            $teamIdInt,
        );

        $replyResponse = $replyService->getReply(
            $message,
            $history,
            $teamIdInt,
            true,
            $user->id,
            null,
            $promptKey,
        );

        if (! ($replyResponse['success'] ?? false))
        {
            return response()->json([
                'success' => false,
                'message' => $replyResponse['message'] ?? __('Error al comunicar con el asistente.'),
            ], 500);
        }

        $assistantText = (string) ($replyResponse['text'] ?? '');
        $assistantAttachments = is_array($replyResponse['attachments'] ?? null)
            ? $replyResponse['attachments']
            : [];

        $conversationContext->persistMessages(
            $user->id,
            $message,
            $assistantText,
            $replyResponse['routed_to'] ?? null,
            $replyResponse['usage'] ?? [],
            $replyResponse['meta'] ?? [],
            $replyResponse['tool_calls'] ?? [],
            $replyResponse['tool_results'] ?? [],
            $teamIdInt,
            (bool) ($replyResponse['assistant_flow_routing_key_specified'] ?? false),
            $replyResponse['assistant_flow_routing_key'] ?? null,
            [],
            $assistantAttachments,
        );

        $active = $conversationContext->getAssistantConversationForUser($user->id, $teamIdInt);

        $payload = [
            'success' => true,
            'response' => $assistantText,
            'routed_to' => $replyResponse['routed_to'] ?? null,
            'assistant_attachments' => $assistantAttachments,
            'conversation' => $active ? $conversationContext->conversationPayload($active) : null,
            'guide' => $guideService->forTeam(
                $teamIdInt,
                $active?->assistant_tool_flow_routing_key,
                $team->name,
                $guideService->exampleFromAssistantReply($assistantText),
            ),
        ];

        if ($respondWithVoice && $assistantText !== '' && config('ai.providers.eleven.key'))
        {
            try
            {
                $maxCharsForTts = 1000;
                $textForTts = strlen($assistantText) > $maxCharsForTts
                    ? substr($assistantText, 0, $maxCharsForTts).'…'
                    : $assistantText;
                $audioResponse = Audio::of($textForTts)->generate(provider: Lab::ElevenLabs);
                $payload['audio_base64'] = $audioResponse->audio;
                $payload['audio_mime'] = $audioResponse->mimeType() ?? 'audio/mpeg';
            } catch (\Throwable $e)
            {
                Log::warning('UserAssistant API TTS failed', ['error' => $e->getMessage()]);
            }
        }

        return response()->json($payload);
    }

    /**
     * Legacy image/audio path still routes through the general prompt. Seed shipped module
     * prompts when the team never got one (e.g. teams created before seedForTeam).
     */
    private function ensureGeneralRouterPrompt(int $teamId): void
    {
        $exists = Prompt::forTeam($teamId)->active()->where('section_key', 'general')->exists();
        if ($exists)
        {
            return;
        }

        PromptSeeder::seedForTeam($teamId);
    }

    /**
     * Persist a copy for history without consuming the request temp file (still needed by vision).
     *
     * @return array{url: string, name: string, content_type: string|null, size: int|null}
     */
    private function storeAssistantUpload(UploadedFile $file): array
    {
        $originalName = $file->getClientOriginalName() ?: 'attachment.bin';
        $extension = pathinfo($originalName, PATHINFO_EXTENSION);
        $safeBase = Str::slug(pathinfo($originalName, PATHINFO_FILENAME)) ?: 'attachment';
        $storedPath = 'chat/attachments/'.Str::uuid().'_'.$safeBase.($extension !== '' ? '.'.$extension : '');
        $contents = file_get_contents($file->getRealPath() ?: $file->getPathname());

        Storage::disk('public')->put($storedPath, $contents === false ? '' : $contents);

        return [
            'url' => Storage::url($storedPath),
            'name' => $originalName,
            'content_type' => $file->getClientMimeType() ?: $file->getMimeType(),
            'size' => $file->getSize() ?: null,
        ];
    }
}
