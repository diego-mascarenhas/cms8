<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ChecksTeamModule;
use App\Http\Controllers\Controller;
use App\Http\Requests\SuggestStrategyFieldRequest;
use App\Http\Requests\UpdateStrategyRequest;
use App\Models\Payment;
use App\Models\Team;
use App\Services\CmoBriefLauncher;
use App\Services\DashboardAnalyticsService;
use App\Services\Marketing\CmoBriefService;
use App\Services\StrategyFieldSuggestionService;
use App\Services\WeeklyWorkPlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StrategyController extends Controller
{
    use ChecksTeamModule;

    public function __construct(
        private readonly WeeklyWorkPlanService $plans,
        private readonly StrategyFieldSuggestionService $suggestions,
        private readonly CmoBriefService $cmoBriefs,
        private readonly CmoBriefLauncher $cmoBriefLauncher,
        private readonly DashboardAnalyticsService $analytics,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        return response()->json([
            'success' => true,
            'data' => $this->board($request, $team),
        ]);
    }

    public function level(Request $request, int $level): JsonResponse
    {
        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        if ($level < 1 || $level > 12)
        {
            return response()->json([
                'success' => false,
                'message' => __('Ese paso de estrategia no existe.'),
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->plans->strategyStep($team, $level),
            'can_edit' => $request->user()?->can('update', $team) === true,
        ]);
    }

    public function update(UpdateStrategyRequest $request): JsonResponse
    {
        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        if ($request->user()?->cannot('update', $team))
        {
            return response()->json([
                'success' => false,
                'message' => __('No podés editar la estrategia de este equipo.'),
            ], 403);
        }

        $this->plans->saveStrategyFields($team, $request->validated('strategy') ?? []);

        return response()->json([
            'success' => true,
            'data' => $this->board($request, $team->fresh()),
        ]);
    }

    public function advance(Request $request): JsonResponse
    {
        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        if ($request->user()?->cannot('update', $team))
        {
            return response()->json([
                'success' => false,
                'message' => __('No podés editar la estrategia de este equipo.'),
            ], 403);
        }

        $this->plans->advanceStrategyLevel($team);

        return response()->json([
            'success' => true,
            'data' => $this->board($request, $team->fresh()),
        ]);
    }

    public function cmoStatus(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $year = (int) $request->query('year', now()->year);
        $year = $year > 0 ? $year : (int) now()->year;
        $analysis = $this->cmoBriefs->storedAnalysis($team, $year);
        $ready = is_array($analysis) && CmoBriefService::hasStoredSections($analysis);

        return response()->json([
            'success' => true,
            'year' => $year,
            'run' => $this->cmoBriefs->runStatus($team, $year),
            'analysis' => $analysis,
            'mix' => $this->cmoBriefs->mixChart($team, $year),
            'canvas' => $ready ? $this->cmoBriefs->businessCanvas($team, $year) : null,
            'value' => $ready ? $this->cmoBriefs->valueCanvas($team, $year) : null,
            'empathy' => $ready ? $this->cmoBriefs->empathyCanvas($team, $year) : null,
            'analytics' => $this->analytics->forTeam($team),
        ]);
    }

    public function storeCmoBrief(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $year = (int) $request->input('year', now()->year);
        $year = $year > 0 ? $year : (int) now()->year;
        $started = $this->cmoBriefs->begin($team, $year);

        if ($started)
        {
            $this->cmoBriefLauncher->start($team->id, $year);
        }

        return response()->json([
            'success' => true,
            'started' => $started,
            'year' => $year,
            'run' => $this->cmoBriefs->runStatus($team, $year),
        ]);
    }

    public function suggest(SuggestStrategyFieldRequest $request): JsonResponse
    {
        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        if ($request->user()?->cannot('update', $team))
        {
            return response()->json([
                'success' => false,
                'message' => __('No podés editar la estrategia de este equipo.'),
            ], 403);
        }

        $suggestion = $this->suggestions->suggest(
            $team,
            (string) $request->validated('field'),
            (string) ($request->validated('draft') ?? ''),
            $request->validated('siblings') ?? [],
        );

        if ($suggestion === null)
        {
            return response()->json([
                'success' => false,
                'message' => __('app.strategy_field_suggestion_failed'),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'field' => $request->validated('field'),
            'suggestion' => $suggestion,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function board(Request $request, Team $team): array
    {
        $steps = [];
        $progress = $this->plans->strategyStepsProgress($team);

        foreach (config('strategy.steps', []) as $step)
        {
            $number = (int) ($step['number'] ?? 0);
            $steps[] = [
                'number' => $number,
                'title' => (string) ($step['title'] ?? ''),
                'tip' => (string) ($step['tip'] ?? ''),
                'points' => array_values(array_filter(array_map('strval', $step['points'] ?? []))),
                'group' => (string) ($step['group'] ?? ''),
                'filled' => (int) ($progress[$number]['filled'] ?? 0),
                'total' => (int) ($progress[$number]['total'] ?? 0),
                'complete' => (bool) ($progress[$number]['complete'] ?? false),
            ];
        }

        return [
            'current_level' => $this->plans->strategyLevel($team),
            'values' => $this->plans->strategyFieldValues($team),
            'steps' => $steps,
            'can_edit' => $request->user()?->can('update', $team) === true,
        ];
    }
}
