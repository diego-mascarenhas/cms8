<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionAgentSessionRequest;
use App\Services\GrowhitVisionAssistantService;
use Illuminate\Http\JsonResponse;

class GrowhitVisionContextController extends Controller
{
    public function __invoke(
        GrowhitVisionAgentSessionRequest $request,
        GrowhitVisionAssistantService $assistant,
    ): JsonResponse {
        $assistant->assertAgent($request->header('X-Growhit-Vision-Agent'));

        return response()->json(
            $assistant->context($request->string('sessionId')->toString()),
        )->header('Cache-Control', 'private, no-store');
    }
}
