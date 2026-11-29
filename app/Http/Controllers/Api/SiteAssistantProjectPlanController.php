<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SiteAssistantProjectPlanService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class SiteAssistantProjectPlanController extends Controller
{
    public function index(Request $request, SiteAssistantProjectPlanService $plans): JsonResponse
    {
        $team = $request->user()?->currentTeam;
        if ($team === null)
        {
            return response()->json(['message' => 'No hay equipo actual.'], 422);
        }

        $email = strtolower(trim((string) $request->query('email', '')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false)
        {
            return response()->json(['message' => 'El email no es válido.'], 422);
        }

        return response()->json([
            'projects' => $plans->listForEmail($team, $email),
        ]);
    }

    public function store(Request $request, SiteAssistantProjectPlanService $plans): JsonResponse
    {
        $team = $request->user()?->currentTeam;
        $actor = $request->user();
        if ($team === null || $actor === null)
        {
            return response()->json(['message' => 'No hay equipo actual.'], 422);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'project_id' => ['required', 'integer'],
            'note' => ['required', 'string', 'max:2000'],
            'task_id' => ['nullable', 'integer'],
        ]);

        try
        {
            $noted = $plans->note(
                $team,
                $actor,
                $validated['email'],
                (int) $validated['project_id'],
                $validated['note'],
                isset($validated['task_id']) ? (int) $validated['task_id'] : null,
            );
        } catch (QueryException $exception)
        {
            throw $exception;
        } catch (RuntimeException $exception)
        {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($noted);
    }

    public function launch(Request $request, SiteAssistantProjectPlanService $plans): JsonResponse
    {
        $team = $request->user()?->currentTeam;
        $actor = $request->user();
        if ($team === null || $actor === null)
        {
            return response()->json(['message' => 'No hay equipo actual.'], 422);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'project_id' => ['required', 'integer'],
        ]);

        try
        {
            $launched = $plans->launch(
                $team,
                $actor,
                $validated['email'],
                (int) $validated['project_id'],
            );
        } catch (QueryException $exception)
        {
            throw $exception;
        } catch (RuntimeException $exception)
        {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($launched);
    }
}
