<?php

namespace App\Http\Controllers;

use App\DataTables\OperationsActivityDataTable;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class OperationsActivityController extends Controller
{
    public function __invoke(OperationsActivityDataTable $dataTable): View|JsonResponse
    {
        abort_unless(auth()->user()?->currentTeam !== null, 403);

        return $dataTable->render('operations.activity');
    }
}
