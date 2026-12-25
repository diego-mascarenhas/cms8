<?php

namespace App\Services;

use App\Models\Automation;
use App\Models\AutomationFlowSession;
use App\Models\AutomationStep;
use App\Models\Contact;
use App\Models\Team;
use App\Services\Assistant\AssistantActorContextService;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AssistantAutomationRunner
{
    public const ACTION_TYPE_SEND_FUNNEL_SUMMARY_EMAIL = 'send_funnel_summary_email';

    public function __construct(
        protected AssistantChatService $assistantChat,
        protected AutomationFlowEngine $flowEngine,
        protected AutomationFunnelCompletionNotifier $funnelCompletionNotifier,
        protected SiteAssistantVisitorIdentityService $visitorIdentity,
    ) {}

    public function findById(int $id, ?int $teamId = null): ?Automation
    {
        $query = Automation::query()->withoutGlobalScope('team')->whereKey($id);
        if ($teamId !== null)
        {
            $query->where('team_id', $teamId);
        }

        return $query->first();
    }

    public function findBySlug(string $slug, int $teamId): ?Automation
    {
        return Automation::forTeam($teamId)
            ->where('slug', $slug)
            ->first();
    }

    /** @return array{prompt_key?: string, automation_id?: int} */
    public function whatsAppProfileRoute(Team $team, array $directive): array
    {
        if (isset($directive['prompt']))
        {
            $name = mb_strtolower($directive['prompt']);
            $matches = collect(app(TeamSiteAssistantPromptService::class)->promptOptions($team))
                ->filter(fn (array $option): bool => $option['audience'] === 'customer'
                    && mb_strtolower(trim($option['section_label'])) === $name);

            return $matches->count() === 1 ? ['prompt_key' => $matches->first()['key']] : [];
        }
        if (isset($directive['funnel']))
        {
            $name = mb_strtolower($directive['funnel']);
            $matches = Automation::forTeam($team->id)->active()->funnels()->get()
                ->filter(fn (Automation $flow): bool => $flow->allowsChannel(Automation::CHANNEL_WHATSAPP)
                    && mb_strtolower(trim($flow->name)) === $name);

            return $matches->count() === 1 ? ['automation_id' => $matches->first()->id] : [];
        }

        return [];
    }

    public function findByPublicToken(string $token): ?Automation
    {
        $token = trim($token);
        if ($token === '')
        {
            return null;
        }

        return Automation::query()
            ->withoutGlobalScope('team')
            ->where('public_token', $token)
            ->first();
    }

    public function findDefaultForChannel(int $teamId, string $channel): ?Automation
    {
        $automations = Automation::forTeam($teamId)
            ->active()
            ->orderBy('id')
            ->get()
            ->filter(fn (Automation $automation) => $automation->allowsChannel($channel));

        $siteEmbed = $automations->first(
            fn (Automation $automation) => $automation->slug === TeamSiteAssistantPromptService::EMBED_SLUG,
        );

        return $siteEmbed ?? $automations->first();
    }

    /**
     * Automation that already has an open flow session awaiting a reply for this peer.
     */
    public function findAwaitingAutomation(int $teamId, string $channel, string $externalKey): ?Automation
    {
        $session = \App\Models\AutomationFlowSession::query()
            ->where('team_id', $teamId)
            ->where('channel', $channel)
            ->where('external_key', $externalKey)
            ->where('meta->awaiting_reply', true)
            ->orderByDesc('last_message_at')
            ->first();

        if ($session === null)
        {
            return null;
        }

        return $this->findById((int) $session->automation_id, $teamId);
    }

    /**
     * Resolve an automation slug from a free-text message (exact slug, /embudo slug, or entry_aliases).
     */
    public function resolveSlugFromMessage(string $message, int $teamId, string $channel): ?string
    {
        $normalized = mb_strtolower(trim($message));
        if ($normalized === '')
        {
            return null;
        }

        if (preg_match('/^\/(?:embudo|funnel)\s+([a-z0-9\-_]+)$/iu', $normalized, $matches) === 1)
        {
            return $this->slugIfAllowed($matches[1], $teamId, $channel);
        }

        if (preg_match('/^[a-z0-9][a-z0-9\-_]*$/u', $normalized) === 1)
        {
            $bySlug = $this->slugIfAllowed($normalized, $teamId, $channel);
            if ($bySlug !== null)
            {
                return $bySlug;
            }
        }

        $candidates = Automation::forTeam($teamId)
            ->active()
            ->get()
            ->filter(fn (Automation $automation) => $automation->allowsChannel($channel));

        foreach ($candidates as $automation)
        {
            $aliases = data_get($automation->settings, 'entry_aliases', []);
            if (! is_array($aliases))
            {
                continue;
            }

            foreach ($aliases as $alias)
            {
                if (! is_string($alias))
                {
                    continue;
                }
                if (mb_strtolower(trim($alias)) === $normalized)
                {
                    return $automation->slug;
                }
            }
        }

        return null;
    }

    /**
     * True when this WhatsApp peer has an open funnel session awaiting a reply.
     */
    public function hasAwaitingWhatsAppFlowSession(int $teamId, string $externalKey): bool
    {
        return \App\Models\AutomationFlowSession::query()
            ->where('team_id', $teamId)
            ->where('channel', Automation::CHANNEL_WHATSAPP)
            ->where('external_key', $externalKey)
            ->where('meta->awaiting_reply', true)
            ->exists();
    }

    private function slugIfAllowed(string $slug, int $teamId, string $channel): ?string
    {
        $automation = $this->findBySlug($slug, $teamId);
        if ($automation && $automation->is_active && $automation->allowsChannel($channel))
        {
            return $automation->slug;
        }

        return null;
    }

    /**
     * @throws NotFoundHttpException
     * @throws AccessDeniedHttpException
     */
    public function requireActive(Automation $automation, string $channel): Automation
    {
        if (! $automation->is_active)
        {
            throw new NotFoundHttpException(__('Automation is not active.'));
        }

        if (! $automation->allowsChannel($channel))
        {
            throw new AccessDeniedHttpException(__('This automation does not allow the :channel channel.', [
                'channel' => $channel,
            ]));
        }

        return $automation;
    }

    public function resolveForcedPromptKey(Automation $automation, string $channel): ?string
    {
        $this->requireActive($automation, $channel);

        return $automation->resolvedEntryPromptKey();
    }

    /**
     * Resolve funnel step + prompt key + appendix for tools-based channels (chat / WhatsApp).
     *
     * @return array{
     *     prompt_key: string|null,
     *     appendix: string|null,
     *     step: AutomationStep|null,
     *     completed: bool,
     *     automation: Automation|null,
     *     exit_automation?: Automation|null,
     *     completion_message?: string|null,
     *     session?: mixed
     * }
     */
    public function resolveFlowContext(
        int $teamId,
        string $channel,
        string $message,
        string $externalKey,
        ?string $automationSlug = null,
        ?int $automationId = null,
        ?string $existingForcedKey = null,
    ): array {
        $automation = null;
        if ($automationId !== null)
        {
            $automation = $this->findById($automationId, $teamId);
        } elseif ($automationSlug !== null && trim($automationSlug) !== '')
        {
            $automation = $this->findBySlug(trim($automationSlug), $teamId);
        } elseif (app(AssistantToolIntentPromptService::class)->matchesFlowReset($message))
        {
            $awaiting = $this->findAwaitingAutomation($teamId, $channel, $externalKey);
            if ($awaiting !== null)
            {
                $this->flowEngine->resetSession(
                    $this->flowEngine->sessionFor($awaiting, $channel, $externalKey),
                );
            }

            return [
                'prompt_key' => null,
                'appendix' => null,
                'step' => null,
                'completed' => false,
                'automation' => null,
            ];
        } else
        {
            // Prefer an open funnel session. The team default only applies when no site prompt owns the turn.
            $automation = $this->findAwaitingAutomation($teamId, $channel, $externalKey);
            if ($automation !== null && ! $this->shouldHonorAwaitingAutomation($teamId, $channel, $automation))
            {
                $automation = null;
            }
            if ($automation === null && $this->shouldUseDefaultAutomationForChannel($teamId, $channel))
            {
                $automation = $this->findDefaultForChannel($teamId, $channel);
            }
        }

        if ($automation === null || ! $automation->allowsChannel($channel) || ! $automation->is_active)
        {
            return [
                'prompt_key' => ($existingForcedKey !== null && trim($existingForcedKey) !== '') ? trim($existingForcedKey) : null,
                'appendix' => null,
                'step' => null,
                'completed' => false,
                'automation' => null,
            ];
        }

        if (! $automation->hasFlowGraph())
        {
            $key = ($existingForcedKey !== null && trim($existingForcedKey) !== '')
                ? trim($existingForcedKey)
                : $automation->resolvedEntryPromptKey();

            return [
                'prompt_key' => $key,
                'appendix' => null,
                'step' => null,
                'completed' => false,
                'automation' => $automation,
            ];
        }

        $session = $this->flowEngine->sessionFor($automation, $channel, $externalKey);
        $resolved = $this->flowEngine->resolveStepForMessage($session, $message);

        if (($resolved['exit_automation_id'] ?? null) !== null)
        {
            $exit = $this->findById((int) $resolved['exit_automation_id'], $teamId);

            if ($exit && $exit->is_active && $exit->allowsChannel($channel) && $this->isSendFunnelSummaryEmailAction($exit))
            {
                $this->funnelCompletionNotifier->notifyIfEligible(
                    $automation,
                    $session,
                    $session->currentStep,
                    true,
                );
                $this->flowEngine->resetSession($session);

                return [
                    'prompt_key' => null,
                    'appendix' => null,
                    'step' => null,
                    'completed' => true,
                    'automation' => $automation,
                    'exit_automation' => $exit,
                    'completion_message' => __('Listo. Te enviamos el resumen por email.'),
                    'session' => $session,
                ];
            }

            $this->flowEngine->resetSession($session);

            if ($exit && $exit->is_active && $exit->allowsChannel($channel))
            {
                return [
                    'prompt_key' => $exit->resolvedEntryPromptKey(),
                    'appendix' => null,
                    'step' => null,
                    'completed' => false,
                    'automation' => $exit,
                    'exit_automation' => $exit,
                ];
            }

            return [
                'prompt_key' => null,
                'appendix' => null,
                'step' => null,
                'completed' => true,
                'automation' => $automation,
                'exit_automation' => $exit,
                'session' => $session,
            ];
        }

        if ($resolved['completed'])
        {
            return [
                'prompt_key' => null,
                'appendix' => null,
                'step' => null,
                'completed' => true,
                'automation' => $automation,
            ];
        }

        $step = $resolved['step'];
        $promptKey = $step?->resolvedPromptKey()
            ?? (($existingForcedKey !== null && trim($existingForcedKey) !== '') ? trim($existingForcedKey) : $automation->resolvedEntryPromptKey());
        $appendix = $step ? $this->flowEngine->stepSystemAppendix($step) : null;

        return [
            'prompt_key' => $promptKey,
            'appendix' => $appendix !== '' ? $appendix : null,
            'step' => $step,
            'completed' => false,
            'automation' => $automation,
            'session' => $session,
        ];
    }

    public function markFlowAwaitingReply(mixed $session): void
    {
        if ($session)
        {
            $this->flowEngine->markAwaitingReply($session);
        }
    }

    /**
     * Run via AssistantChatService (API / embed / simple assistant path).
     *
     * @return array{response: string, routed_to: string|null, automation_id: int, automation_slug: string, step_key?: string|null, flow_completed?: bool, audio_base64?: string, audio_mime?: string}
     */
    public function run(
        Automation $automation,
        string $channel,
        string $message,
        ?UploadedFile $image = null,
        ?UploadedFile $audio = null,
        bool $respondWithVoice = false,
        ?string $sessionKey = null,
    ): array {
        $this->requireActive($automation, $channel);

        if ($this->isSendFunnelSummaryEmailAction($automation))
        {
            return [
                'response' => __('Esta acción se dispara desde una salida del embudo (Salida a automatización).'),
                'routed_to' => null,
                'automation_id' => $automation->id,
                'automation_slug' => $automation->slug,
                'step_key' => null,
                'flow_completed' => true,
            ];
        }

        $promptKey = $automation->resolvedEntryPromptKey();
        $guideParts = [];
        if ($channel === Automation::CHANNEL_API && $sessionKey)
        {
            $pinned = app(SiteAssistantConversationService::class)->inboundPromptKeyFor($automation, $sessionKey);
            if ($pinned !== null && $pinned !== '' && ! TeamSiteAssistantPromptService::isReservedOffKey($pinned))
            {
                $promptKey = $pinned;
            }
        }
        $runMessage = $message;
        $stepKey = null;
        $session = null;
        $step = null;

        if ($automation->hasFlowGraph())
        {
            $session = $this->flowEngine->sessionFor(
                $automation,
                $channel,
                $sessionKey ?: 'default',
            );
            $resolved = $this->flowEngine->resolveStepForMessage($session, $message);

            if (($resolved['exit_automation_id'] ?? null) !== null)
            {
                $exit = $this->findById((int) $resolved['exit_automation_id'], (int) $automation->team_id);

                if ($exit && $exit->is_active && $exit->allowsChannel($channel) && $this->isSendFunnelSummaryEmailAction($exit))
                {
                    $this->funnelCompletionNotifier->notifyIfEligible(
                        $automation,
                        $session,
                        $session->currentStep,
                        true,
                    );
                    $this->flowEngine->resetSession($session);

                    return [
                        'response' => __('Listo. Te enviamos el resumen por email.'),
                        'routed_to' => null,
                        'automation_id' => $exit->id,
                        'automation_slug' => $exit->slug,
                        'from_automation_id' => $automation->id,
                        'from_automation_slug' => $automation->slug,
                        'step_key' => null,
                        'flow_completed' => true,
                        'flow_exited' => true,
                    ];
                }

                $this->flowEngine->resetSession($session);

                if ($exit && $exit->is_active && $exit->allowsChannel($channel))
                {
                    $handed = $this->run($exit, $channel, $message, $image, $audio, $respondWithVoice, $sessionKey);

                    return array_merge($handed, [
                        'from_automation_id' => $automation->id,
                        'from_automation_slug' => $automation->slug,
                        'flow_exited' => true,
                    ]);
                }

                $this->funnelCompletionNotifier->notifyIfEligible(
                    $automation,
                    $session,
                    $session->currentStep,
                    true,
                );

                return [
                    'response' => __('Gracias. Hemos completado este flujo. Si necesitás algo más, escribime de nuevo.'),
                    'routed_to' => null,
                    'automation_id' => $automation->id,
                    'automation_slug' => $automation->slug,
                    'step_key' => null,
                    'flow_completed' => true,
                ];
            }

            if ($resolved['completed'])
            {
                $completedStep = $session->currentStep;
                $this->funnelCompletionNotifier->notifyIfEligible(
                    $automation,
                    $session,
                    $completedStep,
                    true,
                );
                $this->flowEngine->resetSession($session);

                return [
                    'response' => __('Gracias. Hemos completado este flujo. Si necesitás algo más, escribime de nuevo.'),
                    'routed_to' => null,
                    'automation_id' => $automation->id,
                    'automation_slug' => $automation->slug,
                    'step_key' => null,
                    'flow_completed' => true,
                ];
            }

            $step = $resolved['step'];
            if ($step instanceof AutomationStep)
            {
                $stepKey = $step->key;
                $promptKey = $step->resolvedPromptKey() ?? $promptKey;
                $appendix = $this->flowEngine->stepSystemAppendix($step);
                if ($appendix !== '')
                {
                    $guideParts[] = $appendix;
                    $runMessage = $appendix."\n\n---\n".__('Mensaje del usuario').":\n".$message;
                }
            }
        }

        $identityAppendix = $this->visitorIdentity->messageAppendix($automation, $sessionKey);
        if ($identityAppendix !== '')
        {
            $guideParts[] = $identityAppendix;
            $runMessage = $identityAppendix."\n\n---\n".$runMessage;
        }

        $history = null;
        if ($channel === Automation::CHANNEL_API && is_string($sessionKey) && trim($sessionKey) !== '')
        {
            $history = app(SiteAssistantConversationService::class)->promptHistory($automation, $sessionKey);
            if ($history === [])
            {
                $history = null;
            }
        }

        $textTurn = $image === null && $audio === null && ! $respondWithVoice;
        if ($channel === Automation::CHANNEL_API && $textTurn)
        {
            $result = $this->customerChannelReply($automation, $message, $promptKey, $sessionKey, $history ?? [], $guideParts);
        } else
        {
            $runArgs = [
                $runMessage,
                (int) $automation->team_id,
                $image,
                $audio,
                $respondWithVoice,
                $promptKey,
            ];
            if ($history !== null)
            {
                $runArgs[] = $history;
            }

            $result = $this->assistantChat->run(...$runArgs);
        }

        if ($session !== null)
        {
            $this->flowEngine->markAwaitingReply($session);
            $terminalStep = isset($step) && $step instanceof AutomationStep ? $step : null;
            $this->funnelCompletionNotifier->notifyIfEligible(
                $automation,
                $session->fresh(),
                $terminalStep,
                false,
            );
        }

        return array_merge($result, [
            'automation_id' => $automation->id,
            'automation_slug' => $automation->slug,
            'step_key' => $stepKey,
            'flow_completed' => false,
        ]);
    }

    /**
     * Public embed and any later text channel share the customer assistant turn.
     *
     * @param  list<string>  $guideParts
     * @param  list<array{direction: string, body: string}>  $history
     * @return array{response: string, routed_to: string|null}
     */
    private function customerChannelReply(Automation $automation, string $message, ?string $promptKey, ?string $sessionKey, array $history, array $guideParts): array
    {
        $contactId = null;
        $phone = null;
        $guestKey = is_string($sessionKey) && trim($sessionKey) !== '' ? trim($sessionKey) : null;
        if ($guestKey !== null)
        {
            $visitor = $this->visitorIdentity->visitorFor($automation, $guestKey);
            $resolvedContactId = (int) ($visitor['contact_id'] ?? 0);
            if ($resolvedContactId > 0)
            {
                $contactId = $resolvedContactId;
                $contact = Contact::withoutGlobalScopes()->find($contactId);
                $digits = preg_replace('/\D/', '', (string) ($contact?->phone ?? ''));
                $phone = is_string($digits) && $digits !== '' ? $digits : null;
            }
        }

        $guide = trim(implode("\n\n", array_filter($guideParts, fn (string $part): bool => trim($part) !== '')));
        $reply = app(ChatAssistantReplyService::class)->getReply(
            $message,
            $history,
            (int) $automation->team_id,
            true,
            null,
            $phone,
            $promptKey,
            $contactId,
            false,
            AssistantActorContextService::CHANNEL_WEB,
            false,
            $guide !== '' ? $guide : null,
            $guestKey,
        );

        $text = trim((string) ($reply['text'] ?? ''));
        if ($text === '')
        {
            $text = trim((string) ($reply['response'] ?? ''));
        }
        if ($text === '')
        {
            $text = trim((string) ($reply['message'] ?? ''));
        }

        return [
            'response' => $text,
            'routed_to' => $reply['routed_to'] ?? null,
        ];
    }

    /**
     * @return array{response: string, routed_to: string|null, automation_id: int|null, automation_slug: string|null, step_key?: string|null, flow_completed?: bool, audio_base64?: string, audio_mime?: string}
     *
     * @throws NotFoundHttpException
     * @throws AccessDeniedHttpException
     */
    public function runForTeam(
        int $teamId,
        string $channel,
        string $message,
        ?string $automationSlug = null,
        ?int $automationId = null,
        ?string $promptKeyOverride = null,
        ?string $sessionKey = null,
    ): array {
        $automation = null;
        $requestedExplicitly = false;

        if ($automationId !== null)
        {
            $requestedExplicitly = true;
            $automation = $this->findById($automationId, $teamId);
        } elseif ($automationSlug !== null && trim($automationSlug) !== '')
        {
            $requestedExplicitly = true;
            $automation = $this->findBySlug(trim($automationSlug), $teamId);
        }

        if ($requestedExplicitly && $automation === null)
        {
            throw new NotFoundHttpException(__('Automation not found.'));
        }

        if ($automation !== null)
        {
            return $this->run($automation, $channel, $message, null, null, false, $sessionKey);
        }

        $result = $this->assistantChat->run(
            $message,
            $teamId,
            null,
            null,
            false,
            ($promptKeyOverride !== null && trim($promptKeyOverride) !== '') ? trim($promptKeyOverride) : null,
        );

        return array_merge($result, [
            'automation_id' => null,
            'automation_slug' => null,
        ]);
    }

    public function resolveChannelPromptKey(
        int $teamId,
        string $channel,
        ?string $automationSlug = null,
        ?int $automationId = null,
        ?string $existingForcedKey = null,
    ): ?string {
        if ($existingForcedKey !== null && trim($existingForcedKey) !== '')
        {
            return trim($existingForcedKey);
        }

        $automation = null;
        if ($automationId !== null)
        {
            $automation = $this->findById($automationId, $teamId);
        } elseif ($automationSlug !== null && trim($automationSlug) !== '')
        {
            $automation = $this->findBySlug(trim($automationSlug), $teamId);
        } elseif ($this->shouldUseDefaultAutomationForChannel($teamId, $channel))
        {
            $automation = $this->findDefaultForChannel($teamId, $channel);
        }

        if ($automation === null)
        {
            return null;
        }

        try
        {
            return $this->resolveForcedPromptKey($automation, $channel);
        } catch (AccessDeniedHttpException|NotFoundHttpException)
        {
            return null;
        }
    }

    public function isSendFunnelSummaryEmailAction(Automation $automation): bool
    {
        if (! $automation->isAction())
        {
            return false;
        }

        return data_get($automation->settings, 'action_type') === self::ACTION_TYPE_SEND_FUNNEL_SUMMARY_EMAIL;
    }

    public function releaseAwaitingSessionsForTeam(int $teamId): void
    {
        $sessions = AutomationFlowSession::query()
            ->where('team_id', $teamId)
            ->where('meta->awaiting_reply', true)
            ->get();

        foreach ($sessions as $session)
        {
            $this->flowEngine->resetSession($session);
        }
    }

    protected function shouldUseDefaultAutomationForChannel(int $teamId, string $channel): bool
    {
        if ($channel === Automation::CHANNEL_API)
        {
            return true;
        }

        $team = Team::query()->find($teamId);
        if ($team === null)
        {
            return true;
        }

        return app(TeamSiteAssistantPromptService::class)->resolvedRoutingKey($team) === null;
    }

    protected function shouldHonorAwaitingAutomation(int $teamId, string $channel, Automation $awaiting): bool
    {
        if ($this->shouldUseDefaultAutomationForChannel($teamId, $channel))
        {
            return true;
        }

        $default = $this->findDefaultForChannel($teamId, $channel);

        return $default === null || $default->id !== $awaiting->id;
    }
}
