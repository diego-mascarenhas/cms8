<?php

namespace App\Http\Controllers;

use App\DataTables\OperationsActivityDataTable;
use App\Services\OperationsActivityFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class OperationsActivityController extends Controller
{
    public function __invoke(OperationsActivityDataTable $dataTable, OperationsActivityFeed $feed): View|JsonResponse
    {
        $user = auth()->user();
        $team = $user?->currentTeam;
        abort_unless($team !== null, 403);
        abort_if($user->actsAsClientOnTeam($team), 403);

        $data = [];
        if (! request()->ajax())
        {
            $rows = $feed->forTeam($team);
            $data = [
                'channels' => $rows->pluck('channel')->filter()->unique()->sort()->values(),
                'funnels' => $rows->pluck('funnel')->filter()->unique()->sort()->values(),
            ];
        }

        return $dataTable->render('operations.activity', $data);
    }
}
