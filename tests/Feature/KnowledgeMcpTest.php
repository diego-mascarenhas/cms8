<?php

namespace Tests\Feature;

use App\Enums\KnowledgeSourceType;
use App\Mcp\Servers\KnowledgeServer;
use App\Mcp\Tools\KnowledgeListSourcesTool;
use App\Mcp\Tools\KnowledgeSearchTool;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KnowledgeMcpTest extends TestCase
{
    use RefreshDatabase;

    public function test_mcp_route_is_hidden_when_disabled(): void
    {
        config(['knowledge.mcp_enabled' => false]);

        $user = User::factory()->withPersonalTeam()->create();
        $token = $user->createToken('mcp')->plainTextToken;

        $this->withToken($token)->postJson('/mcp/cms8', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'ping',
        ])->assertNotFound();
    }

    public function test_mcp_route_requires_authentication_when_enabled(): void
    {
        config(['knowledge.mcp_enabled' => true]);

        $this->postJson('/mcp/cms8', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'ping',
        ])->assertUnauthorized();
    }

    public function test_authenticated_client_can_list_sources_and_search(): void
    {
        config([
            'knowledge.mcp_enabled' => true,
            'knowledge.rag_enabled' => true,
            'knowledge.embedding_dimensions' => 4,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $source = KnowledgeSource::factory()->create([
            'team_id' => $team->id,
            'source_type' => KnowledgeSourceType::CmsPost,
            'title' => 'Returns policy',
            'url' => '/returns',
            'permission' => 'team',
        ]);
        $document = KnowledgeDocument::factory()->create([
            'team_id' => $team->id,
            'knowledge_source_id' => $source->id,
            'title' => 'Returns policy',
            'body' => 'Customers can return items within 30 days.',
        ]);
        KnowledgeChunk::factory()->create([
            'team_id' => $team->id,
            'knowledge_source_id' => $source->id,
            'knowledge_document_id' => $document->id,
            'content' => 'Customers can return items within 30 days.',
            'embedding' => json_encode([0.2, 0.8, 0.0, 0.0]),
        ]);

        $this->actingAs($user);

        KnowledgeServer::tool(KnowledgeListSourcesTool::class)
            ->assertSee('Returns policy');

        Embeddings::fake([
            [[0.2, 0.8, 0.0, 0.0]],
        ]);

        KnowledgeServer::tool(KnowledgeSearchTool::class, ['query' => 'returns'])
            ->assertSee('return items within 30 days');
    }
}
