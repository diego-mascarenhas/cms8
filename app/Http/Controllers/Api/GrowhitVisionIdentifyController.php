<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionIdentifyRequest;
use App\Services\GrowhitVisionAssistantService;
use Illuminate\Http\JsonResponse;

class GrowhitVisionIdentifyController extends Controller
{
    public function __invoke(
        GrowhitVisionIdentifyRequest $request,
        GrowhitVisionAssistantService $assistant,
    ): JsonResponse {
        $assistant->assertAgent($request->header('X-Growhit-Vision-Agent'));

        return response()->json(
            $assistant->identify(
                $request->string('sessionId')->toString(),
                $request->validated('name'),
                $request->validated('email'),
                $request->validated('phone'),
                $request->jpeg(),
            ),
        )->header('Cache-Control', 'private, no-store');
    }
}
