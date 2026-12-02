<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentConversationContextService;
use App\Services\AssistantChatService;
use App\Services\ChatAssistantReplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Jetstream\Features;
use Tests\TestCase;

class UserAssistantApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_assistant_chat_returns_401_when_unauthenticated(): void
    {
        $response = $this->postJson('/api/assistant/chat', [
            'message' => 'Hello',
        ]);

        $response->assertStatus(401);
    }

    public function test_assistant_chat_returns_422_when_user_has_no_current_team(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->create([
            'current_team_id' => null,
        ]);
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/assistant/chat', [
                'message' => 'Hello',
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
        ]);
    }

    public function test_assistant_chat_uses_tool_assistant_when_authenticated_with_team(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $this->assertNotNull($team);
        $user->forceFill(['current_team_id' => $team->id])->save();

        $this->mock(ChatAssistantReplyService::class, function ($mock) use ($team, $user): void
        {
            $mock->shouldReceive('getReply')
                ->once()
                ->withArgs(function ($message, $history, $teamId, $withTools, $contextUserId, $phone, $forcedKey) use ($team, $user): bool
                {
                    return $message === 'Hello team'
                        && $teamId === (int) $team->id
                        && $withTools === true
                        && $contextUserId === (int) $user->id
                        && $phone === null
                        && $forcedKey === null;
                })
                ->andReturn([
                    'success' => true,
                    'text' => 'Mocked tool assistant reply',
                    'routed_to' => null,
                    'usage' => [],
                    'meta' => [],
                    'tool_calls' => [],
                    'tool_results' => [],
                    'assistant_flow_routing_key_specified' => false,
                    'assistant_flow_routing_key' => null,
                ]);
        });

        $this->mock(AgentConversationContextService::class, function ($mock) use ($user, $team): void
        {
            $mock->shouldReceive('getHistoryForPrompt')
                ->once()
                ->with($user->id, AgentConversationContextService::DEFAULT_HISTORY_LIMIT, (int) $team->id)
                ->andReturn([]);
            $mock->shouldReceive('persistMessages')
                ->once()
                ->andReturnNull();
            $mock->shouldReceive('getAssistantConversationForUser')->once()->andReturn(null);
        });

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/assistant/chat', [
                'message' => 'Hello team',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'response' => 'Mocked tool assistant reply',
        ]);
        $response->assertJsonStructure(['guide' => ['title', 'copy', 'items']]);
    }

    public function test_assistant_chat_passes_prompt_key_as_forced_flow(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $this->assertNotNull($team);
        $user->forceFill(['current_team_id' => $team->id])->save();

        $this->mock(ChatAssistantReplyService::class, function ($mock) use ($team, $user): void
        {
            $mock->shouldReceive('getReply')
                ->once()
                ->withArgs(function ($message, $history, $teamId, $withTools, $contextUserId, $phone, $forcedKey) use ($team, $user): bool
                {
                    return $message === 'Hello team'
                        && $teamId === (int) $team->id
                        && $withTools === true
                        && $contextUserId === (int) $user->id
                        && $forcedKey === 'chat:landing';
                })
                ->andReturn([
                    'success' => true,
                    'text' => 'Forced flow reply',
                    'routed_to' => 'Landing',
                    'usage' => [],
                    'meta' => [],
                    'tool_calls' => [],
                    'tool_results' => [],
                    'assistant_flow_routing_key_specified' => true,
                    'assistant_flow_routing_key' => 'chat:landing',
                ]);
        });

        $this->mock(AgentConversationContextService::class, function ($mock): void
        {
            $mock->shouldReceive('getHistoryForPrompt')->once()->andReturn([]);
            $mock->shouldReceive('persistMessages')->once()->andReturnNull();
            $mock->shouldReceive('getAssistantConversationForUser')->once()->andReturn(null);
        });

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/assistant/chat', [
                'message' => 'Hello team',
                'prompt_key' => 'chat:landing',
            ]);

        $response->assertStatus(200);
        $response->assertJsonPath('routed_to', 'Landing');
    }

    public function test_assistant_chat_blank_prompt_key_uses_default_tool_assistant(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $this->assertNotNull($team);
        $user->forceFill(['current_team_id' => $team->id])->save();

        $this->mock(ChatAssistantReplyService::class, function ($mock) use ($team, $user): void
        {
            $mock->shouldReceive('getReply')
                ->once()
                ->withArgs(function ($message, $history, $teamId, $withTools, $contextUserId, $phone, $forcedKey) use ($team, $user): bool
                {
                    return $message === 'Hello team'
                        && $teamId === (int) $team->id
                        && $withTools === true
                        && $contextUserId === (int) $user->id
                        && $forcedKey === null;
                })
                ->andReturn([
                    'success' => true,
                    'text' => 'Default router reply',
                    'routed_to' => null,
                    'usage' => [],
                    'meta' => [],
                    'tool_calls' => [],
                    'tool_results' => [],
                    'assistant_flow_routing_key_specified' => false,
                    'assistant_flow_routing_key' => null,
                ]);
        });

        $this->mock(AgentConversationContextService::class, function ($mock): void
        {
            $mock->shouldReceive('getHistoryForPrompt')->once()->andReturn([]);
            $mock->shouldReceive('persistMessages')->once()->andReturnNull();
            $mock->shouldReceive('getAssistantConversationForUser')->once()->andReturn(null);
        });

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/assistant/chat', [
                'message' => 'Hello team',
                'prompt_key' => "  \t  ",
            ]);

        $response->assertStatus(200);
        $response->assertJsonPath('response', 'Default router reply');
    }

    public function test_assistant_chat_accepts_image_upload_without_message(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $this->assertNotNull($team);
        $user->forceFill(['current_team_id' => $team->id])->save();

        $image = UploadedFile::fake()->image('receipt.jpg');

        $this->mock(AssistantChatService::class, function ($mock) use ($team, $image): void
        {
            $mock->shouldReceive('run')
                ->once()
                ->withArgs(function ($message, $teamId, $uploadedImage, $audio, $respondWithVoice, $promptKey) use ($team, $image): bool
                {
                    return $message === ''
                        && $teamId === (int) $team->id
                        && $uploadedImage instanceof UploadedFile
                        && $uploadedImage->getClientOriginalName() === $image->getClientOriginalName()
                        && $audio === null
                        && $respondWithVoice === false
                        && $promptKey === null;
                })
                ->andReturn([
                    'response' => 'Image received',
                    'routed_to' => 'Vision',
                    'usage' => [],
                    'tool_calls' => [],
                    'tool_results' => [],
                ]);
        });

        $this->mock(AgentConversationContextService::class, function ($mock): void
        {
            $mock->shouldReceive('persistMessages')
                ->once()
                ->withArgs(function (...$args): bool
                {
                    $attachments = $args[11] ?? null;

                    return is_array($attachments)
                        && count($attachments) === 1
                        && ($attachments[0]['name'] ?? null) === 'receipt.jpg'
                        && ! empty($attachments[0]['url']);
                })
                ->andReturnNull();
            $mock->shouldReceive('getAssistantConversationForUser')->once()->andReturn(null);
        });

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/assistant/chat', [
                'image' => $image,
            ], [
                'Accept' => 'application/json',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'response' => 'Image received',
            'routed_to' => 'Vision',
        ]);
        $response->assertJsonPath('attachments.0.name', 'receipt.jpg');
        $this->assertNotEmpty($response->json('attachments.0.url'));
    }

    public function test_assistant_chat_accepts_a_document_attachment(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $this->assertNotNull($team);
        $user->forceFill(['current_team_id' => $team->id])->save();

        $this->mock(ChatAssistantReplyService::class, function ($mock) use ($team, $user): void
        {
            $mock->shouldReceive('getReply')
                ->once()
                ->withArgs(function ($message, $history, $teamId, $withTools, $contextUserId) use ($team, $user): bool
                {
                    return str_contains((string) $message, 'factura.pdf')
                        && $teamId === (int) $team->id
                        && $withTools === true
                        && $contextUserId === (int) $user->id;
                })
                ->andReturn([
                    'success' => true,
                    'text' => 'Documento recibido',
                    'routed_to' => null,
                    'usage' => [],
                    'meta' => [],
                    'tool_calls' => [],
                    'tool_results' => [],
                    'assistant_flow_routing_key_specified' => false,
                    'assistant_flow_routing_key' => null,
                ]);
        });

        $this->mock(AgentConversationContextService::class, function ($mock): void
        {
            $mock->shouldReceive('getHistoryForPrompt')
                ->once()
                ->andReturn([]);
            $mock->shouldReceive('persistMessages')->once()->andReturnNull();
            $mock->shouldReceive('getAssistantConversationForUser')->once()->andReturn(null);
        });

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/assistant/chat', [
                'attachment' => UploadedFile::fake()->create('factura.pdf', 12, 'application/pdf'),
            ], [
                'Accept' => 'application/json',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'response' => 'Documento recibido',
        ]);
    }
}
