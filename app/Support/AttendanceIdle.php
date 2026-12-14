<?php

namespace App\Support;

class AttendanceIdle
{
    public static function thresholdMs(): int
    {
        $ms = (int) config('attendance.idle_ms', 300000);

        return max(60_000, $ms);
    }

    public static function shouldAutoPause(bool $running, bool $paused, int $idleMs, ?int $thresholdMs = null): bool
    {
        $threshold = $thresholdMs ?? self::thresholdMs();

        return $running && ! $paused && $idleMs >= $threshold;
    }

    public static function shouldAutoResume(bool $running, bool $paused, bool $autoPaused): bool
    {
        return $running && $paused && $autoPaused;
    }
}
