<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionStateRequest;
use App\Services\GrowhitVisionAssistantService;
use Illuminate\Http\JsonResponse;

class GrowhitVisionStateController extends Controller
{
    public function __invoke(
        GrowhitVisionStateRequest $request,
        GrowhitVisionAssistantService $assistant,
    ): JsonResponse {
        $assistant->assertAgent($request->header('X-Growhit-Vision-Agent'));

        return response()->json(
            $assistant->rememberState(
                $request->string('sessionId')->toString(),
                $request->string('sentiment')->toString(),
                $request->string('intent')->toString(),
                $request->validated('notes'),
            ),
        )->header('Cache-Control', 'private, no-store');
    }
}
