<?php

namespace Tests\Feature;

use App\Mcp\Servers\KnowledgeServer;
use App\Models\User;
use App\Services\AssistantToolsService;
use App\Services\Knowledge\AssistantMcpToolFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantMcpCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_mcp_lists_the_assistant_catalog_and_knowledge_tools(): void
    {
        config([
            'knowledge.mcp_enabled' => true,
            'knowledge.rag_enabled' => true,
        ]);

        $user = $this->actingAdmin();
        $definitionNames = array_column(app(AssistantToolsService::class)->getDefinitions(), 'name');
        $factoryNames = array_map(
            fn ($tool) => $tool->name(),
            app(AssistantMcpToolFactory::class)->tools(),
        );

        $this->assertSame($definitionNames, $factoryNames);
        $this->assertContains('create_calendar_event', $factoryNames);
        $this->assertContains('send_contact_outreach', $factoryNames);
        $this->assertContains('search_team_knowledge', $factoryNames);
        $this->assertGreaterThan(50, count($factoryNames));

        KnowledgeServer::actingAs($user)
            ->tools()
            ->assertRegistered([
                \App\Mcp\Tools\KnowledgeSearchTool::class,
                \App\Mcp\Tools\KnowledgeListSourcesTool::class,
            ]);

        $listed = $this->listedToolNames($user);
        $this->assertContains('knowledge_search', $listed);
        $this->assertContains('get_my_profile', $listed);
        $this->assertContains('create_calendar_event', $listed);
        $this->assertContains('send_contact_outreach', $listed);
        $this->assertContains('list_invoices', $listed);
        $this->assertContains('search_team_knowledge', $listed);
        $this->assertGreaterThan(50, count($listed));
    }

    public function test_mcp_hides_search_team_knowledge_when_rag_is_disabled(): void
    {
        config([
            'knowledge.mcp_enabled' => true,
            'knowledge.rag_enabled' => false,
        ]);

        $listed = $this->listedToolNames($this->actingAdmin());

        $this->assertContains('get_my_profile', $listed);
        $this->assertNotContains('search_team_knowledge', $listed);
    }

    public function test_mcp_can_run_an_assistant_tool(): void
    {
        config(['knowledge.mcp_enabled' => true]);

        $user = $this->actingAdmin();
        $tool = collect(app(AssistantMcpToolFactory::class)->tools())
            ->first(fn ($mcpTool) => $mcpTool->name() === 'get_my_profile');

        $this->assertNotNull($tool);

        KnowledgeServer::actingAs($user)
            ->tool($tool)
            ->assertSee($user->email);
    }

    public function test_new_assistant_definitions_are_exposed_on_mcp(): void
    {
        config(['knowledge.mcp_enabled' => true]);

        $user = $this->actingAdmin();
        $factoryNames = array_map(
            fn ($tool) => $tool->name(),
            app(AssistantMcpToolFactory::class)->tools(),
        );
        $listed = $this->listedToolNames($user);

        foreach (['create_task', 'create_contact', 'check_calendar_availability'] as $name)
        {
            $this->assertContains($name, $factoryNames);
            $this->assertContains($name, $listed);
        }
    }

    /**
     * @return list<string>
     */
    private function listedToolNames(User $user): array
    {
        $response = KnowledgeServer::actingAs($user)->tools();
        $items = (new \ReflectionClass($response))->getProperty('items');
        $items->setAccessible(true);

        return array_values(array_filter(array_map(
            fn ($item) => is_array($item) ? (string) ($item['name'] ?? '') : '',
            $items->getValue($response),
        )));
    }

    private function actingAdmin(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $this->actingAs($user);

        return $user->fresh();
    }
}
