<?php

namespace App\Services;

use App\Models\GameExperience;
use App\Models\Team;
use App\Support\AssignableTeamUsers;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

class GameExperienceService
{
    private const AWARDS = [
        'whatsapp_reply' => [5, 'Respuesta de WhatsApp'],
        'email_reply' => [10, 'Respuesta de correo'],
        'ticket_reply' => [10, 'Respuesta de ticket'],
        'ticket_resolved' => [25, 'Ticket resuelto'],
        'email_archive' => [2, 'Correo clasificado o archivado'],
        'assignment' => [3, 'Gestión asignada'],
        'positive_rating' => [30, 'Valoración positiva'],
        'clear_day' => [50, 'Día sin pendientes'],
    ];

    public function award(int $teamId, int $userId, string $action, string $subject, ?DateTimeInterface $receivedAt = null): void
    {
        if (! isset(self::AWARDS[$action]) || $subject === '' || $userId <= 0 || $teamId <= 0)
        {
            return;
        }

        try
        {
            $team = Team::query()->find($teamId);
            if (! $team || ((int) $team->user_id !== $userId && ! $team->users()
                ->whereKey($userId)->wherePivotIn('role', AssignableTeamUsers::ROLES)->exists()))
            {
                return;
            }

            $now = now();
            $xp = self::AWARDS[$action][0];
            if ($receivedAt && str_ends_with($action, '_reply') && $receivedAt <= $now && $receivedAt > $now->copy()->subMinutes(5))
            {
                $xp += 5;
            }
            if ($action === 'clear_day')
            {
                $subject = "user:{$userId}:{$subject}";
            }

            GameExperience::query()->insertOrIgnore([
                'team_id' => $teamId,
                'user_id' => $userId,
                'action' => $action,
                'subject' => $subject,
                'xp' => $xp,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $exception)
        {
            report($exception);
        }
    }

    public function summary(Team $team, int $userId, int $page): array
    {
        $events = GameExperience::query()->where('team_id', $team->id);
        $personal = (clone $events)->where('user_id', $userId);
        $totals = (clone $personal)->selectRaw('action, SUM(xp) as total')->groupBy('action')->pluck('total', 'action');
        $xp = (int) $totals->sum();
        $history = $personal->latest()->orderByDesc('id')->paginate(15, ['*'], 'page', $page);
        $members = AssignableTeamUsers::optionsForTeam($team);
        $now = now()->toImmutable();

        return [
            'xp' => $xp,
            'level' => intdiv($xp, 100) + 1,
            'weekly' => $this->ranking($events, $members, $now->startOfWeek(1)),
            'monthly' => $this->ranking($events, $members, $now->startOfMonth()),
            'medals' => array_values(array_filter([
                $xp > 0 ? 'Primeros pasos' : null,
                $xp >= 100 ? 'Centenario' : null,
                $xp >= 1000 ? 'Mil puntos' : null,
                isset($totals['ticket_resolved']) ? 'Primer ticket resuelto' : null,
                isset($totals['positive_rating']) ? 'Cliente satisfecho' : null,
                isset($totals['clear_day']) ? 'Día sin pendientes' : null,
                isset($totals['email_reply'], $totals['whatsapp_reply'], $totals['ticket_reply']) ? 'Atención multicanal' : null,
            ])),
            'history' => $history->map(function (GameExperience $event): array
            {
                [$base, $label] = self::AWARDS[$event->action] ?? [$event->xp, $event->action];

                return [
                    'action' => $label.($event->xp > $base ? ' · Respuesta rápida (+5 XP)' : ''),
                    'subject' => $event->subject,
                    'xp' => $event->xp,
                    'at' => $event->created_at->toISOString(),
                ];
            })->all(),
            'page' => $history->currentPage(),
            'pages' => $history->lastPage(),
        ];
    }

    private function ranking(Builder $events, Collection $members, DateTimeInterface $start): array
    {
        return (clone $events)->where('created_at', '>=', $start)
            ->whereIn('user_id', $members->keys())
            ->selectRaw('user_id, SUM(xp) as total')
            ->groupBy('user_id')->orderByDesc('total')->orderBy('user_id')
            ->get()->map(fn (GameExperience $row): array => [
                'userId' => (int) $row->user_id,
                'name' => $members[$row->user_id],
                'xp' => (int) $row->total,
            ])->all();
    }
}
