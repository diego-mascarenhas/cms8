<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionDemoAgentRequest;
use Illuminate\Http\JsonResponse;

class GrowhitVisionDemoAgentController extends Controller
{
    public function __invoke(GrowhitVisionDemoAgentRequest $request): JsonResponse
    {
        return response()->json([
            'message' => 'El modo visión ahora corre en la sala en vivo.',
        ], 410)->header('Cache-Control', 'no-store, private');
    }
}
