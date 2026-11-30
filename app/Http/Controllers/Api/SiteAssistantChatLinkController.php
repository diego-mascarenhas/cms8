<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SiteAssistantChatLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SiteAssistantChatLinkController extends Controller
{
    public function store(Request $request, SiteAssistantChatLinkService $links): JsonResponse
    {
        $team = $request->user()?->currentTeam;
        if ($team === null)
        {
            return response()->json([
                'message' => 'No hay equipo actual.',
            ], 422);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'session_key' => ['required', 'string', 'max:191'],
            'name' => ['nullable', 'string', 'max:255'],
            'intent' => ['nullable', 'string', 'max:40'],
            'visitor_message' => ['nullable', 'string', 'max:2000'],
            'assistant_message' => ['nullable', 'string', 'max:2000'],
            'messages' => ['nullable', 'array', 'max:40'],
            'messages.*.role' => ['required', 'string', 'in:user,assistant'],
            'messages.*.body' => ['required', 'string', 'max:4000'],
            'app_url' => ['nullable', 'string', 'max:200'],
        ]);

        try
        {
            $links->send(
                $team,
                $validated['email'],
                $validated['session_key'],
                $validated['name'] ?? null,
                $validated['intent'] ?? null,
                $validated['visitor_message'] ?? null,
                $validated['assistant_message'] ?? null,
                $validated['messages'] ?? null,
                $validated['app_url'] ?? null,
            );
        } catch (\Throwable $exception)
        {
            report($exception);

            return response()->json([
                'message' => 'No se pudo enviar el enlace.',
            ], 503);
        }

        return response()->json([
            'sent' => true,
        ]);
    }

    public function consume(Request $request, SiteAssistantChatLinkService $links): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:80'],
        ]);

        $payload = $links->consume($validated['token']);
        if ($payload === null)
        {
            return response()->json([
                'message' => 'El enlace no es válido o expiró.',
            ], 422);
        }

        return response()->json($payload);
    }
}
