<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitPresenceRequest;
use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\User;
use App\Support\AssignableTeamUsers;
use App\Support\CalendarEventDateTimeParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class GrowhitPresenceController extends Controller
{
    public function __invoke(GrowhitPresenceRequest $request): JsonResponse
    {
        $user = $request->user();
        $team = $user->currentTeam;
        $reportOnly = $request->isMethod('PATCH') && ! $user->canManageTeam($team);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);
        if (! $reportOnly)
        {
            EnsureGrowhitWorkspace::activeTeam($user);
            $this->authorize('viewAny', CalendarEvent::class);
        }

        $staff = AssignableTeamUsers::forTeam($team)->keyBy('id');
        $keys = $staff->map(fn (User $member): string => "growhit:presence:{$team->id}:{$member->id}");
        if ($request->isMethod('PATCH'))
        {
            abort_unless($staff->has($user->id), 403);
            $presence = $request->validated('presence');
            if ($presence === 'unknown')
            {
                Cache::forget($keys[$user->id]);
            } else
            {
                Cache::put($keys[$user->id], $presence, 90);
            }
            if ($reportOnly)
            {
                return response()->json(['presence' => $presence])->header('Cache-Control', 'private, no-store');
            }
        }

        $reported = Cache::many($keys->values()->all());
        $zone = CalendarEventDateTimeParser::wallClockTimezone();
        $today = now($zone);
        $weekday = strtolower($today->format('l'));
        $contacts = Contact::query()->where('team_id', $team->id)->whereIn('user_id', $staff->keys())
            ->with(['weeklyAvailability', 'absences' => fn ($query) => $query->whereDate('absence_date', $today->toDateString())])
            ->get(['id', 'user_id'])->groupBy('user_id');
        $people = $staff->map(function (User $member) use ($contacts, $weekday, $reported, $keys): array
        {
            $away = $contacts->get($member->id, collect())->contains(
                fn (Contact $contact): bool => $contact->absences->isNotEmpty() || $contact->weeklyAvailability?->{$weekday} === false,
            );

            return ['id' => $member->id, 'presence' => $reported[$keys[$member->id]] ?? ($away ? 'away' : 'unknown')];
        });

        $byEmail = $staff->filter(fn (User $member): bool => filled($member->email))
            ->keyBy(fn (User $member): string => mb_strtolower(trim($member->email)));
        $meetings = CalendarEvent::query()->where('team_id', $team->id)
            ->where('all_day', false)->where('end', '>', $today->copy()->utc())
            ->where('start', '<', $today->copy()->addDay()->startOfDay()->utc())
            ->whereColumn('start', '<', 'end')
            ->with(['guests' => fn ($query) => $query->where('contacts.team_id', $team->id)
                ->select(['contacts.id', 'user_id', 'name', 'surname', 'email'])])
            ->orderBy('start')->orderBy('id')->get(['id', 'title', 'start', 'end'])
            ->filter(fn (CalendarEvent $event): bool => $event->guests->isNotEmpty())
            ->map(function (CalendarEvent $event) use ($staff, $byEmail): array
            {
                $members = [];
                $guests = [];
                foreach ($event->guests as $guest)
                {
                    $member = $guest->user_id
                        ? $staff->get($guest->user_id)
                        : $byEmail->get(mb_strtolower(trim((string) $guest->email)));
                    if ($member)
                    {
                        $members[$member->id] = $member->id;
                    } else
                    {
                        $guests[] = trim($guest->name.' '.$guest->surname) ?: 'Invitado';
                    }
                }

                return [
                    'title' => $event->title, 'start' => $event->start->getTimestamp() * 1000,
                    'end' => $event->end->getTimestamp() * 1000, 'members' => array_values($members), 'guests' => $guests,
                ];
            })->values();

        return response()->json([
            'now' => $today->getTimestamp() * 1000, 'zone' => $zone, 'people' => $people->values(), 'meetings' => $meetings,
        ])->header('Cache-Control', 'private, no-store');
    }
}
