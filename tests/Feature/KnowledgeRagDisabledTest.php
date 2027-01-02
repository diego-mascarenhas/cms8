<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AssistantToolsService;
use App\Services\Knowledge\KnowledgeIngestService;
use App\Services\Knowledge\KnowledgeRetrieveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Embeddings;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KnowledgeRagDisabledTest extends TestCase
{
    use RefreshDatabase;

    public function test_flags_off_keep_assistant_and_mcp_unchanged(): void
    {
        config([
            'knowledge.rag_enabled' => false,
            'knowledge.mcp_enabled' => false,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $this->actingAs($user);

        $names = array_column(app(AssistantToolsService::class)->getDefinitions(), 'name');
        $this->assertNotContains('search_team_knowledge', $names);

        $this->assertSame([], app(KnowledgeRetrieveService::class)->search((int) $team->id, 'help', $user));
        $this->assertSame(0, app(KnowledgeIngestService::class)->indexTeam((int) $team->id));

        Embeddings::fake();
        Embeddings::assertNothingGenerated();

        Queue::fake();
        $this->artisan('knowledge:index', ['--sync' => true])->assertSuccessful();
        Queue::assertNothingPushed();

        $this->postJson('/mcp/cms8', [])->assertNotFound();
    }
}
