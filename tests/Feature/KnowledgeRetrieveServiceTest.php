<?php

namespace Tests\Feature;

use App\Enums\KnowledgeSourceType;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeSource;
use App\Models\Team;
use App\Models\User;
use App\Services\Knowledge\KnowledgeRetrieveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KnowledgeRetrieveServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_returns_the_closest_team_chunk_and_hides_other_teams(): void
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

        $otherTeam = Team::factory()->create();

        $this->storeChunk($team->id, 'Onboarding help for the billing page', [1.0, 0.0, 0.0, 0.0], 'Billing help');
        $this->storeChunk($otherTeam->id, 'Secret other team notes', [1.0, 0.0, 0.0, 0.0], 'Other team');
        $this->storeChunk($team->id, 'Unrelated cooking recipe', [0.0, 1.0, 0.0, 0.0], 'Recipe');

        Embeddings::fake([
            [[1.0, 0.0, 0.0, 0.0]],
        ]);

        $hits = app(KnowledgeRetrieveService::class)->search((int) $team->id, 'billing help', $user, 2);

        $this->assertNotEmpty($hits);
        $this->assertSame('Billing help', $hits[0]['title']);
        $this->assertStringContainsString('Onboarding help', $hits[0]['content']);
        $titles = array_column($hits, 'title');
        $this->assertNotContains('Other team', $titles);
    }

    public function test_search_returns_empty_when_rag_is_disabled(): void
    {
        config(['knowledge.rag_enabled' => false]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();

        $this->assertSame([], app(KnowledgeRetrieveService::class)->search((int) $team->id, 'anything', $user));
    }

    /**
     * @param  list<float>  $vector
     */
    private function storeChunk(?int $teamId, string $content, array $vector, string $title): void
    {
        $source = KnowledgeSource::factory()->create([
            'team_id' => $teamId,
            'source_type' => KnowledgeSourceType::CmsPost,
            'title' => $title,
            'permission' => 'team',
        ]);
        $document = KnowledgeDocument::factory()->create([
            'team_id' => $teamId,
            'knowledge_source_id' => $source->id,
            'title' => $title,
            'body' => $content,
        ]);
        KnowledgeChunk::factory()->create([
            'team_id' => $teamId,
            'knowledge_source_id' => $source->id,
            'knowledge_document_id' => $document->id,
            'content' => $content,
            'embedding' => json_encode($vector),
        ]);
    }
}
