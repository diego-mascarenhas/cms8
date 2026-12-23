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
     *     turns: list<array{heard: string, text: string}>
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
