<?php

namespace Tests\Feature;

use App\Enums\KnowledgeSourceType;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeSource;
use App\Models\User;
use App\Services\AssistantToolsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SearchTeamKnowledgeToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_tool_is_registered_only_when_rag_is_enabled(): void
    {
        config(['knowledge.rag_enabled' => false]);
        $this->assertNotContains(
            'search_team_knowledge',
            array_column(app(AssistantToolsService::class)->getDefinitions(), 'name'),
        );

        config(['knowledge.rag_enabled' => true]);
        $this->assertContains(
            'search_team_knowledge',
            array_column(app(AssistantToolsService::class)->getDefinitions(), 'name'),
        );
    }

    public function test_execute_returns_matching_knowledge_for_the_team(): void
    {
        config([
            'knowledge.rag_enabled' => true,
            'knowledge.embedding_dimensions' => 4,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $this->actingAs($user);

        $source = KnowledgeSource::factory()->create([
            'team_id' => $team->id,
            'source_type' => KnowledgeSourceType::Help,
            'title' => 'Chat assistant help',
            'url' => '/help/chat-assistant',
            'permission' => 'team',
        ]);
        $document = KnowledgeDocument::factory()->create([
            'team_id' => $team->id,
            'knowledge_source_id' => $source->id,
            'title' => 'Chat assistant help',
            'body' => 'The assistant can search team knowledge.',
        ]);
        KnowledgeChunk::factory()->create([
            'team_id' => $team->id,
            'knowledge_source_id' => $source->id,
            'knowledge_document_id' => $document->id,
            'content' => 'The assistant can search team knowledge.',
            'embedding' => json_encode([0.0, 1.0, 0.0, 0.0]),
        ]);

        Embeddings::fake([
            [[0.0, 1.0, 0.0, 0.0]],
        ]);

        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $result = $tools->execute('search_team_knowledge', ['query' => 'team knowledge']);

        $this->assertStringContainsString('Chat assistant help', $result);
        $this->assertStringContainsString('search team knowledge', $result);
    }
}
