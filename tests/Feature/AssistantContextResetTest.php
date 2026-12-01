<?php

namespace Tests\Feature;

use App\Livewire\AssistantChat;
use App\Models\AgentConversation;
use App\Models\AgentConversationMessage;
use App\Models\Team;
use App\Models\User;
use App\Services\AgentConversationContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AssistantContextResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_archives_active_thread_and_clears_display_and_prompt_history(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);

        $service->persistMessages($user->id, 'Hola', 'Respuesta uno', null, [], [], [], [], $teamId);
        $archivedConversation = AgentConversation::query()
            ->where('user_id', $user->id)
            ->where('team_id', $teamId)
            ->whereNull('archived_at')
            ->first();

        $this->assertNotNull($archivedConversation);
        $this->assertCount(2, $archivedConversation->messages);

        $response = $this->actingAs($user)->postJson(route('chat.assistant-reset-context'));

        $response->assertOk();
        $response->assertJson(['success' => true, 'messages' => []]);

        $archivedConversation->refresh();
        $this->assertNotNull($archivedConversation->archived_at);

        $this->assertSame([], $service->getMessagesForDisplay($user->id, 50, $teamId));
        $this->assertSame([], $service->getHistoryForPrompt($user->id, 20, $teamId));

        $this->assertDatabaseHas('agent_conversation_messages', [
            'conversation_id' => $archivedConversation->id,
            'role' => 'user',
            'content' => 'Hola',
        ]);

        $service->persistMessages($user->id, 'Nuevo inicio', 'Respuesta dos', null, [], [], [], [], $teamId);

        $activeConversation = $service->getAssistantConversationForUser($user->id, $teamId);
        $this->assertNotNull($activeConversation);
        $this->assertNotSame($archivedConversation->id, $activeConversation->id);
        $this->assertNull($activeConversation->archived_at);

        $history = $service->getHistoryForPrompt($user->id, 20, $teamId);
        $this->assertCount(2, $history);
        $this->assertSame('Nuevo inicio', $history[0]['body']);
    }

    public function test_assistant_history_endpoint_returns_only_active_thread(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);

        $service->persistMessages($user->id, 'Antes', 'Ok', null, [], [], [], [], $teamId);
        $service->startFreshAssistantContext($user->id, $teamId);

        $response = $this->actingAs($user)->getJson(route('chat.assistant-history'));

        $response->assertOk();
        $response->assertJson(['messages' => []]);
        $response->assertJsonStructure([
            'avatars' => ['user', 'assistant', 'contact', 'current_user'],
        ]);
    }

    public function test_assistant_history_includes_message_attachments(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);

        $service->persistMessages(
            $user->id,
            '📎 Documento adjunto: receipt.jpg',
            'Recibido',
            null,
            [],
            [],
            [],
            [],
            $teamId,
            false,
            null,
            [[
                'url' => '/storage/chat/attachments/receipt.jpg',
                'name' => 'receipt.jpg',
                'content_type' => 'image/jpeg',
                'size' => 1200,
            ]],
            [[
                'url' => 'https://cms8.test/storage/shop/products/filtro.jpg',
                'name' => 'Filtro de aire',
                'content_type' => 'image/jpeg',
                'size' => null,
            ]],
        );

        $response = $this->actingAs($user)->getJson(route('chat.assistant-history'));

        $response->assertOk();
        $response->assertJsonPath('messages.0.content', '📎 Documento adjunto: receipt.jpg');
        $response->assertJsonPath('messages.0.attachments.0.url', '/storage/chat/attachments/receipt.jpg');
        $response->assertJsonPath('messages.0.attachments.0.name', 'receipt.jpg');
        $response->assertJsonPath('messages.1.content', 'Recibido');
        $response->assertJsonPath('messages.1.attachments.0.name', 'Filtro de aire');
        $response->assertJsonPath('messages.1.attachments.0.url', 'https://cms8.test/storage/shop/products/filtro.jpg');
    }

    public function test_reset_requires_authentication(): void
    {
        $response = $this->postJson(route('chat.assistant-reset-context'));

        $response->assertUnauthorized();
    }

    public function test_offcanvas_reset_event_clears_livewire_messages(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);
        $service->persistMessages($user->id, 'Antes', 'Ok', null, [], [], [], [], $teamId);

        $this->actingAs($user);

        Livewire::test(AssistantChat::class, ['hideHeader' => true])
            ->assertCount('messages', 2)
            ->dispatch('assistant-reset-context')
            ->assertSet('messages', [])
            ->assertSet('conversationId', null);

        $this->assertSame([], $service->getMessagesForDisplay($user->id, 50, $teamId));
    }

    public function test_archived_conversation_messages_remain_in_database(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id]);
        $user = User::factory()->create();
        $teamId = (int) $team->id;

        $service = app(AgentConversationContextService::class);
        $service->persistMessages($user->id, 'Persistido', 'Guardado', null, [], [], [], [], $teamId);

        $messageCountBefore = AgentConversationMessage::query()->count();
        $service->startFreshAssistantContext($user->id, $teamId);

        $this->assertSame($messageCountBefore, AgentConversationMessage::query()->count());
        $this->assertGreaterThan(0, AgentConversation::query()->whereNotNull('archived_at')->count());
    }

    public function test_api_lists_and_activates_assistant_conversation_tabs(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);

        $service->persistMessages($user->id, 'Primera conversación', 'Ok uno', null, [], [], [], [], $teamId);
        $first = $service->getAssistantConversationForUser($user->id, $teamId);
        $this->assertNotNull($first);

        $service->startFreshAssistantContext($user->id, $teamId);
        $service->persistMessages($user->id, 'Segunda conversación', 'Ok dos', null, [], [], [], [], $teamId);
        $second = $service->getAssistantConversationForUser($user->id, $teamId);
        $this->assertNotNull($second);

        $token = $user->createToken('assistant-tabs')->plainTextToken;

        $list = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/assistant/conversations');

        $list->assertOk();
        $list->assertJsonPath('success', true);
        $this->assertCount(2, $list->json('conversations'));
        $this->assertTrue(collect($list->json('conversations'))->contains(
            fn (array $row): bool => $row['id'] === $second->id && $row['active'] === true,
        ));
        $this->assertTrue(collect($list->json('conversations'))->contains(
            fn (array $row): bool => $row['id'] === $first->id && $row['title'] === 'Primera conversación',
        ));

        $activate = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/assistant/conversations/activate', [
                'conversation_id' => $first->id,
            ]);

        $activate->assertOk();
        $activate->assertJsonPath('success', true);
        $activate->assertJsonPath('conversation.id', $first->id);
        $activate->assertJsonPath('messages.0.content', 'Primera conversación');

        $active = $service->getAssistantConversationForUser($user->id, $teamId);
        $this->assertNotNull($active);
        $this->assertSame($first->id, $active->id);
        $this->assertNull($active->archived_at);

        $second->refresh();
        $this->assertNotNull($second->archived_at);
    }

    public function test_activate_does_not_reorder_conversations_by_bumping_updated_at(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);

        $service->persistMessages($user->id, 'Primera', 'Ok', null, [], [], [], [], $teamId);
        $first = $service->getAssistantConversationForUser($user->id, $teamId);
        $this->assertNotNull($first);
        $firstUpdatedAt = $first->updated_at?->toIso8601String();

        $service->startFreshAssistantContext($user->id, $teamId);
        $service->persistMessages($user->id, 'Segunda', 'Ok', null, [], [], [], [], $teamId);

        $service->activateAssistantConversation($user->id, $first->id, $teamId);
        $first->refresh();

        $this->assertSame($firstUpdatedAt, $first->updated_at?->toIso8601String());
    }

    public function test_close_archives_conversation_and_guide_follows_active_flow(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);

        $service->persistMessages($user->id, 'Cerrar esto', 'Ok', null, [], [], [], [], $teamId);
        $conversation = $service->getAssistantConversationForUser($user->id, $teamId);
        $this->assertNotNull($conversation);
        $conversation->update(['assistant_tool_flow_routing_key' => 'chat:assistant_citas']);

        $token = $user->createToken('assistant-close')->plainTextToken;

        $before = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/assistant/history');
        $before->assertOk();
        $before->assertJsonPath('guide.flow_routing_key', 'chat:assistant_citas');

        $close = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/assistant/conversations/close', [
                'conversation_id' => $conversation->id,
            ]);

        $close->assertOk();
        $close->assertJsonPath('success', true);
        $close->assertJsonPath('closed_id', $conversation->id);
        $this->assertNull($close->json('conversation'));

        $conversation->refresh();
        $this->assertNotNull($conversation->archived_at);
    }

    public function test_fresh_context_reuses_empty_active_conversation_instead_of_stacking_chat_tabs(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);

        $first = $service->startFreshAssistantContext($user->id, $teamId);
        $second = $service->startFreshAssistantContext($user->id, $teamId);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, AgentConversation::query()->where('user_id', $user->id)->where('team_id', $teamId)->count());
        $this->assertSame('Nueva conversación', $second->title);
    }

    public function test_list_backfills_title_from_first_user_message_when_stored_as_chat(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $teamId = (int) $user->currentTeam->id;
        $service = app(AgentConversationContextService::class);

        $service->persistMessages($user->id, 'Quiero agendar una reunión', 'Ok', null, [], [], [], [], $teamId);
        $conversation = $service->getAssistantConversationForUser($user->id, $teamId);
        $this->assertNotNull($conversation);
        $conversation->update(['title' => 'Chat']);

        $listed = $service->listAssistantConversations($user->id, $teamId);
        $this->assertSame('Quiero agendar una reunión', $listed[0]['title']);
        $this->assertSame('Quiero agendar una reunión', $conversation->fresh()->title);
    }
}
