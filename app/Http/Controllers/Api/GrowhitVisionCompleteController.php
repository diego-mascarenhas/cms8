<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionCompleteRequest;
use App\Services\GrowhitVisionAssistantService;
use Illuminate\Http\JsonResponse;

class GrowhitVisionCompleteController extends Controller
{
    public function __invoke(
        GrowhitVisionCompleteRequest $request,
        GrowhitVisionAssistantService $assistant,
    ): JsonResponse {
        $assistant->assertAgent($request->header('X-Growhit-Vision-Agent'));

        return response()->json(
            $assistant->complete(
                $request->string('sessionId')->toString(),
                $request->validated('followUp'),
                $request->jpeg(),
            ),
        )->header('Cache-Control', 'private, no-store');
    }
}
