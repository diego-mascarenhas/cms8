<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionAgentRequest;
use Illuminate\Http\JsonResponse;

class GrowhitVisionAgentController extends Controller
{
    public function __invoke(GrowhitVisionAgentRequest $request): JsonResponse
    {
        return response()->json([
            'message' => 'El modo visión ahora corre en la sala en vivo.',
        ], 410)->header('Cache-Control', 'private, no-store');
    }
}
