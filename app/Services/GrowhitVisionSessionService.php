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
        ], now()->addHours(self::TTL_HOURS));

        return $sessionId;
    }

    /**
     * @return array{team_id: int, user_id: int|null, demo: bool}|null
     */
    public function find(string $sessionId): ?array
    {
        $session = Cache::get($this->key($sessionId));
        if (! is_array($session) || ! isset($session['team_id']))
        {
            return null;
        }

        return [
            'team_id' => (int) $session['team_id'],
            'user_id' => isset($session['user_id']) ? (int) $session['user_id'] : null,
            'demo' => (bool) ($session['demo'] ?? false),
        ];
    }

    private function key(string $sessionId): string
    {
        return 'growhit-vision-session:'.$sessionId;
    }
}
