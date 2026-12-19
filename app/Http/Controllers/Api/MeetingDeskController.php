<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\MeetingAvailabilityRequest;
use App\Http\Requests\Api\MeetingDeskRequest;
use App\Services\MeetingDeskService;
use Illuminate\Http\JsonResponse;

class MeetingDeskController extends Controller
{
    public function __construct(private readonly MeetingDeskService $desk) {}

    public function show(MeetingDeskRequest $request): JsonResponse
    {
        $team = EnsureGrowhitWorkspace::playableTeam($request->user());

        return response()->json($this->desk->catalog($team, $request->user()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(MeetingDeskRequest $request): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::playableTeam($user);
        $action = $request->validated('action');

        $payload = match ($action)
        {
            'client' => $this->desk->storeClient(
                $team,
                $user,
                $request->validated('name'),
                $request->validated('email'),
                $request->validated('surname'),
                $request->validated('phone'),
            ),
            'schedule' => $this->desk->schedule(
                $team,
                $user,
                $request->validated('title'),
                $request->validated('template'),
                $request->validated('participants'),
                $request->validated('slots'),
            ),
            'invite' => $this->desk->invite(
                $team,
                $user,
                $request->validated('template'),
                $request->validated('participants'),
                $request->validated('invitation_url'),
            ),
            'book' => $this->desk->book(
                $team,
                $user,
                $request->validated('title'),
                $request->validated('template'),
                $request->validated('participants'),
                $request->validated('start'),
                $request->validated('end'),
            ),
            'confirm' => $this->desk->confirm(
                $team,
                $user,
                $request->integer('poll_id'),
                $request->integer('slot_id'),
            ),
            'hours' => $this->desk->saveHostAvailability($team, $user, $request->validated()),
        };

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }

    public function availability(MeetingAvailabilityRequest $request): JsonResponse
    {
        $invitation = $request->validated('invitation');
        $payload = $request->exists('slots')
            ? $this->desk->saveAvailability($invitation, $request->validated('slots') ?? [])
            : $this->desk->availability($invitation);

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
