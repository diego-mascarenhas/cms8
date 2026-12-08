<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\IdentifySiteAssistantVisitorRequest;
use App\Models\Automation;
use App\Models\SiteAssistantMessage;
use App\Services\AssistantAutomationRunner;
use App\Services\SiteAssistantConversationService;
use App\Services\SiteAssistantInboxIdentityService;
use App\Services\SiteAssistantMediaStore;
use App\Services\SiteAssistantShopReplyService;
use App\Services\SiteAssistantVisitorIdentityService;
use App\Services\TeamSiteAssistantPromptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Public embed endpoints for a team automation (authenticated by public_token).
 */
class PublicAutomationEmbedController extends Controller
{
    public function chat(
        Request $request,
        string $token,
        AssistantAutomationRunner $runner,
        SiteAssistantVisitorIdentityService $identity,
        SiteAssistantConversationService $conversations,
        TeamSiteAssistantPromptService $siteAssistant,
        SiteAssistantInboxIdentityService $inboxIdentity,
        SiteAssistantShopReplyService $shop,
    ): JsonResponse {
        $validated = $request->validate([
            'message' => 'nullable|string|max:2000',
            'session_key' => 'nullable|string|max:191',
            'channel' => 'nullable|string|in:web,mobile',
            'image' => 'nullable|image|max:10240',
            'context' => 'nullable|string|max:12000',
            'prompt_key' => 'nullable|string|max:191',
            'attribution' => 'nullable|array',
            'attribution.oppref' => 'nullable|string|max:191',
            'attribution.utm_source' => 'nullable|string|max:80',
            'attribution.utm_medium' => 'nullable|string|max:80',
            'attribution.utm_campaign' => 'nullable|string|max:80',
            'attribution.utm_content' => 'nullable|string|max:80',
            'attribution.utm_term' => 'nullable|string|max:80',
            'attribution.tag' => 'nullable|string|max:80',
        ]);
        $origin = $this->originChannel($request, $validated['channel'] ?? null);
        $message = trim((string) ($validated['message'] ?? ''));
        if ($message === '' && ! $request->hasFile('image'))
        {
            throw ValidationException::withMessages([
                'message' => [__('The message field is required.')],
            ]);
        }

        $automation = $runner->findByPublicToken($token);
        if (! $automation)
        {
            return response()->json([
                'success' => false,
                'message' => __('Automation not found.'),
            ], 404);
        }

        $sessionKey = isset($validated['session_key']) && trim($validated['session_key']) !== ''
            ? trim($validated['session_key'])
            : (string) Str::uuid();

        $attribution = $identity->normalizeAttribution($validated['attribution'] ?? null);
        if ($attribution !== [])
        {
            $identity->rememberSessionAttribution($automation, $sessionKey, $attribution);
        }

        $promptKey = trim((string) ($validated['prompt_key'] ?? ''));
        if ($promptKey !== '')
        {
            $conversations->rememberSessionInboundPrompt($automation, $sessionKey, $promptKey);
        }

        $context = trim((string) ($validated['context'] ?? ''));
        $aiMessage = $context !== ''
            ? $context."\n\nÚltimo mensaje del visitante:\n".$message
            : $message;

        $automation->loadMissing('team');
        $media = null;
        if ($request->hasFile('image'))
        {
            $media = app(SiteAssistantMediaStore::class)->store($automation, $request->file('image'));
            if ($message === '')
            {
                $message = '[Foto]';
            }
        }

        if ($media !== null && $this->isPhotoPlaceholder($message))
        {
            try
            {
                $runner->requireActive($automation, Automation::CHANNEL_API);
            } catch (NotFoundHttpException $e)
            {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
            } catch (AccessDeniedHttpException $e)
            {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
            }

            $conversations->recordVisitorMedia($automation, $sessionKey, $message, $origin, $media);

            return response()->json([
                'success' => true,
                'reply' => '',
                'response' => '',
                'routed_to' => null,
                'automation_slug' => $automation->slug,
                'step_key' => null,
                'flow_completed' => false,
                'session_key' => $sessionKey,
                'visitor' => $identity->publicVisitor($identity->visitorFor($automation, $sessionKey)),
                'demo' => false,
            ]);
        }

        $handled = $inboxIdentity->handlePublicMessage(
            $automation,
            $sessionKey,
            $message,
            $identity,
            $conversations,
            $origin,
        );
        if ($handled !== null)
        {
            return response()->json([
                'success' => true,
                'reply' => $handled['reply'],
                'response' => $handled['reply'],
                'routed_to' => null,
                'automation_slug' => $automation->slug,
                'step_key' => null,
                'flow_completed' => false,
                'session_key' => $sessionKey,
                'visitor' => $handled['visitor'],
                'demo' => false,
            ]);
        }

        $visitor = $identity->visitorFor($automation, $sessionKey);
        $sessionPromptKey = $conversations->inboundPromptKeyFor(
            $automation,
            $sessionKey,
            $visitor['contact_id'] ?? null,
        );
        // A published embed (active + API channel) answers with its own entry prompt.
        // The team "sin asistente" switch still silences WhatsApp, not this slug.
        $publishedEmbed = $automation->is_active && $automation->allowsChannel(Automation::CHANNEL_API);
        if (! $publishedEmbed && $automation->team && ! $siteAssistant->allowsPublicEmbedReply(
            $automation->team,
            $visitor['contact_id'] ?? null,
            $sessionPromptKey,
        ))
        {
            $conversations->recordTurn(
                $automation,
                $sessionKey,
                $message,
                '',
                $origin,
                $media,
            );

            return response()->json([
                'success' => true,
                'reply' => '',
                'response' => '',
                'routed_to' => null,
                'automation_slug' => $automation->slug,
                'step_key' => null,
                'flow_completed' => false,
                'session_key' => $sessionKey,
                'visitor' => $identity->publicVisitor($visitor),
                'demo' => false,
            ]);
        }

        if ($automation->team)
        {
            $shopReply = $shop->reply($automation->team, $sessionKey, $message);
            if ($shopReply !== null)
            {
                $conversations->recordTurn(
                    $automation,
                    $sessionKey,
                    $message,
                    $shopReply,
                    $origin,
                    $media,
                );

                return response()->json([
                    'success' => true,
                    'reply' => $shopReply,
                    'response' => $shopReply,
                    'routed_to' => 'Catálogo',
                    'automation_slug' => $automation->slug,
                    'step_key' => null,
                    'flow_completed' => false,
                    'session_key' => $sessionKey,
                    'visitor' => $identity->publicVisitor($visitor),
                    'demo' => false,
                ]);
            }
        }

        try
        {
            $result = $runner->run(
                $automation,
                Automation::CHANNEL_API,
                $aiMessage,
                null,
                null,
                false,
                $sessionKey,
            );
        } catch (NotFoundHttpException $e)
        {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (AccessDeniedHttpException $e)
        {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
        }

        $conversations->recordTurn(
            $automation,
            $sessionKey,
            $message,
            (string) ($result['response'] ?? ''),
            $origin,
            $media,
        );

        return response()->json([
            'success' => true,
            'reply' => $result['response'],
            'response' => $result['response'],
            'routed_to' => $result['routed_to'] ?? null,
            'automation_slug' => $automation->slug,
            'step_key' => $result['step_key'] ?? null,
            'flow_completed' => (bool) ($result['flow_completed'] ?? false),
            'session_key' => $sessionKey,
            'visitor' => $identity->publicVisitor($identity->visitorFor($automation, $sessionKey)),
            'demo' => false,
        ]);
    }

    public function messages(
        Request $request,
        string $token,
        AssistantAutomationRunner $runner,
        SiteAssistantConversationService $conversations,
        SiteAssistantVisitorIdentityService $identity,
    ): JsonResponse {
        $validated = $request->validate([
            'session_key' => 'required|string|max:191',
            'after_id' => 'nullable|integer|min:0',
        ]);

        $automation = $runner->findByPublicToken($token);
        if (! $automation)
        {
            return response()->json([
                'success' => false,
                'message' => __('Automation not found.'),
            ], 404);
        }

        return response()->json([
            'success' => true,
            'session_key' => $validated['session_key'],
            'messages' => $conversations->publicMessagesForSession(
                $automation,
                $validated['session_key'],
                (int) ($validated['after_id'] ?? 0),
            ),
            'visitor' => $identity->publicVisitor(
                $identity->visitorFor($automation, $validated['session_key']),
            ),
        ]);
    }

    public function identify(
        IdentifySiteAssistantVisitorRequest $request,
        string $token,
        AssistantAutomationRunner $runner,
        SiteAssistantVisitorIdentityService $identity,
    ): JsonResponse {
        $automation = $runner->findByPublicToken($token);
        if (! $automation)
        {
            return response()->json([
                'success' => false,
                'message' => __('Automation not found.'),
            ], 404);
        }

        try
        {
            $runner->requireActive($automation, Automation::CHANNEL_API);
        } catch (NotFoundHttpException $e)
        {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (AccessDeniedHttpException $e)
        {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
        }

        $validated = $request->validated();
        $sessionKey = isset($validated['session_key']) && trim((string) $validated['session_key']) !== ''
            ? trim((string) $validated['session_key'])
            : (string) Str::uuid();

        $visitor = $identity->identify(
            $automation,
            $sessionKey,
            (string) $validated['email'],
            isset($validated['name']) ? (string) $validated['name'] : null,
            isset($validated['phone']) ? (string) $validated['phone'] : null,
            isset($validated['attribution']) && is_array($validated['attribution'])
                ? $validated['attribution']
                : null,
            isset($validated['landing']) ? (string) $validated['landing'] : null,
            isset($validated['intent']) ? (string) $validated['intent'] : null,
            isset($validated['message']) ? (string) $validated['message'] : null,
            isset($validated['country']) ? (string) $validated['country'] : null,
        );

        return response()->json([
            'success' => true,
            'session_key' => $sessionKey,
            'visitor' => $identity->publicVisitor($visitor),
        ]);
    }

    public function meta(string $token, AssistantAutomationRunner $runner): JsonResponse
    {
        $automation = $runner->findByPublicToken($token);
        if (! $automation || ! $automation->is_active)
        {
            return response()->json([
                'success' => false,
                'message' => __('Automation not found.'),
            ], 404);
        }

        if (! $automation->allowsChannel(Automation::CHANNEL_API))
        {
            return response()->json([
                'success' => false,
                'message' => __('This automation does not allow the API channel.'),
            ], 403);
        }

        $welcome = is_array($automation->settings)
            ? ($automation->settings['welcome_message'] ?? null)
            : null;

        return response()->json([
            'success' => true,
            'name' => $automation->name,
            'slug' => $automation->slug,
            'welcome_message' => $welcome,
            'has_flow' => $automation->hasFlowGraph(),
        ]);
    }

    private function isPhotoPlaceholder(string $message): bool
    {
        $normalized = mb_strtolower(trim($message));

        return in_array($normalized, ['[foto]', 'foto', '[imagen]', 'imagen'], true);
    }

    private function originChannel(Request $request, mixed $channel): string
    {
        if (is_string($channel) && trim($channel) !== '')
        {
            return SiteAssistantMessage::normalizeOrigin($channel);
        }

        $agent = strtolower((string) $request->userAgent());
        if (str_contains($agent, 'dart/') || str_contains($agent, 'wapify'))
        {
            return SiteAssistantMessage::CHANNEL_MOBILE;
        }

        return SiteAssistantMessage::CHANNEL_WEB;
    }
}
