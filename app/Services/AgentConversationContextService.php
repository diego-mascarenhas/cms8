<?php

namespace App\Services;

use App\Models\AgentConversation;
use App\Models\AgentConversationMessage;
use App\Models\Conversation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class AgentConversationContextService
{
    public const AGENT_NAME = 'chat_assistant';

    public const DEFAULT_HISTORY_LIMIT = 20;

    /**
     * Latest active assistant conversation for the user (same scope as history), or null.
     */
    public function getAssistantConversationForUser(int $userId, ?int $teamId = null): ?AgentConversation
    {
        return $this->activeAssistantConversationQuery($userId, $teamId)->first();
    }

    public function getAssistantToolFlowRoutingKey(int $userId, int $teamId): ?string
    {
        $conversation = $this->getAssistantConversationForUser($userId, $teamId);
        $key = $conversation?->assistant_tool_flow_routing_key;

        return $key !== null && $key !== '' ? $key : null;
    }

    /**
     * Contact from the latest chat summary or scheduled activity in this assistant thread.
     */
    public function latestSummarizedContactId(int $userId, int $teamId): ?int
    {
        $conversation = $this->getAssistantConversationForUser($userId, $teamId);
        if ($conversation === null)
        {
            return null;
        }

        $messages = $conversation->messages()
            ->where('agent', self::AGENT_NAME)
            ->where('role', 'assistant')
            ->orderByDesc('created_at')
            ->limit(8)
            ->get(['tool_results']);

        foreach ($messages as $message)
        {
            $results = $message->tool_results;
            if (! is_array($results))
            {
                continue;
            }

            foreach ($results as $result)
            {
                if (! is_array($result))
                {
                    continue;
                }

                $name = (string) ($result['name'] ?? '');
                if (! in_array($name, ['summarize_client_conversation', 'create_contact_interaction'], true))
                {
                    continue;
                }

                $fromArguments = (int) ($result['arguments']['contact_id'] ?? 0);
                if ($fromArguments > 0)
                {
                    return $fromArguments;
                }

                $text = is_string($result['result'] ?? null) ? $result['result'] : '';
                if (preg_match('/contact id (\d+)|\(id:\s*(\d+)\)/i', $text, $match) === 1)
                {
                    $id = (int) (($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? 0));
                    if ($id > 0)
                    {
                        return $id;
                    }
                }
            }
        }

        return null;
    }

    public function clearAssistantToolFlowRoutingKey(int $userId, int $teamId): void
    {
        $conversation = $this->getAssistantConversationForUser($userId, $teamId);
        if ($conversation === null)
        {
            return;
        }

        $conversation->update(['assistant_tool_flow_routing_key' => null]);
    }

    /**
     * Hide current assistant history from UI and LLM context without deleting stored messages.
     * Reuses an empty active thread instead of stacking blank "Chat" tabs.
     */
    public function startFreshAssistantContext(int $userId, ?int $teamId = null): AgentConversation
    {
        $teamId = $this->resolveTeamId($teamId);
        $active = $this->getAssistantConversationForUser($userId, $teamId);

        if ($active !== null && ! $this->conversationHasUserMessages($active))
        {
            $active->assistant_tool_flow_routing_key = null;
            $active->title = 'Nueva conversación';
            $active->save();
            $active->touch();

            return $active->fresh() ?? $active;
        }

        $this->activeAssistantConversationQuery($userId, $teamId)
            ->update(['archived_at' => now()]);

        return $this->createAssistantConversation($userId, 'Nueva conversación', $teamId);
    }

    /**
     * Recent assistant threads for history UIs. Stable by last activity (does not pin active first).
     *
     * @return list<array{id: string, title: string, active: bool, flow_routing_key: string|null, updated_at: string|null, created_at: string|null}>
     */
    public function listAssistantConversations(int $userId, ?int $teamId = null, int $limit = 30): array
    {
        $teamId = $this->resolveTeamId($teamId);
        $query = AgentConversation::query()
            ->where('user_id', $userId)
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->limit(max(1, min($limit, 50)));

        if ($teamId !== null)
        {
            $query->where('team_id', $teamId);
        } else
        {
            $query->whereNull('team_id');
        }

        return $query->get(['id', 'title', 'archived_at', 'assistant_tool_flow_routing_key', 'updated_at', 'created_at'])
            ->map(fn (AgentConversation $conversation): array => $this->conversationPayload($conversation))
            ->values()
            ->all();
    }

    /**
     * @return array{id: string, title: string, active: bool, flow_routing_key: string|null, updated_at: string|null, created_at: string|null}
     */
    public function conversationPayload(AgentConversation $conversation): array
    {
        $flowKey = trim((string) ($conversation->assistant_tool_flow_routing_key ?? ''));

        return [
            'id' => (string) $conversation->id,
            'title' => $this->displayTitleForConversation($conversation),
            'active' => $conversation->archived_at === null,
            'flow_routing_key' => $flowKey !== '' ? $flowKey : null,
            'updated_at' => $conversation->updated_at?->toIso8601String(),
            'created_at' => $conversation->created_at?->toIso8601String(),
        ];
    }

    /**
     * Make one archived/active thread the only active assistant context for the user+team.
     * Does not bump updated_at so tab order stays stable in the UI.
     */
    public function activateAssistantConversation(int $userId, string $conversationId, ?int $teamId = null): ?AgentConversation
    {
        $teamId = $this->resolveTeamId($teamId);
        $query = AgentConversation::query()
            ->where('user_id', $userId)
            ->whereKey($conversationId);

        if ($teamId !== null)
        {
            $query->where('team_id', $teamId);
        } else
        {
            $query->whereNull('team_id');
        }

        $conversation = $query->first();
        if ($conversation === null)
        {
            return null;
        }

        $this->activeAssistantConversationQuery($userId, $teamId)
            ->where('id', '!=', $conversation->id)
            ->update(['archived_at' => now()]);

        if ($conversation->archived_at !== null)
        {
            AgentConversation::query()
                ->whereKey($conversation->id)
                ->update(['archived_at' => null]);
            $conversation->archived_at = null;
        }

        return $conversation->fresh();
    }

    /**
     * Archive a conversation (close tab). If it was active, leaves no active thread
     * so the caller can activate another open tab or start a fresh one.
     */
    public function closeAssistantConversation(int $userId, string $conversationId, ?int $teamId = null): ?AgentConversation
    {
        $teamId = $this->resolveTeamId($teamId);
        $query = AgentConversation::query()
            ->where('user_id', $userId)
            ->whereKey($conversationId);

        if ($teamId !== null)
        {
            $query->where('team_id', $teamId);
        } else
        {
            $query->whereNull('team_id');
        }

        $conversation = $query->first();
        if ($conversation === null)
        {
            return null;
        }

        if ($conversation->archived_at === null)
        {
            AgentConversation::query()
                ->whereKey($conversation->id)
                ->update(['archived_at' => now()]);
            $conversation->archived_at = now();
        }

        return $conversation->fresh() ?? $conversation;
    }

    /**
     * Resolve team ID for scoping: from auth user's current team, or null (conversations without team stay hidden in team context).
     */
    private function resolveTeamId(?int $teamId = null): ?int
    {
        if ($teamId !== null)
        {
            return $teamId;
        }

        return auth()->check() && auth()->user()->currentTeam
            ? (int) auth()->user()->currentTeam->id
            : null;
    }

    /**
     * Get or create an agent conversation for the given user_id, scoped to the given team (or current user's team).
     */
    public function getOrCreateConversation(int $userId, string $title = 'Chat', ?int $teamId = null): AgentConversation
    {
        $conversation = $this->getAssistantConversationForUser($userId, $teamId);

        if ($conversation)
        {
            return $conversation;
        }

        return $this->createAssistantConversation($userId, $title, $this->resolveTeamId($teamId));
    }

    /**
     * Load last N messages from the conversation for the given user_id, formatted for Claude.
     * Returns array of ['direction' => 'inbound'|'outbound', 'body' => string].
     *
     * @return array<int, array{direction: string, body: string}>
     */
    public function getHistoryForPrompt(int $userId, int $limit = self::DEFAULT_HISTORY_LIMIT, ?int $teamId = null): array
    {
        $conversation = $this->getAssistantConversationForUser($userId, $teamId);

        if (! $conversation)
        {
            return [];
        }

        $messages = $conversation->messages()
            ->where('agent', self::AGENT_NAME)
            ->orderBy('created_at')
            ->limit($limit)
            ->get();

        return $messages->map(fn (AgentConversationMessage $m) => [
            'direction' => $m->role === 'user' ? 'inbound' : 'outbound',
            'body' => $m->content,
        ])->values()->toArray();
    }

    /**
     * Get messages for display in the UI (e.g. web chat). Scoped to team so each team only sees its own assistant conversations.
     *
     * @return array<int, array{role: string, content: string, created_at: \Carbon\Carbon, routed_to: string|null, attachments: list<array{url: string, name: string, content_type?: string|null, size?: int|null}>}>
     */
    public function getMessagesForDisplay(int $userId, int $limit = 50, ?int $teamId = null): array
    {
        $conversation = $this->getAssistantConversationForUser($userId, $teamId);

        if (! $conversation)
        {
            return [];
        }

        return $conversation->messages()
            ->where('agent', self::AGENT_NAME)
            ->orderBy('created_at')
            ->limit($limit)
            ->get(['id', 'role', 'content', 'created_at', 'meta', 'attachments'])
            ->sortBy(fn (AgentConversationMessage $message): string => ($message->created_at?->format('Y-m-d H:i:s.u') ?? '').($message->role === 'user' ? '0' : '1'))
            ->values()
            ->map(fn (AgentConversationMessage $m) => [
                'role' => $m->role,
                'content' => $m->content,
                'created_at' => $m->created_at,
                'routed_to' => $m->role === 'assistant' ? ($m->meta['routed_to'] ?? null) : null,
                'attachments' => $this->attachmentsForDisplay($m),
            ])
            ->values()
            ->all();
    }

    /**
     * Persist only the agent's reply (when toggle is OFF - human reply). Keeps conversation context for the AI.
     *
     * @param  array<string, int>  $usage  e.g. ['prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3]
     * @param  array<string, mixed>  $meta
     * @param  array<int, mixed>  $toolCalls
     * @param  array<int, mixed>  $toolResults
     */
    public function persistAgentReply(
        int $userId,
        string $assistantContent,
        array $usage = [],
        array $meta = [],
        array $toolCalls = [],
        array $toolResults = [],
        ?int $teamId = null,
    ): void {
        $conversation = $this->getOrCreateConversation($userId, 'Chat', $teamId);

        $conversation->touch();

        $actorId = auth()->id() ?? $userId;

        AgentConversationMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'user_id' => $actorId,
            'agent' => self::AGENT_NAME,
            'role' => 'assistant',
            'content' => $assistantContent,
            'attachments' => [],
            'tool_calls' => $toolCalls,
            'tool_results' => $toolResults,
            'usage' => $usage,
            'meta' => $meta,
        ]);
    }

    /**
     * Append user and assistant messages to the conversation and update conversation timestamp.
     *
     * @param  array<string, int>  $assistantUsage  e.g. ['prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3]
     * @param  array<string, mixed>  $assistantMeta  e.g. ['routed_to' => '...']
     * @param  array<int, mixed>  $assistantToolCalls
     * @param  array<int, mixed>  $assistantToolResults
     * @param  bool  $assistantFlowRoutingKeySpecified  When true, updates {@see AgentConversation::$assistant_tool_flow_routing_key} (null clears).
     * @param  list<array{url: string, name: string, content_type?: string|null, size?: int|null}>  $userAttachments
     * @param  list<array{url: string, name: string, content_type?: string|null, size?: int|null}>  $assistantAttachments
     */
    public function persistMessages(
        int $userId,
        string $userContent,
        string $assistantContent,
        ?string $routedTo = null,
        array $assistantUsage = [],
        array $assistantMeta = [],
        array $assistantToolCalls = [],
        array $assistantToolResults = [],
        ?int $teamId = null,
        bool $assistantFlowRoutingKeySpecified = false,
        ?string $assistantFlowRoutingKey = null,
        array $userAttachments = [],
        array $assistantAttachments = [],
    ): void {
        $conversation = $this->getOrCreateConversation(
            $userId,
            $this->previewTitleFromUserMessage($userContent),
            $teamId,
        );

        if ($this->isPlaceholderConversationTitle((string) $conversation->title))
        {
            $conversation->title = $this->previewTitleFromUserMessage($userContent);
            $conversation->save();
        }

        $conversation->touch();

        $actorId = auth()->id() ?? $userId;

        AgentConversationMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'user_id' => $actorId,
            'agent' => self::AGENT_NAME,
            'role' => 'user',
            'content' => $userContent,
            'attachments' => $this->normalizeAttachments($userAttachments),
            'tool_calls' => [],
            'tool_results' => [],
            'usage' => [],
            'meta' => [],
        ]);

        $meta = $routedTo !== null ? array_merge($assistantMeta, ['routed_to' => $routedTo]) : $assistantMeta;

        AgentConversationMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'user_id' => $actorId,
            'agent' => self::AGENT_NAME,
            'role' => 'assistant',
            'content' => $assistantContent,
            'attachments' => $this->normalizeAttachments($assistantAttachments),
            'tool_calls' => $assistantToolCalls,
            'tool_results' => $assistantToolResults,
            'usage' => $assistantUsage,
            'meta' => $meta,
        ]);

        if ($assistantFlowRoutingKeySpecified)
        {
            $conversation->update([
                'assistant_tool_flow_routing_key' => $assistantFlowRoutingKey,
            ]);
        }
    }

    /**
     * When the model commits a flow, keep the contact pin in sync so the next
     * inbound WhatsApp turn uses that prompt instead of a previous pin.
     *
     * @param  array<string, mixed>  $replyResponse
     */
    public function persistCommittedFlowOnContact(?int $contactId, array $replyResponse): void
    {
        if (! (bool) ($replyResponse['assistant_flow_routing_key_specified'] ?? false))
        {
            return;
        }

        $key = trim((string) ($replyResponse['assistant_flow_routing_key'] ?? ''));
        if ($contactId === null || $contactId < 1 || $key === '')
        {
            return;
        }

        $contact = \App\Models\Contact::withoutGlobalScopes()->find($contactId);
        $contact?->pinInboundChatAssistantPrompt($key);
    }

    private function activeAssistantConversationQuery(int $userId, ?int $teamId = null): Builder
    {
        $teamId = $this->resolveTeamId($teamId);
        $query = AgentConversation::query()
            ->where('user_id', $userId)
            ->whereNull('archived_at')
            ->orderByDesc('updated_at');

        if ($teamId !== null)
        {
            $query->where('team_id', $teamId);
        } else
        {
            $query->whereNull('team_id');
        }

        return $query;
    }

    private function createAssistantConversation(int $userId, string $title, ?int $teamId): AgentConversation
    {
        $payload = [
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'title' => $this->normalizeConversationTitle($title),
        ];
        if ($teamId !== null)
        {
            $payload['team_id'] = $teamId;
        }

        return AgentConversation::create($payload);
    }

    /**
     * Ensure title fits MySQL varchar(255) safely (multibyte / promos pasted on WhatsApp).
     */
    private function normalizeConversationTitle(string $title): string
    {
        $t = preg_replace('/\s+/u', ' ', trim($title));
        if ($t === '' || $this->isPlaceholderConversationTitle($t))
        {
            return 'Nueva conversación';
        }

        if (function_exists('mb_substr'))
        {
            return mb_substr($t, 0, 191);
        }

        return substr($t, 0, 191);
    }

    /**
     * Short preview for new conversations (full body stays in agent_conversation_messages.content).
     */
    private function previewTitleFromUserMessage(string $userContent): string
    {
        $t = preg_replace('/\s+/u', ' ', trim($userContent));
        if ($t === '')
        {
            return 'Nueva conversación';
        }

        if (function_exists('mb_substr'))
        {
            return mb_substr($t, 0, 100);
        }

        return substr($t, 0, 100);
    }

    private function isPlaceholderConversationTitle(string $title): bool
    {
        $normalized = mb_strtolower(trim($title));

        return $normalized === '' || $normalized === 'chat' || $normalized === 'nueva conversación';
    }

    /**
     * @return list<array{url: string, name: string, content_type: string|null, size: int|null}>
     */
    private function attachmentsForDisplay(AgentConversationMessage $message): array
    {
        $stored = $this->normalizeAttachments(is_array($message->attachments) ? $message->attachments : []);
        if ($stored !== [] || $message->role !== 'user')
        {
            return $stored;
        }

        return $this->legacyAttachmentsFromContent((string) $message->content);
    }

    /**
     * Recover preview URLs for older messages that only stored an attachment label in content.
     *
     * @return list<array{url: string, name: string, content_type: string|null, size: int|null}>
     */
    private function legacyAttachmentsFromContent(string $content): array
    {
        if (preg_match('/📎\s*(?:Documento adjunto:\s*)?(.+)$/u', $content, $matches) !== 1)
        {
            return [];
        }

        $names = collect(explode(',', $matches[1]))
            ->map(fn (string $name): string => trim($name))
            ->filter()
            ->values()
            ->all();

        if ($names === [])
        {
            return [];
        }

        $resolved = [];
        foreach ($names as $name)
        {
            $match = Conversation::query()
                ->whereNotNull('media')
                ->where('media', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $name).'%')
                ->orderByDesc('id')
                ->first();

            if ($match === null || ! is_array($match->media))
            {
                continue;
            }

            foreach ($match->media as $item)
            {
                if (! is_array($item))
                {
                    continue;
                }

                if (trim((string) ($item['name'] ?? '')) !== $name)
                {
                    continue;
                }

                $normalized = $this->normalizeAttachments([$item]);
                if ($normalized !== [])
                {
                    $resolved[] = $normalized[0];
                }
            }
        }

        return $resolved;
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @return list<array{url: string, name: string, content_type: string|null, size: int|null}>
     */
    private function normalizeAttachments(array $attachments): array
    {
        $normalized = [];

        foreach ($attachments as $attachment)
        {
            if (! is_array($attachment))
            {
                continue;
            }

            $url = trim((string) ($attachment['url'] ?? ''));
            $name = trim((string) ($attachment['name'] ?? ''));
            if ($url === '' || $name === '')
            {
                continue;
            }

            $size = $attachment['size'] ?? null;
            $normalized[] = [
                'url' => $url,
                'name' => $name,
                'content_type' => isset($attachment['content_type']) ? (string) $attachment['content_type'] : null,
                'size' => is_numeric($size) ? (int) $size : null,
            ];
        }

        return $normalized;
    }

    private function conversationHasUserMessages(AgentConversation $conversation): bool
    {
        return $conversation->messages()
            ->where('agent', self::AGENT_NAME)
            ->where('role', 'user')
            ->exists();
    }

    /**
     * Prefer a real stored title; otherwise the first user message; otherwise "Nueva conversación".
     * Backfills placeholder titles when a first user message exists.
     */
    private function displayTitleForConversation(AgentConversation $conversation): string
    {
        $stored = trim((string) ($conversation->title ?: ''));
        if (! $this->isPlaceholderConversationTitle($stored))
        {
            return $this->normalizeConversationTitle($stored);
        }

        $firstUserMessage = $conversation->messages()
            ->where('agent', self::AGENT_NAME)
            ->where('role', 'user')
            ->orderBy('created_at')
            ->first();

        $fromMessage = $firstUserMessage instanceof AgentConversationMessage
            ? $this->previewTitleFromUserMessage((string) $firstUserMessage->content)
            : 'Nueva conversación';

        if ($fromMessage !== 'Nueva conversación' && $this->isPlaceholderConversationTitle($stored))
        {
            $conversation->title = $fromMessage;
            $conversation->save();
        }

        return $this->normalizeConversationTitle($fromMessage);
    }
}
