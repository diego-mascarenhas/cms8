<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitMailerRequest;
use App\Services\GrowhitMailerService;
use Illuminate\Http\JsonResponse;

class GrowhitMailerController extends Controller
{
    public function __invoke(GrowhitMailerRequest $request, GrowhitMailerService $mailer): JsonResponse
    {
        $team = EnsureGrowhitWorkspace::activeTeam($request->user());
        $data = $request->validated('source') === 'import'
            ? $mailer->import($team, $request->validated('url'))
            : $mailer->prepare($team, $request->safe()->only([
                'goal_type', 'goal', 'cta', 'audience', 'offer', 'benefits', 'urgency', 'avoid', 'tone',
            ]));

        return response()->json($data, $request->validated('source') === 'import' ? 200 : 201);
    }
}
