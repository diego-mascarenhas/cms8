<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\Team;
use App\Support\MeetRoomLink;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

class ScheduledMeetingService
{
    public function invitation(CalendarEvent $event, Contact $guest): string
    {
        $payload = json_encode([
            'purpose' => 'meeting-guest-v1',
            'room' => $event->meeting_room,
            'team' => (int) $event->team_id,
            'membership' => (int) $guest->pivot->id,
            'email' => strtolower(trim($guest->email)),
            'start' => $event->start->timestamp,
            'end' => $event->end->timestamp,
        ], JSON_THROW_ON_ERROR);

        return rtrim(config('calendar.meet_url'), '/').'#guest.'.strtr(Crypt::encryptString($payload), '+/', '-_');
    }

    /** @return array{room: string, name: string, objectives: list<string>, title: string, ends_at: string, can_close: bool} */
    public function guest(string $invitation): array
    {
        try
        {
            $data = json_decode(Crypt::decryptString(strtr($invitation, '-_', '+/')), true);
        } catch (DecryptException)
        {
            abort(403);
        }

        abort_unless(($data['purpose'] ?? null) === 'meeting-guest-v1', 403);
        $event = $this->event($data['team'], $data['room']);
        abort_unless($event->start->timestamp === $data['start'] && $event->end->timestamp <= $data['end']
            && Team::query()->find($event->team_id)?->hasModule('meetings'), 403);

        $guest = $event->guests()->wherePivot('id', $data['membership'])
            ->where('contacts.team_id', $event->team_id)->first();
        abort_unless($guest && strtolower(trim((string) $guest->email)) === $data['email'], 403);

        return [
            'room' => $event->meeting_room,
            'name' => trim($guest->name.' '.$guest->surname) ?: 'Invitado',
            'objectives' => $event->meeting_objectives ?? [],
            'title' => $event->title,
            'ends_at' => $event->end->toIso8601String(),
            'can_close' => false,
        ];
    }

    public function close(CalendarEvent $event): CalendarEvent
    {
        if ($event->end->isFuture())
        {
            $event->update(['end' => now()]);
        }

        return $event->refresh();
    }

    public function scheduledEvent(int $teamId, string $room): CalendarEvent
    {
        $event = CalendarEvent::query()->where('team_id', $teamId)->where('meeting_room', $room)->first();
        abort_unless($event && ! $event->all_day && filled(config('calendar.meet_url'))
            && $event->url === MeetRoomLink::scheduled($room), 403);

        return $event;
    }

    public function event(int $teamId, string $room): CalendarEvent
    {
        $event = $this->scheduledEvent($teamId, $room);
        abort_unless(
            now()->between($event->start->copy()->subMinutes(30), $event->end->copy()->addHours(2)),
            403,
            'La sala está disponible desde 30 minutos antes hasta dos horas después del horario programado.',
        );

        return $event;
    }
}
