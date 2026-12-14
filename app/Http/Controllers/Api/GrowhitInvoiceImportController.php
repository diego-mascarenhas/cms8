<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitInvoiceImportRequest;
use App\Services\InvoiceImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GrowhitInvoiceImportController extends Controller
{
    public function __construct(private readonly InvoiceImportService $imports) {}

    public function store(GrowhitInvoiceImportRequest $request): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        $import = $this->imports->queue(
            $team,
            $user,
            $request->file('files', []),
            $request->filled('departmentId') ? $request->integer('departmentId') : null,
        );

        return response()->json($this->imports->status($team, $import->id), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        $importId = $request->filled('importId') ? $request->integer('importId') : null;

        return response()->json($this->imports->status($team, $importId))
            ->header('Cache-Control', 'private, no-store');
    }
}
