<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GrowhitVisionDemoAgentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/growhit-game/agents/vision-demo-turn';

    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';

    /** @return array{language: string, audio: string, confirmed: bool} */
    private function audio(int $bytes = 16000): array
    {
        return ['language' => 'es', 'audio' => base64_encode(str_repeat("\x01", $bytes)), 'confirmed' => true];
    }

    public function test_demo_turns_still_validate_the_payload(): void
    {
        $this->postJson(self::URL, ['confirmed' => false] + $this->audio())->assertUnprocessable();
        $this->postJson(self::URL, ['audio' => 'not-base64'] + $this->audio())->assertJsonValidationErrors('audio');
        $this->postJson(self::URL, ['image' => base64_encode('not-a-jpeg')] + $this->audio())->assertJsonValidationErrors('image');
    }

    public function test_http_demo_vision_turns_are_disabled(): void
    {
        $this->postJson(self::URL, $this->audio() + ['image' => self::JPEG])
            ->assertStatus(410)
            ->assertJsonPath('message', 'El modo visión ahora corre en la sala en vivo.')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/growhit-game/agents/vision-turn', $this->audio())->assertUnauthorized();

        $this->json('POST', self::URL, $this->audio() + ['image' => self::JPEG], [
            'Accept' => 'application/x-ndjson',
        ])->assertStatus(410);
    }
}
