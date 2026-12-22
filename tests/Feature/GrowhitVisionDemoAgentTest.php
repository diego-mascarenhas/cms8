<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Services\Billing\AiWallet;
use App\Support\DemoTeam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Audio;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\TestCase;

class GrowhitVisionDemoAgentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/growhit-game/agents/vision-demo-turn';

    private const TOKEN_URL = 'https://api.elevenlabs.io/v1/single-use-token/realtime_scribe?max_session_duration_seconds=30';

    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.stripe.growhit_credits.monthly_free' => 0,
            'ai.providers.eleven.key' => 'test-key',
            'ai.providers.eleven.node_binary' => 'node',
            'ai.tasks.vision.provider' => 'openai',
            'ai.tasks.vision.model' => null,
        ]);
        Http::preventStrayRequests();
        Process::fake();
        AnonymousAgent::fake();
        Audio::fake();
    }

    /** @return array{language: string, audio: string, confirmed: bool} */
    private function audio(int $bytes = 16000): array
    {
        return ['language' => 'es', 'audio' => base64_encode(str_repeat("\x01", $bytes)), 'confirmed' => true];
    }

    private function fakeSpeech(string $text = '¿Qué ves ahora?'): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['token' => 'single-use'])]);
        Process::fake(['*' => Process::result(output: json_encode(['text' => $text], JSON_THROW_ON_ERROR))]);
    }

    private function demoTeam(int $balance = 500): Team
    {
        $team = Team::factory()->create(['name' => 'Demo']);
        config(['registration.demo_team_ids' => [$team->id]]);
        app(AiWallet::class)->configure($team->id, 'prepaid', $balance, $team->user_id, $balance > 0 ? 'grant' : 'empty');

        return $team;
    }

    public function test_demo_turns_require_a_configured_demo_team_and_valid_payload(): void
    {
        $this->postJson(self::URL, $this->audio())->assertStatus(503);
        $team = $this->demoTeam(0);
        $this->postJson(self::URL, $this->audio())->assertStatus(402);
        app(AiWallet::class)->configure($team->id, 'prepaid', 500, $team->user_id, 'grant');
        $this->postJson(self::URL, ['confirmed' => false] + $this->audio())->assertUnprocessable();
        $this->postJson(self::URL, ['audio' => 'not-base64'] + $this->audio())->assertJsonValidationErrors('audio');
        $this->postJson(self::URL, ['image' => base64_encode('not-a-jpeg')] + $this->audio())->assertJsonValidationErrors('image');

        Http::assertNothingSent();
        Process::assertNothingRan();
        AnonymousAgent::assertNeverPrompted();
        Audio::assertNothingGenerated();
    }

    public function test_a_guest_can_talk_to_the_commercial_demo_agent(): void
    {
        $team = $this->demoTeam();
        $this->assertTrue(DemoTeam::current()?->is($team));
        $this->fakeSpeech('Hola, ¿qué es Growhit?');
        AnonymousAgent::fake(['Hola, te escucho. Creá tu cuenta y probá Growhit con tu equipo.']);

        $this->postJson(self::URL, $this->audio() + ['image' => self::JPEG])
            ->assertOk()
            ->assertJsonPath('heard', 'Hola, ¿qué es Growhit?')
            ->assertJsonPath('text', 'Hola, te escucho. Creá tu cuenta y probá Growhit con tu equipo.')
            ->assertJsonPath('saw', true)
            ->assertJsonPath('audio_mime', 'audio/mpeg')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/growhit-game/agents/vision-turn', $this->audio())->assertUnauthorized();

        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            $image = $prompt->attachments->first();
            $instructions = (string) $prompt->agent->instructions();

            return str_contains($prompt->prompt, 'Modo: Demo pública comercial')
                && str_contains($prompt->prompt, 'Es el primer turno.')
                && str_contains($prompt->prompt, 'Hay fotograma.')
                && str_contains($instructions, 'anfitrión comercial')
                && str_contains($instructions, 'inicie sesión o cree su cuenta')
                && str_contains($instructions, 'español rioplatense de Argentina')
                && str_contains($instructions, 'en la mano')
                && str_contains($instructions, 'ojos')
                && str_contains($instructions, 'pelo')
                && str_contains($instructions, 'nunca reemplaza esa respuesta')
                && $image instanceof Base64Image
                && $image->base64 === self::JPEG;
        });
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['node', base_path('scripts/scribe-realtime.mjs')]);
        $this->assertDatabaseHas('voice_recognition_usage_logs', [
            'team_id' => $team->id, 'user_id' => null, 'seconds' => 1, 'source' => 'growhit-vision-demo',
        ]);
    }

    public function test_the_demo_answers_eye_and_hair_color_from_the_camera_frame(): void
    {
        $this->demoTeam();
        $this->fakeSpeech('¿De qué color son mis ojos?');
        AnonymousAgent::fake(['Tus ojos se ven azules. Creá tu cuenta para usar Growhit con tu equipo.']);

        $this->postJson(self::URL, $this->audio() + ['image' => self::JPEG])
            ->assertOk()
            ->assertJsonPath('saw', true)
            ->assertJsonPath('heard', '¿De qué color son mis ojos?');

        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            $instructions = (string) $prompt->agent->instructions();

            return str_contains($prompt->prompt, 'pregunta por algo visible')
                && str_contains($prompt->prompt, 'color de ojos')
                && str_contains($prompt->prompt, 'Usuario: ¿De qué color son mis ojos?')
                && str_contains($instructions, 'pelo')
                && str_contains($instructions, 'nunca reemplaza esa respuesta');
        });
    }
}
