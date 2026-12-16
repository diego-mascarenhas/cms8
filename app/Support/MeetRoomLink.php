<?php

namespace App\Support;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Str;

class MeetRoomLink
{
    public static function scheduled(string $room): string
    {
        return rtrim(config('calendar.meet_url'), '/').'#calendar.'.$room;
    }

    public static function draft(User $user): string
    {
        $room = (string) Str::uuid();
        $drafts = session('calendar.room_drafts', []);
        $drafts[$room] = [$user->id, $user->current_team_id];
        session()->put('calendar.room_drafts', array_slice($drafts, -12, null, true));

        return self::scheduled($room);
    }

    public static function draftRoom(User $user, ?string $url): ?string
    {
        if (! $url || ! str_contains($url, '#calendar.'))
        {
            return null;
        }

        $room = Str::afterLast($url, '#calendar.');
        if (! Str::isUuid($room) || $url !== self::scheduled($room))
        {
            return null;
        }

        return session('calendar.room_drafts.'.$room) === [$user->id, $user->current_team_id] ? $room : null;
    }

    public static function forgetDraft(string $room): void
    {
        session()->forget('calendar.room_drafts.'.$room);
    }

    public static function forNewRoom(Team $team): ?string
    {
        return self::url($team, self::slug());
    }

    public static function base(Team $team): ?string
    {
        $site = $team->publicSiteUrl();
        if ($site === null)
        {
            return null;
        }

        return $site.'/meet';
    }

    public static function url(Team $team, string $room): ?string
    {
        $base = self::base($team);
        if ($base === null)
        {
            return null;
        }

        return $base.'/'.$room;
    }

    public static function slug(): string
    {
        return 'ra-'.substr(bin2hex(random_bytes(8)), 0, 12);
    }
}
