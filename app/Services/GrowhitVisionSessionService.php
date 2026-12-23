<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class GrowhitVisionSessionService
{
    public const TTL_HOURS = 2;

    public function open(int $teamId, ?int $userId, bool $demo): string
    {
        $sessionId = (string) Str::uuid();
        Cache::put($this->key($sessionId), [
            'team_id' => $teamId,
            'user_id' => $userId,
            'demo' => $demo,
            'contact_id' => null,
            'prompt_key' => null,
            'funnel_id' => null,
            'identified' => false,
            'follow_up' => null,
            'completed' => false,
            'turns' => [],
            'sentiment_id' => null,
            'intent_id' => null,
            'state_notes' => null,
            'state_persisted_contact_id' => null,
            'guest_contact_ids' => [],
        ], now()->addHours(self::TTL_HOURS));

        return $sessionId;
    }

    /**
     * @return array{team_id: int, user_id: int|null, demo: bool}|null
     */
    public function find(string $sessionId): ?array
    {
        $session = $this->snapshot($sessionId);
        if ($session === null)
        {
            return null;
        }

        return [
            'team_id' => $session['team_id'],
            'user_id' => $session['user_id'],
            'demo' => $session['demo'],
        ];
    }

    /**
     * @return array{
     *     team_id: int,
     *     user_id: int|null,
     *     demo: bool,
     *     contact_id: int|null,
     *     prompt_key: string|null,
     *     funnel_id: int|null,
     *     identified: bool,
     *     follow_up: string|null,
     *     completed: bool,
     *     turns: list<array{heard: string, text: string}>,
     *     sentiment_id: int|null,
     *     intent_id: int|null,
     *     state_notes: string|null,
     *     state_persisted_contact_id: int|null,
     *     guest_contact_ids: list<int>
     * }|null
     */
    public function snapshot(string $sessionId): ?array
    {
        $session = Cache::get($this->key($sessionId));
        if (! is_array($session) || ! isset($session['team_id']))
        {
            return null;
        }

        $turns = [];
        foreach ($session['turns'] ?? [] as $turn)
        {
            if (! is_array($turn))
            {
                continue;
            }

            $turns[] = [
                'heard' => trim((string) ($turn['heard'] ?? '')),
                'text' => trim((string) ($turn['text'] ?? '')),
            ];
        }

        $guestContactIds = [];
        foreach ($session['guest_contact_ids'] ?? [] as $guestContactId)
        {
            $guestContactId = (int) $guestContactId;
            if ($guestContactId > 0)
            {
                $guestContactIds[] = $guestContactId;
            }
        }

        return [
            'team_id' => (int) $session['team_id'],
            'user_id' => isset($session['user_id']) ? (int) $session['user_id'] : null,
            'demo' => (bool) ($session['demo'] ?? false),
            'contact_id' => isset($session['contact_id']) ? (int) $session['contact_id'] : null,
            'prompt_key' => isset($session['prompt_key']) ? (string) $session['prompt_key'] : null,
            'funnel_id' => isset($session['funnel_id']) ? (int) $session['funnel_id'] : null,
            'identified' => (bool) ($session['identified'] ?? false),
            'follow_up' => isset($session['follow_up']) ? (string) $session['follow_up'] : null,
            'completed' => (bool) ($session['completed'] ?? false),
            'turns' => $turns,
            'sentiment_id' => isset($session['sentiment_id']) ? (int) $session['sentiment_id'] : null,
            'intent_id' => isset($session['intent_id']) ? (int) $session['intent_id'] : null,
            'state_notes' => isset($session['state_notes']) ? (string) $session['state_notes'] : null,
            'state_persisted_contact_id' => isset($session['state_persisted_contact_id']) ? (int) $session['state_persisted_contact_id'] : null,
            'guest_contact_ids' => array_values(array_unique($guestContactIds)),
        ];
    }

    /**
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>|null
     */
    public function merge(string $sessionId, array $patch): ?array
    {
        $session = Cache::get($this->key($sessionId));
        if (! is_array($session) || ! isset($session['team_id']))
        {
            return null;
        }

        Cache::put($this->key($sessionId), array_merge($session, $patch), now()->addHours(self::TTL_HOURS));

        return $this->snapshot($sessionId);
    }

    private function key(string $sessionId): string
    {
        return 'growhit-vision-session:'.$sessionId;
    }
}
