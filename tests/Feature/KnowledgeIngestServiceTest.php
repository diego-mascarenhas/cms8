<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use App\Services\Knowledge\KnowledgeIngestService;
use App\Services\Knowledge\KnowledgeSourceCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KnowledgeIngestServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_ingest_indexes_published_cms_posts_for_the_team(): void
    {
        config([
            'knowledge.rag_enabled' => true,
            'knowledge.embedding_dimensions' => 4,
        ]);

        Embeddings::fake();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();

        Post::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'post_author' => $user->id,
            'post_title' => 'Shipping policy',
            'post_content' => '<p>We ship within three business days.</p>',
            'post_status' => Post::STATUS_PUBLISH,
            'post_type' => 'page',
            'post_name' => 'shipping-policy',
        ]);
        Post::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'post_author' => $user->id,
            'post_title' => 'Draft page',
            'post_content' => '<p>Not published</p>',
            'post_status' => Post::STATUS_DRAFT,
            'post_type' => 'page',
            'post_name' => 'draft-page',
        ]);

        $indexed = app(KnowledgeIngestService::class)->indexTeam((int) $team->id);

        $this->assertGreaterThan(0, $indexed);
        $this->assertDatabaseHas('knowledge_sources', [
            'team_id' => $team->id,
            'source_type' => 'cms_post',
            'title' => 'Shipping policy',
        ]);
        $this->assertDatabaseMissing('knowledge_sources', [
            'team_id' => $team->id,
            'title' => 'Draft page',
        ]);
        Embeddings::assertGenerated(fn (): bool => true);
    }

    public function test_ingest_does_nothing_when_rag_is_disabled(): void
    {
        config(['knowledge.rag_enabled' => false]);
        Embeddings::fake();

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();

        $this->assertSame(0, app(KnowledgeIngestService::class)->indexTeam((int) $team->id));
        $this->assertDatabaseCount('knowledge_sources', 0);
        Embeddings::assertNothingGenerated();
    }

    public function test_help_catalog_lists_in_app_documentation_pages(): void
    {
        $pages = app(KnowledgeSourceCatalog::class)->helpPages();

        $this->assertNotEmpty($pages);
        $this->assertSame('help.index', $pages[0]['key']);
    }

    public function test_help_documents_render_plain_text_from_help_views(): void
    {
        $documents = app(KnowledgeSourceCatalog::class)->helpDocuments();

        $this->assertCount(30, $documents);
        $this->assertSame('help', $documents[0]['source_type']);
        $this->assertSame('help.index', $documents[0]['source_key']);
        $this->assertNotSame('', $documents[0]['body']);
        $this->assertStringNotContainsString('<html', strtolower($documents[0]['body']));
    }
}
