<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionAgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Audio;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Prompts\AgentPrompt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitVisionAgentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/growhit-game/agents/vision-turn';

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

    private function manager(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return $user;
    }

    /** @return array{teamId: int, userId: int} */
    private function scope(User $user): array
    {
        return ['teamId' => $user->current_team_id, 'userId' => $user->id];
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

    public function test_guests_cannot_talk_to_the_vision_agent(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();
        AnonymousAgent::assertNeverPrompted();
        Http::assertNothingSent();
    }

    public function test_client_membership_cannot_talk_to_the_vision_agent(): void
    {
        $owner = $this->manager();
        $client = User::factory()->create(['current_team_id' => $owner->current_team_id]);
        $client->assignRole('admin');
        $owner->currentTeam->users()->attach($client->id, ['role' => 'client']);
        auth()->forgetGuards();
        $this->withToken($client->createToken('client')->plainTextToken);

        $this->postJson(self::URL, $this->scope($client) + $this->audio())->assertForbidden();
        AnonymousAgent::assertNeverPrompted();
        Http::assertNothingSent();
    }

    public function test_scope_wallet_and_payload_are_checked_before_providers(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        $body = $this->audio();
        app(AiWallet::class)->configure($user->current_team_id, 'prepaid', 0, $user->id, 'empty');

        $this->postJson(self::URL, $body)->assertUnprocessable()->assertJsonValidationErrors(['teamId', 'userId']);
        $this->postJson(self::URL, ['teamId' => $scope['teamId'] + 1] + $scope + $body)->assertConflict();
        $this->postJson(self::URL, ['userId' => $user->id + 1] + $scope + $body)->assertConflict();
        $this->postJson(self::URL, $scope + $body)->assertStatus(402);
        $this->postJson(self::URL, $scope + ['confirmed' => false] + $body)->assertUnprocessable();
        $this->postJson(self::URL, $scope + ['audio' => 'not-base64'] + $body)->assertJsonValidationErrors('audio');
        $this->postJson(self::URL, $scope + ['image' => base64_encode('not-a-jpeg')] + $body)->assertJsonValidationErrors('image');

        Http::assertNothingSent();
        Process::assertNothingRan();
        AnonymousAgent::assertNeverPrompted();
        Audio::assertNothingGenerated();
    }

    public function test_a_turn_without_a_camera_frame_answers_from_speech(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        app(AiWallet::class)->configure($scope['teamId'], 'prepaid', 500, $user->id, 'grant');
        $this->fakeSpeech('Hola, ¿me escuchás?');
        AnonymousAgent::fake(['Sí, te escucho. Encendé la cámara si querés que vea.']);

        $this->postJson(self::URL, $scope + $this->audio())
            ->assertOk()
            ->assertJsonPath('heard', 'Hola, ¿me escuchás?')
            ->assertJsonPath('text', 'Sí, te escucho. Encendé la cámara si querés que vea.')
            ->assertJsonPath('saw', false)
            ->assertJsonPath('audio_mime', 'audio/mpeg')
            ->assertHeader('Cache-Control', 'no-store, private');

        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Cámara: apagada')
            && str_contains($prompt->prompt, 'Es el primer turno.')
            && str_contains((string) $prompt->agent->instructions(), 'español rioplatense de Argentina')
            && $prompt->attachments->isEmpty());
        Audio::assertGenerated(fn ($prompt) => $prompt->text === 'Sí, te escucho. Encendé la cámara si querés que vea.'
            && str_contains((string) $prompt->instructions, 'español rioplatense de Argentina'));
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['node', base_path('scripts/scribe-realtime.mjs')]);
        $this->assertDatabaseHas('voice_recognition_usage_logs', [
            'team_id' => $scope['teamId'], 'user_id' => $scope['userId'], 'seconds' => 1, 'source' => 'growhit-vision',
        ]);
    }

    public function test_a_turn_with_a_jpeg_sends_the_frame_to_the_vision_agent(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        app(AiWallet::class)->configure($scope['teamId'], 'prepaid', 500, $user->id, 'grant');
        $this->fakeSpeech('¿Cuántos dedos ves?');
        AnonymousAgent::fake(['Veo tres dedos.']);

        $this->postJson(self::URL, $scope + $this->audio() + [
            'image' => self::JPEG,
            'history' => [['role' => 'user', 'text' => 'Hola'], ['role' => 'agent', 'text' => 'Decime.']],
        ])->assertOk()->assertJsonPath('saw', true)->assertJsonPath('text', 'Veo tres dedos.');

        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            $image = $prompt->attachments->first();

            $instructions = (string) $prompt->agent->instructions();

            return str_contains($prompt->prompt, 'Cámara: fotograma adjunto')
                && str_contains($prompt->prompt, 'Hay fotograma.')
                && str_contains($prompt->prompt, 'Usuario: Hola')
                && str_contains($instructions, 'cómo está')
                && str_contains($instructions, 'preocupada')
                && str_contains($instructions, 'arreglada')
                && str_contains($instructions, 'en la mano')
                && str_contains($instructions, 'ojos')
                && str_contains($instructions, 'pelo')
                && $prompt->attachments->count() === 1
                && $image instanceof Base64Image
                && $image->base64 === self::JPEG
                && $image->mimeType() === 'image/jpeg';
        });
    }

    public function test_a_visual_question_asks_the_agent_to_answer_from_the_frame(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        app(AiWallet::class)->configure($scope['teamId'], 'prepaid', 500, $user->id, 'grant');
        $this->fakeSpeech('¿Qué tengo en la mano?');
        AnonymousAgent::fake(['Tenés una taza en la mano.']);

        $this->postJson(self::URL, $scope + $this->audio() + ['image' => self::JPEG])
            ->assertOk()
            ->assertJsonPath('saw', true)
            ->assertJsonPath('text', 'Tenés una taza en la mano.');

        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            return str_contains($prompt->prompt, 'Cámara: fotograma adjunto')
                && str_contains($prompt->prompt, 'pregunta por algo visible')
                && str_contains($prompt->prompt, 'objeto en la mano')
                && str_contains($prompt->prompt, 'Usuario: ¿Qué tengo en la mano?');
        });
    }

    public function test_an_empty_transcript_does_not_prompt_the_agent(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        app(AiWallet::class)->configure($scope['teamId'], 'prepaid', 500, $user->id, 'grant');
        $this->fakeSpeech('   ');

        $this->postJson(self::URL, $scope + $this->audio())
            ->assertStatus(502)
            ->assertJsonPath('message', 'No se entendió la intervención. Probá de nuevo.');
        AnonymousAgent::assertNeverPrompted();
        Audio::assertNothingGenerated();
    }

    public function test_an_empty_vision_model_uses_a_camera_capable_default(): void
    {
        $service = app(GrowhitVisionAgentService::class);
        $method = new \ReflectionMethod($service, 'model');

        config(['ai.tasks.vision.provider' => 'openai', 'ai.tasks.vision.model' => null]);
        $this->assertSame('gpt-4o-mini', $method->invoke($service));

        config([
            'ai.providers.gemini.key' => 'test-gemini',
            'ai.tasks.vision.provider' => 'gemini',
            'ai.tasks.vision.model' => '',
        ]);
        $this->assertSame('gemini-2.0-flash', $method->invoke($service));

        config(['ai.tasks.vision.model' => 'gpt-4o']);
        $this->assertSame('gpt-4o', $method->invoke($service));
    }

    public function test_the_env_example_documents_the_gemini_vision_key(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        $this->assertNotFalse($example);
        $this->assertMatchesRegularExpression('/^GEMINI_API_KEY=$/m', $example);
        $this->assertMatchesRegularExpression('/^DEEPSEEK_API_KEY=$/m', $example);
        $this->assertSame('gemini', config('ai.providers.gemini.driver'));
        $this->assertSame('deepseek', config('ai.providers.deepseek.driver'));
    }
}
