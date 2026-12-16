<?php

namespace App\Support;

use App\Models\Team;

class MeetRoomLink
{
    public static function scheduled(string $room): string
    {
        return rtrim(config('calendar.meet_url'), '/').'#calendar.'.$room;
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
