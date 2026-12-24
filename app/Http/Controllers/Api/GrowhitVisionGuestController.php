<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionGuestRequest;
use App\Services\GrowhitVisionAssistantService;
use Illuminate\Http\JsonResponse;

class GrowhitVisionGuestController extends Controller
{
    public function __invoke(
        GrowhitVisionGuestRequest $request,
        GrowhitVisionAssistantService $assistant,
    ): JsonResponse {
        $assistant->assertAgent($request->header('X-Growhit-Vision-Agent'));

        return response()->json(
            $assistant->registerGuest(
                $request->string('sessionId')->toString(),
                $request->string('name')->toString(),
                $request->string('surname')->toString(),
                $request->string('email')->toString(),
                $request->jpeg(),
            ),
        )->header('Cache-Control', 'private, no-store');
    }
}
