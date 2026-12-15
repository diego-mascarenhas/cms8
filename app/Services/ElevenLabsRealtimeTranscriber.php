<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class ElevenLabsRealtimeTranscriber
{
    public function transcribe(#[\SensitiveParameter] string $audio): string
    {
        $key = trim((string) config('ai.providers.eleven.key'));
        if ($key === '')
        {
            throw new RuntimeException('Speech recognition unavailable.');
        }

        $token = Http::withHeaders(['xi-api-key' => $key])
            ->withoutRedirecting()->connectTimeout(2)->timeout(4)
            ->withQueryParameters(['max_session_duration_seconds' => 30])
            ->post('https://api.elevenlabs.io/v1/single-use-token/realtime_scribe')->throw()->json('token');
        if (! is_string($token) || $token === '')
        {
            throw new RuntimeException('Missing speech session.');
        }

        $result = Process::timeout(14)
            ->env(['ELEVENLABS_API_KEY' => false])
            ->input(json_encode(['token' => $token, 'audio' => $audio], JSON_THROW_ON_ERROR))
            ->run([config('ai.providers.eleven.node_binary'), base_path('scripts/scribe-realtime.mjs')]);

        $data = json_decode($result->output(), true);
        if (! $result->successful() || ! is_string($data['text'] ?? null))
        {
            throw new RuntimeException('No committed transcript.');
        }

        return trim($data['text']);
    }
}
