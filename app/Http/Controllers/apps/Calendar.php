<?php

namespace App\Http\Controllers\apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\CalendarEventRequest;
use App\Http\Requests\CalendarMeetingObjectivesRequest;
use App\Jobs\PushCalendarEventToGoogleJob;
use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\Message;
use App\Services\Billing\AiWallet;
use App\Services\CalendarEventInvitationService;
use App\Services\CalendarMeetingObjectivesService;
use App\Services\MeetingCalendarSync;
use App\Services\PaidAds\PaidAdCampaignCalendarSyncer;
use App\Support\CalendarEventDateTimeParser;
use App\Support\MeetRoomLink;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

class Calendar extends Controller
{
    public function __construct(private CalendarEventInvitationService $invitations) {}

    public function index(Request $request)
    {
        $eventsUrl = route('app-calendar-events');
        $contacts = Contact::select('id', 'name', 'surname', 'email')
            ->orderBy('name')
            ->get();

        $initialView = $request->query('view');
        $allowedViews = ['dayGridMonth', 'timeGridWeek', 'timeGridDay', 'listMonth'];
        if (! in_array($initialView, $allowedViews, true))
        {
            $initialView = 'dayGridMonth';
        }

        $team = $request->user()->currentTeam;
        $managedMeetings = $team && CalendarEvent::supportsManagedMeetings($team);

        return view('content.apps.app-calendar', [
            'calendarEventsApiUrl' => $eventsUrl,
            'calendarContacts' => $contacts,
            'calendarInitialView' => $initialView,
            'managedMeetings' => $managedMeetings,
            'canGenerateObjectives' => $managedMeetings && CalendarMeetingObjectivesRequest::canGenerate($request->user()),
        ]);
    }

    public function draftRoom(Request $request): JsonResponse
    {
        $this->authorize('create', CalendarEvent::class);
        $user = $request->user();
        abort_unless($user->currentTeam && CalendarEvent::supportsManagedMeetings($user->currentTeam), 403);

        return response()->json(['url' => MeetRoomLink::draft($user)])->header('Cache-Control', 'private, no-store');
    }

    public function generateObjectives(
        CalendarMeetingObjectivesRequest $request,
        AiWallet $wallet,
        CalendarMeetingObjectivesService $service,
    ): JsonResponse {
        $teamId = $request->validated('team_id');
        try
        {
            $wallet->assertCanSpend($teamId);
        } catch (QueryException $exception)
        {
            report($exception);

            return response()->json(['message' => 'No se pudo verificar el saldo de IA. Avisá al administrador o escribí los objetivos manualmente.'], 503);
        }

        try
        {
            $objectives = $service->generate($teamId, $request->validated('notes'), $request->validated('template', 'general'));
        } catch (Throwable)
        {
            return response()->json(['message' => 'No se pudieron generar objetivos. Podés escribirlos manualmente.'], 502);
        }

        return response()->json(['objectives' => $objectives])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Return calendar events as JSON for FullCalendar (date range from query).
     */
    public function events(Request $request)
    {
        $this->authorize('viewAny', CalendarEvent::class);

        $start = $request->input('start');
        $end = $request->input('end');

        if (! $start || ! $end)
        {
            return response()->json([]);
        }

        $team = $request->user()?->currentTeam;

        if ($team)
        {
            app(MeetingCalendarSync::class)->syncTeam((int) $team->id);
        }
        if ($team && $team->hasModule('paid_ads'))
        {
            app(PaidAdCampaignCalendarSyncer::class)->syncForTeam($team);
        }

        $events = CalendarEvent::query()
            ->with('guests:id,name,surname,email')
            ->where('end', '>', $start)
            ->where('start', '<', $end)
            ->orderBy('start')
            ->get();

        $items = $events->map(function (CalendarEvent $event)
        {
            return $this->eventToFullCalendar($event);
        })->all();

        return response()->json(array_merge($items, $this->emailCampaignStarts($start, $end)));
    }

    /**
     * Store a new calendar event (from the calendar form).
     */
    public function store(CalendarEventRequest $request): JsonResponse
    {
        $team = $request->user()->currentTeam;
        $teamId = $team->id;
        $validated = $request->validated();
        $allDay = $request->boolean('all_day');
        $draftRoom = $request->draftRoom();
        $room = $draftRoom ?? ($request->canUseObjectives() ? (string) Str::uuid() : null);
        [$eventStart, $eventEnd] = $this->resolveEventDateRange($validated['start'], $validated['end'], $allDay);

        $event = CalendarEvent::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'title' => $validated['title'],
            'start' => $eventStart,
            'end' => $eventEnd,
            'all_day' => $allDay,
            'url' => $room ? MeetRoomLink::scheduled($room) : ($validated['url'] ?? ($allDay ? null : MeetRoomLink::forNewRoom($team))),
            'meeting_room' => $room,
            'meeting_objectives' => ($validated['meeting_objectives'] ?? []) ?: null,
            'label' => $validated['label'] ?? 'Business',
            'location' => $validated['location'] ?? null,
            'notes' => $validated['description'] ?? null,
        ]);

