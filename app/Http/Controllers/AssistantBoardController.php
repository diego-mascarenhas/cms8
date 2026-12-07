<?php

namespace App\Http\Controllers;

use App\Services\AssistantBoardService;
use App\Support\TeamModuleAccess;

class AssistantBoardController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next)
        {
            TeamModuleAccess::abortUnless('prompts');

            return $next($request);
        });
    }

    public function __invoke(AssistantBoardService $board)
    {
        $team = auth()->user()->currentTeam;

        return view('assistant.board', [
            'team' => $team,
            'board' => $board->forTeam($team),
        ]);
    }
}
