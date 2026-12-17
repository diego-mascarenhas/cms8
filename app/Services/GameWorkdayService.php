<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Contact;
use App\Models\User;
use App\Support\RevisionAlphaOrganization;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class GameWorkdayService
{
    public function __construct(private readonly GameExperienceService $experience) {}

    public function profile(int $teamId, User $user): array
    {
        if (! RevisionAlphaOrganization::appliesTo($teamId))
        {
            return [];
        }

        $key = RevisionAlphaOrganization::personKeyFor($user);

        return collect(RevisionAlphaOrganization::people())->firstWhere('key', $key) ?? [];
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @return array{state: string, totalSeconds: int, remainingSeconds: int, activeSeconds: int, bonusSeconds: int}
     */
    public function summary(int $teamId, int $userId, CarbonInterface $now, array $profile, Collection $contacts): array
    {
        $bonusSeconds = $this->experience->todayEnergySeconds($teamId, $userId, $now);
        $weekday = strtolower($now->format('l'));
        $available = in_array($now->dayOfWeekIso, $profile['work_weekdays'] ?? [1, 2, 3, 4, 5], true);
        $weekly = $contacts->pluck('weeklyAvailability')->filter();
        if ($weekly->isNotEmpty())
        {
            $available = $weekly->every(fn ($days): bool => (bool) $days->{$weekday});
        }
        if (! $available || $contacts->contains(fn (Contact $contact): bool => $contact->absences->contains(
            fn ($absence): bool => $absence->absence_date->toDateString() === $now->toDateString(),
        )))
        {
            return $this->status('off', 0, 0, 0, $bonusSeconds);
        }

        if (empty($profile['work_starts_at']))
        {
            $tracked = $this->trackedDay($teamId, $userId, $now, $bonusSeconds);
            if ($tracked !== null)
            {
                return $tracked;
            }
        }

        $total = $remaining = $active = 0;
        foreach ($this->periods($profile, $now->dayOfWeekIso) as $period)
        {
            $start = $now->copy()->setTimeFromTimeString($period['starts_at'])->getTimestamp();
            $end = $now->copy()->setTimeFromTimeString($period['ends_at'])->getTimestamp();
            $total += $end - $start;
            $remaining += max(0, $end - max($now->getTimestamp(), $start));
            if ($start <= $now->getTimestamp() && $now->getTimestamp() < $end)
            {
                $active = $end - $now->getTimestamp();
            }
        }

        $state = match (true)
        {
            $total === 0 => 'off',
            $remaining === 0 && $bonusSeconds === 0 => 'finished',
            $active > 0 => 'active',
            $remaining === $total => 'upcoming',
            default => 'paused',
        };

        return $this->status($state, $total, $remaining, $active, $bonusSeconds);
    }

    /** @return list<array{starts_at: string, ends_at: string}> */
    private function periods(array $profile, int $weekday): array
    {
        if (empty($profile['work_from_calendar']))
        {
            return [[
                'starts_at' => $profile['work_starts_at'] ?? '09:00',
                'ends_at' => $profile['work_ends_at'] ?? '17:00',
            ]];
        }

        $processes = collect(RevisionAlphaOrganization::processes())->where('responsible_key', $profile['key'])->values()->all();
        $grid = RevisionAlphaOrganization::weekGrid($processes, RevisionAlphaOrganization::departments());
        $periods = [];
        foreach ($grid['days'][$weekday] as $block)
        {
            if (! $block['counts_as_work'])
            {
                continue;
            }
            $last = array_key_last($periods);
            if ($last !== null && $periods[$last]['ends_at'] >= $block['starts_at'])
            {
                $periods[$last]['ends_at'] = max($periods[$last]['ends_at'], $block['ends_at']);
            } else
            {
                $periods[] = ['starts_at' => $block['starts_at'], 'ends_at' => $block['ends_at']];
            }
        }

        return $periods;
    }

    private function trackedDay(int $teamId, int $userId, CarbonInterface $now, int $bonusSeconds = 0): ?array
    {
        $start = $now->copy()->startOfDay();
        $entries = Attendance::query()->where('team_id', $teamId)->where('user_id', $userId)
            ->whereBetween('start_at', [$start->copy()->utc(), $now->copy()->utc()])->get();
        if ($entries->isEmpty())
        {
            return null;
        }

        $worked = 0;
        $running = false;
        foreach ($entries as $entry)
        {
            $end = $entry->end_at ?? $entry->paused_at ?? $now;
            $worked += max(0, $end->getTimestamp() - $entry->start_at->getTimestamp() - (int) $entry->paused_seconds);
            $running = $running || ($entry->isRunning() && ! $entry->paused_at);
        }
        $total = 8 * 3600;
        $remaining = max(0, $total - $worked);
        $state = $remaining === 0 && $bonusSeconds === 0 ? 'finished' : ($running ? 'active' : 'paused');

        return $this->status($state, $total, $remaining, $running ? $remaining : 0, $bonusSeconds);
    }

    private function status(string $state, int $totalSeconds, int $remainingSeconds, int $activeSeconds = 0, int $bonusSeconds = 0): array
    {
        return compact('state', 'totalSeconds', 'remainingSeconds', 'activeSeconds', 'bonusSeconds');
    }
}
