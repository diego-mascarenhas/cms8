<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\GrowhitVisionAgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitVisionAgentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/growhit-game/agents/vision-turn';

    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';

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

    public function test_guests_cannot_talk_to_the_vision_agent(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();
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
    }

    public function test_scope_and_payload_are_checked_before_the_disabled_turn(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        $body = $this->audio();

        $this->postJson(self::URL, $body)->assertUnprocessable()->assertJsonValidationErrors(['teamId', 'userId']);
        $this->postJson(self::URL, ['teamId' => $scope['teamId'] + 1] + $scope + $body)->assertConflict();
        $this->postJson(self::URL, ['userId' => $user->id + 1] + $scope + $body)->assertConflict();
        $this->postJson(self::URL, $scope + ['confirmed' => false] + $body)->assertUnprocessable();
        $this->postJson(self::URL, $scope + ['audio' => 'not-base64'] + $body)->assertJsonValidationErrors('audio');
        $this->postJson(self::URL, $scope + ['image' => base64_encode('not-a-jpeg')] + $body)->assertJsonValidationErrors('image');
    }

    public function test_http_vision_turns_are_disabled(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);

        $this->postJson(self::URL, $scope + $this->audio())
            ->assertStatus(410)
            ->assertJsonPath('message', 'El modo visión ahora corre en la sala en vivo.')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->json('POST', self::URL, $scope + $this->audio() + ['image' => self::JPEG], [
            'Accept' => 'application/x-ndjson',
        ])->assertStatus(410);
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
        $this->assertSame('gemini-3.8-flash', $method->invoke($service));

        config(['ai.tasks.vision.model' => 'gpt-4o']);
        $this->assertSame('gpt-4o', $method->invoke($service));
    }

    public function test_the_env_example_documents_the_gemini_vision_key(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        $this->assertNotFalse($example);
        $this->assertMatchesRegularExpression('/^GEMINI_API_KEY=$/m', $example);
        $this->assertMatchesRegularExpression('/^DEEPSEEK_API_KEY=$/m', $example);
        $this->assertMatchesRegularExpression('/^GROWHIT_VISION_AGENT_KEY=$/m', $example);
        $this->assertSame('gemini', config('ai.providers.gemini.driver'));
        $this->assertSame('deepseek', config('ai.providers.deepseek.driver'));
    }
}