        if ($draftRoom)
        {
            MeetRoomLink::forgetDraft($draftRoom);
        }
        $this->syncEventGuests($event, $teamId, $validated['guests'] ?? []);

        PushCalendarEventToGoogleJob::dispatch($event->id, 'created');
        $this->invitations->notify($event->load('guests'), 'created');

        return response()->json($this->eventToFullCalendar($event->load('guests')), 201);
    }

    /**
     * Update an existing calendar event.
     */
    public function update(CalendarEventRequest $request, CalendarEvent $event): JsonResponse
    {
        $teamId = $request->user()->currentTeam->id;
        $validated = $request->validated();
        $allDay = $request->boolean('all_day', $event->all_day);
        $beforeUrl = $event->url;
        $url = $request->validated('url', $beforeUrl);
        $draftRoom = $request->draftRoom();
        if ($draftRoom)
        {
            $event->meeting_room = $draftRoom;
            $url = MeetRoomLink::scheduled($draftRoom);
        } elseif ($event->meeting_room && ($allDay || $url !== $beforeUrl))
        {
            $event->meeting_room = null;
            $event->meeting_objectives = null;
            if ($url === $beforeUrl)
            {
                $url = null;
            }
        } elseif (! $event->meeting_room && ! $allDay && blank($url))
        {
            $url = $beforeUrl;
        }
        if ($event->meeting_room && array_key_exists('meeting_objectives', $validated))
        {
            $event->meeting_objectives = $validated['meeting_objectives'] ?: null;
        }

        $beforeStart = $event->start->copy();
        $beforeEnd = $event->end->copy();
        $beforeGuestIds = $event->guests()->pluck('contacts.id')->map(fn ($id) => (int) $id)->all();

        $eventStart = $event->start;
        $eventEnd = $event->end;
        if (isset($validated['start'], $validated['end']))
        {
            [$eventStart, $eventEnd] = $this->resolveEventDateRange($validated['start'], $validated['end'], $allDay);
        }

        $event->fill([
            'title' => $validated['title'] ?? $event->title,
            'start' => $eventStart,
            'end' => $eventEnd,
            'all_day' => $allDay,
            'url' => $url,
            'label' => $validated['label'] ?? $event->label,
            'location' => array_key_exists('location', $validated) ? ($validated['location'] ?: null) : $event->location,
            'notes' => array_key_exists('description', $validated) ? ($validated['description'] ?: null) : $event->notes,
        ]);
        $event->save();
        if ($draftRoom)
        {
            MeetRoomLink::forgetDraft($draftRoom);
        }

        if (array_key_exists('guests', $validated))
        {
            $this->syncEventGuests($event, $teamId, $validated['guests'] ?? []);
        }

        PushCalendarEventToGoogleJob::dispatch($event->id, 'updated');

        $event->refresh()->load('guests');
        $scheduleChanged = ! $event->start->equalTo($beforeStart) || ! $event->end->equalTo($beforeEnd);
        if ($scheduleChanged || $event->url !== $beforeUrl)
        {
            $this->invitations->notify($event, 'updated');
        } else
        {
            $newGuestIds = array_values(array_diff(
                $event->guests->pluck('id')->map(fn ($id) => (int) $id)->all(),
                $beforeGuestIds,
            ));
            if ($newGuestIds !== [])
            {
                $this->invitations->notify($event, 'created', $newGuestIds);
            }
        }

        return response()->json($this->eventToFullCalendar($event));
    }

    /**
     * Delete a calendar event.
     */
    public function destroy(CalendarEvent $event)
    {
        $this->authorize('delete', $event);

        $teamId = auth()->user()?->currentTeam?->id;
        if (! $teamId || $event->team_id != $teamId)
        {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $eventId = $event->id;
        $event->delete();
        PushCalendarEventToGoogleJob::dispatch($eventId, 'deleted');

        return response()->json(['ok' => true], 200);
    }

    /**
     * All-day marks for email campaigns, on the day they were started.
     *
     * @return list<array<string, mixed>>
     */
    private function emailCampaignStarts(string $start, string $end): array
    {
        $rangeStart = CalendarEventDateTimeParser::parseForStorage($start);
        $rangeEnd = CalendarEventDateTimeParser::parseForStorage($end);

        return Message::query()
            ->where('type_id', 1)
            ->whereNotNull('started_at')
            ->where('started_at', '>=', $rangeStart)
            ->where('started_at', '<', $rangeEnd)
            ->orderBy('started_at')
            ->get(['id', 'name', 'started_at'])
            ->map(function (Message $message): array
            {
                $day = $message->started_at->copy()->timezone(CalendarEventDateTimeParser::wallClockTimezone())->startOfDay();

                return [
                    'id' => 'message-'.$message->id,
                    'title' => $message->name,
                    'start' => $day->toDateString(),
                    'end' => $day->copy()->addDay()->toDateString(),
                    'allDay' => true,
                    'editable' => false,
                    'url' => '',
                    'extendedProps' => [
                        'calendar' => 'Email Marketing',
                        'location' => '',
                        'description' => 'Campaña iniciada',
                        'guests' => [],
                        'readOnly' => true,
                    ],
                ];
            })
            ->all();
    }

    private function eventToFullCalendar(CalendarEvent $event): array
    {
        $guests = $event->relationLoaded('guests')
            ? $event->guests->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
            : $event->guests()->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return [
            'id' => $event->id,
            'title' => $event->title,
            'start' => $event->all_day ? $event->start->utc()->toDateString() : $event->start->toIso8601String(),
            'end' => $event->all_day ? $event->end->utc()->toDateString() : $event->end->toIso8601String(),
            'allDay' => (bool) $event->all_day,
            'url' => $event->url,
            'extendedProps' => [
                'calendar' => $event->label ?? 'Business',
                'location' => $event->location ?? '',
                'description' => $event->notes ?? '',
                'managedMeeting' => filled($event->meeting_room),
                'meetingObjectives' => $event->meeting_room ? ($event->meeting_objectives ?? []) : [],
                'guests' => $guests,
            ],
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveEventDateRange(string $startValue, string $endValue, bool $allDay): array
    {
        if ($allDay)
        {
            return $this->normalizeAllDayEventRange($startValue, $endValue);
        }

        $start = $this->parseEventDateTime($startValue);
        $end = $this->parseEventDateTime($endValue);

        if ($end->lte($start))
        {
            $end = $start->copy()->addHour();
        }

        return [$start, $end];
    }

    /**
     * FullCalendar all-day end dates are exclusive; form dates are inclusive.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function normalizeAllDayEventRange(string $startValue, string $endValue): array
    {
        $start = Carbon::parse($startValue)->startOfDay()->utc();
        $endInclusive = Carbon::parse($endValue)->startOfDay()->utc();

        if ($endInclusive->lt($start))
        {
            $endInclusive = $start->copy();
        }

        return [$start, $endInclusive->copy()->addDay()];
    }

    private function parseEventDateTime(string $value): Carbon
    {
        return CalendarEventDateTimeParser::parseForStorage($value);
    }

    private function syncEventGuests(CalendarEvent $event, int $teamId, array $contactIds): void
    {
        $contactIds = array_values(array_unique(array_map('intval', $contactIds)));
        $validIds = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('id', $contactIds)
            ->pluck('id')
            ->all();
        $event->guests()->sync($validIds);
    }
}
