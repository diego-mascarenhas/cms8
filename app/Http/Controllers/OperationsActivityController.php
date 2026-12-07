<?php

namespace App\Http\Controllers;

use App\Services\OperationsActivityFeed;
use Illuminate\View\View;

class OperationsActivityController extends Controller
{
    public function __invoke(OperationsActivityFeed $feed): View
    {
        $team = auth()->user()->currentTeam;
        abort_unless($team !== null, 403);

        return view('operations.activity', [
            'rows' => $feed->forTeam($team),
        ]);
    }
}
