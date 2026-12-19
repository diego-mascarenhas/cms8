<?php

namespace App\Services;

use App\Mail\MeetingInviteMail;
use App\Mail\MeetingPollMail;
use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\ContactWeeklyAvailability;
use App\Models\Enterprise;
use App\Models\MeetingPoll;
use App\Models\MeetingPollGuest;
use App\Models\Team;
use App\Models\User;
use App\Support\AssignableTeamUsers;
use App\Support\CalendarEventDateTimeParser;
use App\Support\MeetRoomLink;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MeetingDeskService
{
    public function __construct(
        private readonly CalendarEventInvitationService $invitations,
    ) {}

    /**
     * @return array{templates: list<array{key: string, label: string, prompt: string}>, people: list<array{id: string, name: string, email: string, kind: string}>, polls: list<array<string, mixed>>, availability: array{weekdays: array<string, bool>, absences: list<string>, slots: list<array{weekday: string, start_time: string, end_time: string}>}}
     */
    public function catalog(Team $team, User $user): array
    {
        return [
            'templates' => $this->templates(),
            'people' => $this->people($team),
            'polls' => $this->polls($team),
            'availability' => $this->hostAvailability($team, $user),
        ];
    }

    /**
     * @return array{id: string, name: string, email: string, kind: string}
     */
    public function storeClient(Team $team, User $user, string $name, string $email): array
    {
        $email = strtolower(trim($email));
        $name = trim($name);
        $existing = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereRaw('lower(email) = ?', [$email])
            ->first();
        if ($existing instanceof Contact)
        {
            return $this->personFromContact($existing);
        }

        $statusId = (int) (ContactStatus::query()->where('name', 'Cliente')->value('id') ?? 5);
        $contact = DB::transaction(function () use ($team, $user, $name, $email, $statusId): Contact
        {
            $enterprise = Enterprise::query()->create([
                'team_id' => $team->id,
                'type_id' => 1,
                'name' => $name,
                'email' => $email,
                'status_id' => 2,
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
            ]);
            $contact = Contact::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'name' => $name,
                'email' => $email,
                'language' => 'es',
                'country' => 724,
                'status_id' => $statusId,
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
                'current_enterprise_id' => $enterprise->id,
            ]);
            $contact->enterprises()->attach($enterprise->id);

            return $contact;
        });

        return $this->personFromContact($contact);
    }

    /**
     * @param  list<string>  $participantIds
     * @param  list<array{start: string, end: string}>  $slots
     * @return array<string, mixed>
     */
    public function schedule(Team $team, User $user, string $title, string $template, array $participantIds, array $slots): array
    {
        $this->assertTemplate($template);
        $contacts = $this->resolveParticipants($team, $user, $participantIds);
        if ($contacts === [])
        {
            throw ValidationException::withMessages(['participants' => 'Elegí al menos una persona con correo.']);
        }

        $poll = DB::transaction(function () use ($team, $user, $title, $template, $contacts, $slots): MeetingPoll
        {
            $poll = MeetingPoll::query()->create([
                'team_id' => $team->id,
                'user_id' => $user->id,
                'title' => $title,
                'template' => $template,
                'status' => 'open',
            ]);
            foreach ($slots as $slot)
            {
                $start = CalendarEventDateTimeParser::parseForStorage($slot['start']);
                $end = CalendarEventDateTimeParser::parseForStorage($slot['end']);
                if ($start->lt(now()->startOfMinute()))
                {
                    throw ValidationException::withMessages(['slots' => 'No se pueden proponer fechas ni horas pasadas.']);
                }
                if ($end->lte($start))
                {
                    throw ValidationException::withMessages(['slots' => 'Cada fecha necesita un horario de fin posterior al inicio.']);
                }
                $minutes = (int) $start->diffInMinutes($end);
                if ($minutes < 15 || $minutes > 240)
                {
                    throw ValidationException::withMessages(['slots' => 'La reunión debe durar entre 15 minutos y 4 horas.']);
                }
                $wallStart = $start->copy()->timezone(CalendarEventDateTimeParser::wallClockTimezone());
                $wallEnd = $end->copy()->timezone(CalendarEventDateTimeParser::wallClockTimezone());
                $this->assertHostAvailable($team, $user, $wallStart, $wallEnd);
                $poll->slots()->create([
                    'starts_at' => $start,
                    'ends_at' => $end,
                ]);
            }
            foreach ($contacts as $contact)
            {
                $poll->guests()->create(['contact_id' => $contact->id]);
            }

            return $poll->load(['slots', 'guests.contact']);
        });

        $this->notifyPoll($poll);

        return $this->pollPayload($poll);
    }

    /**
     * @param  list<string>  $participantIds
     * @return array{id: int, title: string, start: string, end: string, url: string}
     */
    public function book(Team $team, User $user, string $title, string $template, array $participantIds, string $startRaw, string $endRaw): array
    {
        $this->assertTemplate($template);
        $contacts = $this->resolveParticipants($team, $user, $participantIds);
        if ($contacts === [])
        {
            throw ValidationException::withMessages(['participants' => 'Elegí al menos una persona con correo.']);
        }

        $start = CalendarEventDateTimeParser::parseForStorage($startRaw);
        $end = CalendarEventDateTimeParser::parseForStorage($endRaw);
        if ($start->lt(now()->startOfMinute()))
        {
            throw ValidationException::withMessages(['start' => 'No se pueden elegir fechas ni horas pasadas.']);
        }
        if ($end->lte($start))
        {
            throw ValidationException::withMessages(['end' => 'El horario de fin tiene que ser posterior al inicio.']);
        }
        $minutes = (int) $start->diffInMinutes($end);
        if ($minutes < 15 || $minutes > 240)
        {
            throw ValidationException::withMessages(['end' => 'La reunión debe durar entre 15 minutos y 4 horas.']);
        }

        $wallStart = $start->copy()->timezone(CalendarEventDateTimeParser::wallClockTimezone());
        $wallEnd = $end->copy()->timezone(CalendarEventDateTimeParser::wallClockTimezone());
        if ($wallStart->toDateString() !== $wallEnd->toDateString())
        {
            throw ValidationException::withMessages(['end' => 'El horario tiene que quedar en el mismo día.']);
        }
        $this->assertHostAvailable($team, $user, $wallStart, $wallEnd);

        $room = (string) Str::uuid();
        $objectives = [(string) config('calendar.meeting_templates')[$template]['prompt']];
        $event = CalendarEvent::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'title' => $title,
            'start' => $start,
            'end' => $end,
            'all_day' => false,
            'url' => MeetRoomLink::scheduled($room),
            'meeting_room' => $room,
            'meeting_objectives' => $objectives,
            'label' => 'Business',
        ]);
        $event->guests()->sync(array_map(fn (Contact $contact): int => (int) $contact->id, $contacts));
        $this->invitations->notify($event->load('guests'), 'created');

        return [
            'id' => (int) $event->id,
            'title' => (string) $event->title,
            'start' => CalendarEventDateTimeParser::formatWallClock($event->start),
            'end' => CalendarEventDateTimeParser::formatWallClock($event->end),
            'url' => (string) $event->url,
        ];
    }

    /**
     * @param  list<string>  $participantIds
     * @return array{sent: int, title: string, prompt: string}
     */
    public function invite(Team $team, User $user, string $template, array $participantIds, string $invitationUrl): array
    {
        $this->assertTemplate($template);
        $this->assertInvitationUrl($invitationUrl);
        $contacts = $this->resolveParticipants($team, $user, $participantIds);
        if ($contacts === [])
        {
            throw ValidationException::withMessages(['participants' => 'Elegí al menos una persona con correo.']);
        }

        $prompt = (string) config('calendar.meeting_templates')[$template]['prompt'];
        $title = (string) config('calendar.meeting_templates')[$template]['label'];
        $sender = $this->sender($team);
        $sent = 0;
        $seen = [];

        foreach ($contacts as $contact)
        {
            $email = strtolower(trim((string) $contact->email));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || isset($seen[$email]))
            {
                continue;
            }
            $seen[$email] = true;
            $name = trim((string) $contact->name.' '.(string) ($contact->surname ?? ''));
            try
            {
                Mail::to($email, $name !== '' ? $name : null)->send(new MeetingInviteMail(
                    guestName: $name,
                    title: $title,
                    prompt: $prompt,
                    url: $invitationUrl,
                    fromAddress: $sender['from_address'],
                    fromName: $sender['from_name'],
                ));
                $sent++;
            } catch (\Throwable $exception)
            {
                Log::warning('Meeting invite email failed', [
                    'team_id' => $team->id,
                    'email' => $email,
                    'error' => $exception::class,
                ]);
            }
        }

        return ['sent' => $sent, 'title' => $title, 'prompt' => $prompt];
    }

    /**
     * @return array<string, mixed>
     */
    public function confirm(Team $team, User $user, int $pollId, int $slotId): array
    {
        $poll = MeetingPoll::query()
            ->where('team_id', $team->id)
            ->whereKey($pollId)
            ->with(['slots', 'guests.contact'])
            ->first();
        abort_unless($poll instanceof MeetingPoll, 404);
        abort_unless($poll->status === 'open', 409);
        $slot = $poll->slots->firstWhere('id', $slotId);
        abort_unless($slot !== null, 422);

        $room = (string) Str::uuid();
        $objectives = [(string) config('calendar.meeting_templates')[$poll->template]['prompt']];
        $event = CalendarEvent::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'title' => $poll->title,
            'start' => $slot->starts_at,
            'end' => $slot->ends_at,
            'all_day' => false,
            'url' => MeetRoomLink::scheduled($room),
            'meeting_room' => $room,
            'meeting_objectives' => $objectives,
            'label' => 'Business',
        ]);
        $event->guests()->sync($poll->guests->pluck('contact_id')->all());
        $poll->update([
            'status' => 'confirmed',
            'calendar_event_id' => $event->id,
        ]);
        $this->invitations->notify($event->load('guests'), 'created');

        return $this->pollPayload($poll->refresh()->load(['slots', 'guests.contact']));
    }

    /**
     * @return array{title: string, guest: string, dates: list<array{id: int, label: string}>, selected: list<int>}
     */
    public function availability(string $invitation): array
    {
        [$poll, $guest] = $this->guestPoll($invitation);

        return [
            'title' => $poll->title,
            'guest' => trim($guest->contact->name.' '.$guest->contact->surname) ?: 'Invitado',
            'dates' => $poll->slots->map(fn ($slot): array => [
                'id' => (int) $slot->id,
                'label' => $this->slotLabel($slot->starts_at, $slot->ends_at),
            ])->values()->all(),
            'selected' => array_map('intval', $guest->available_slot_ids ?? []),
        ];
    }

    /**
     * @param  list<int>  $slotIds
     * @return array{title: string, guest: string, dates: list<array{id: int, label: string}>, selected: list<int>}
     */
    public function saveAvailability(string $invitation, array $slotIds): array
    {
        [$poll, $guest] = $this->guestPoll($invitation);
        abort_unless($poll->status === 'open', 409);
        $allowed = $poll->slots->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $selected = array_values(array_unique(array_map('intval', $slotIds)));
        foreach ($selected as $slotId)
        {
            abort_unless(in_array($slotId, $allowed, true), 422);
        }
        $guest->update([
            'available_slot_ids' => $selected,
            'responded_at' => now(),
        ]);

        return $this->availability($invitation);
    }

    public function availabilityUrl(MeetingPollGuest $guest): string
    {
        $payload = json_encode([
            'purpose' => 'meeting-poll-v1',
            'poll' => (int) $guest->meeting_poll_id,
            'guest' => (int) $guest->id,
            'email' => strtolower(trim((string) $guest->contact->email)),
        ], JSON_THROW_ON_ERROR);

        return $this->gameOrigin().'/disponibilidad#'.strtr(Crypt::encryptString($payload), '+/', '-_');
    }

    /**
     * @return list<array{key: string, label: string, prompt: string}>
     */
    private function templates(): array
    {
        $templates = [];
        foreach (config('calendar.meeting_templates') as $key => $template)
        {
            $templates[] = [
                'key' => (string) $key,
                'label' => (string) $template['label'],
                'prompt' => (string) $template['prompt'],
            ];
        }

        return $templates;
    }

    /**
     * @return list<array{id: string, name: string, email: string, kind: string}>
     */
    private function people(Team $team): array
    {
        $people = [];
        $seen = [];
        $contacts = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('name')
            ->limit(300)
            ->get(['id', 'name', 'surname', 'email']);
        foreach ($contacts as $contact)
        {
            $email = strtolower(trim((string) $contact->email));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || isset($seen[$email]))
            {
                continue;
            }
            $seen[$email] = true;
            $people[] = $this->personFromContact($contact);
        }
        foreach (AssignableTeamUsers::forTeam($team) as $member)
        {
            $email = strtolower(trim((string) $member->email));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || isset($seen[$email]))
            {
                continue;
            }
            $seen[$email] = true;
            $people[] = [
                'id' => 'u:'.$member->id,
                'name' => $member->name,
                'email' => $email,
                'kind' => 'member',
            ];
        }

        return $people;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function polls(Team $team): array
    {
        return MeetingPoll::query()
            ->where('team_id', $team->id)
            ->with(['slots', 'guests.contact'])
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (MeetingPoll $poll): array => $this->pollPayload($poll))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function pollPayload(MeetingPoll $poll): array
    {
        return [
            'id' => (int) $poll->id,
            'title' => $poll->title,
            'template' => $poll->template,
            'status' => $poll->status,
            'slots' => $poll->slots->map(fn ($slot): array => [
                'id' => (int) $slot->id,
                'label' => $this->slotLabel($slot->starts_at, $slot->ends_at),
                'available' => $poll->guests->filter(
                    fn (MeetingPollGuest $guest): bool => in_array((int) $slot->id, array_map('intval', $guest->available_slot_ids ?? []), true),
                )->count(),
            ])->values()->all(),
            'guests' => $poll->guests->map(fn (MeetingPollGuest $guest): array => [
                'name' => trim($guest->contact->name.' '.$guest->contact->surname),
                'responded' => $guest->responded_at !== null,
            ])->values()->all(),
        ];
    }

    /**
     * @param  list<string>  $participantIds
     * @return list<Contact>
     */
    private function resolveParticipants(Team $team, User $user, array $participantIds): array
    {
        $contacts = [];
        $seen = [];
        foreach ($participantIds as $participantId)
        {
            $contact = $this->participant($team, $user, $participantId);
            $email = strtolower(trim((string) $contact->email));
            if ($email === '' || isset($seen[$email]))
            {
                continue;
            }
            $seen[$email] = true;
            $contacts[] = $contact;
        }

        return $contacts;
    }

    private function participant(Team $team, User $user, string $participantId): Contact
    {
        if (preg_match('/^c:([1-9][0-9]*)$/', $participantId, $match) === 1)
        {
            $contact = Contact::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->whereKey((int) $match[1])
                ->first();
            abort_unless($contact instanceof Contact && filled($contact->email), 422);

            return $contact;
        }

        if (preg_match('/^u:([1-9][0-9]*)$/', $participantId, $match) === 1)
        {
            $member = AssignableTeamUsers::forTeam($team)->firstWhere('id', (int) $match[1]);
            abort_unless($member instanceof User && filled($member->email), 422);
            $email = strtolower(trim((string) $member->email));
            $contact = Contact::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->whereRaw('lower(email) = ?', [$email])
                ->first();
            if ($contact instanceof Contact)
            {
                return $contact;
            }

            return Contact::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'name' => $member->name,
                'email' => $email,
                'language' => 'es',
                'country' => 724,
                'status_id' => (int) (ContactStatus::query()->where('name', 'Cliente')->value('id') ?? 5),
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
            ]);
        }

        abort(422);
    }

    private function notifyPoll(MeetingPoll $poll): void
    {
        $team = Team::query()->find($poll->team_id);
        if (! $team instanceof Team)
        {
            return;
        }
        $sender = $this->sender($team);
        $dates = $poll->slots->map(fn ($slot): string => $this->slotLabel($slot->starts_at, $slot->ends_at))->all();
        foreach ($poll->guests as $guest)
        {
            $guest->loadMissing('contact');
            $email = strtolower(trim((string) $guest->contact->email));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL))
            {
                continue;
            }
            $name = trim((string) $guest->contact->name.' '.(string) ($guest->contact->surname ?? ''));
            try
            {
                Mail::to($email, $name !== '' ? $name : null)->send(new MeetingPollMail(
                    guestName: $name,
                    title: $poll->title,
                    dates: $dates,
                    url: $this->availabilityUrl($guest),
                    fromAddress: $sender['from_address'],
                    fromName: $sender['from_name'],
                ));
            } catch (\Throwable $exception)
            {
                Log::warning('Meeting poll email failed', [
                    'poll_id' => $poll->id,
                    'email' => $email,
                    'error' => $exception::class,
                ]);
            }
        }
    }

    /**
     * @return array{0: MeetingPoll, 1: MeetingPollGuest}
     */
    private function guestPoll(string $invitation): array
    {
        try
        {
            $data = json_decode(Crypt::decryptString(strtr($invitation, '-_', '+/')), true);
        } catch (DecryptException)
        {
            abort(403);
        }
        abort_unless(($data['purpose'] ?? null) === 'meeting-poll-v1', 403);
        $poll = MeetingPoll::query()->with(['slots', 'guests.contact'])->find($data['poll'] ?? 0);
        abort_unless($poll instanceof MeetingPoll, 403);
        $guest = $poll->guests->firstWhere('id', (int) ($data['guest'] ?? 0));
        abort_unless($guest instanceof MeetingPollGuest, 403);
        $guest->loadMissing('contact');
        abort_unless(strtolower(trim((string) $guest->contact->email)) === ($data['email'] ?? null), 403);

        return [$poll, $guest];
    }

    /**
     * @param  array{monday: mixed, tuesday: mixed, wednesday: mixed, thursday: mixed, friday: mixed, saturday: mixed, sunday: mixed, slots: list<array{weekday: string, start_time: string, end_time: string}>}  $data
     * @return array{weekdays: array<string, bool>, absences: list<string>, slots: list<array{weekday: string, start_time: string, end_time: string}>}
     */
    public function saveHostAvailability(Team $team, User $user, array $data): array
    {
        $contact = $this->ensureHostContact($team, $user);
        $weekly = $contact->weeklyAvailability()->withoutGlobalScope('team')->first();
        if (! $weekly instanceof ContactWeeklyAvailability)
        {
            $weekly = $contact->weeklyAvailability()->create([
                'contact_id' => $contact->id,
                'team_id' => $team->id,
                'monday' => true,
                'tuesday' => true,
                'wednesday' => true,
                'thursday' => true,
                'friday' => true,
                'saturday' => false,
                'sunday' => false,
            ]);
        }

        $weekly->applyWeekly($data);

        return $this->hostAvailability($team, $user);
    }

    /**
     * @return array{weekdays: array<string, bool>, absences: list<string>, slots: list<array{weekday: string, start_time: string, end_time: string}>}
     */
    private function hostAvailability(Team $team, User $user): array
    {
        $contact = $this->hostContact($team, $user);
        $weekly = $contact?->weeklyAvailability;
        $days = ContactWeeklyAvailability::WEEKDAYS;
        $weekdays = [];
        foreach ($days as $day)
        {
            $weekdays[$day] = $weekly === null
                ? ! in_array($day, ['saturday', 'sunday'], true)
                : (bool) $weekly->{$day};
        }

        $absences = [];
        if ($contact instanceof Contact)
        {
            $absences = $contact->absences()
                ->withoutGlobalScope('team')
                ->where('absence_date', '>=', now()->toDateString())
                ->orderBy('absence_date')
                ->get()
                ->map(fn ($absence): string => $absence->absence_date->format('Y-m-d'))
                ->values()
                ->all();
        }

        $slots = [];
        if ($weekly instanceof ContactWeeklyAvailability)
        {
            $slots = $weekly->bands();
        } else
        {
            foreach ($days as $day)
            {
                if ($weekdays[$day])
                {
                    $slots[] = [
                        'weekday' => $day,
                        'start_time' => ContactWeeklyAvailability::DEFAULT_START,
                        'end_time' => ContactWeeklyAvailability::DEFAULT_END,
                    ];
                }
            }
        }

        return [
            'weekdays' => $weekdays,
            'absences' => $absences,
            'slots' => $slots,
        ];
    }

    private function assertHostAvailable(Team $team, User $user, Carbon $wallStart, Carbon $wallEnd): void
    {
        $availability = $this->hostAvailability($team, $user);
        $weekday = strtolower($wallStart->format('l'));
        $date = $wallStart->toDateString();
        if (! ($availability['weekdays'][$weekday] ?? false) || in_array($date, $availability['absences'], true))
        {
            throw ValidationException::withMessages(['start' => 'Ese día no está en tu disponibilidad.']);
        }

        $start = $wallStart->format('H:i');
        $end = $wallEnd->format('H:i');
        $covered = collect($availability['slots'])->contains(
            fn (array $slot): bool => $slot['weekday'] === $weekday && $start >= $slot['start_time'] && $end <= $slot['end_time'],
        );
        if (! $covered)
        {
            throw ValidationException::withMessages(['start' => 'Ese horario está fuera de tu disponibilidad.']);
        }
    }

    private function hostContact(Team $team, User $user): ?Contact
    {
        return Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('user_id', $user->id)
            ->with(['weeklyAvailability' => fn ($query) => $query->withoutGlobalScope('team')->with(['slots' => fn ($slots) => $slots->withoutGlobalScope('team')])])
            ->first();
    }

    private function ensureHostContact(Team $team, User $user): Contact
    {
        $contact = $this->hostContact($team, $user);
        if ($contact instanceof Contact)
        {
            return $contact;
        }

        $email = strtolower(trim((string) $user->email));
        if ($email !== '')
        {
            $existing = Contact::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->whereRaw('lower(email) = ?', [$email])
                ->first();
            if ($existing instanceof Contact && ($existing->user_id === null || (int) $existing->user_id === (int) $user->id))
            {
                $existing->forceFill(['user_id' => $user->id])->save();

                return $this->hostContact($team, $user) ?? $existing;
            }
        }

        $statusId = (int) (ContactStatus::query()->where('name', 'Cliente')->value('id') ?? 1);

        return Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'language' => 'es',
            'country' => 724,
            'status_id' => $statusId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
    }

    private function assertTemplate(string $template): void
    {
        abort_unless(array_key_exists($template, config('calendar.meeting_templates')), 422);
    }

    private function assertInvitationUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $fragment = (string) ($parts['fragment'] ?? '');
        $meetHost = strtolower((string) parse_url((string) config('calendar.meet_url'), PHP_URL_HOST));
        $allowed = in_array($host, array_filter([$meetHost, 'localhost', '127.0.0.1', 'play.growhit.net']), true);
        abort_unless($allowed && str_ends_with($path, '/reunion') && $fragment !== '' && $fragment !== 'new', 422);
    }

    /**
     * @return array{from_name: string, from_address: string}
     */
    private function sender(Team $team): array
    {
        $sender = $team->getCommunicationEmailSender();
        $address = $sender['from_address'] !== ''
            ? $sender['from_address']
            : trim((string) config('mail.from.address'));
        $name = $sender['from_name'] !== ''
            ? $sender['from_name']
            : trim((string) config('mail.from.name'));
        abort_unless($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL), 424);

        return [
            'from_name' => $name !== '' ? $name : $address,
            'from_address' => $address,
        ];
    }

    private function gameOrigin(): string
    {
        $meet = rtrim((string) config('calendar.meet_url'), '/');

        return preg_replace('#/meet$#', '', $meet) ?: $meet;
    }

    private function slotLabel(\DateTimeInterface $start, \DateTimeInterface $end): string
    {
        $timezone = CalendarEventDateTimeParser::wallClockTimezone();
        $from = \Illuminate\Support\Carbon::parse($start)->timezone($timezone)->locale('es');
        $to = \Illuminate\Support\Carbon::parse($end)->timezone($timezone)->locale('es');
        $label = ucfirst($from->isoFormat('dddd D [de] MMMM [de] YYYY, HH:mm'));
        if ($from->isSameDay($to))
        {
            return $label.' – '.$to->format('H:i');
        }

        return $label.' – '.ucfirst($to->isoFormat('dddd D [de] MMMM [de] YYYY, HH:mm'));
    }

    /**
     * @return array{id: string, name: string, email: string, kind: string}
     */
    private function personFromContact(Contact $contact): array
    {
        return [
            'id' => 'c:'.$contact->id,
            'name' => trim($contact->name.' '.$contact->surname),
            'email' => strtolower(trim((string) $contact->email)),
            'kind' => 'contact',
        ];
    }
}
