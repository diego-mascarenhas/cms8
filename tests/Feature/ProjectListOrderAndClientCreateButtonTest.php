<?php

namespace Tests\Feature;

use App\DataTables\ProjectDataTable;
use App\Models\Enterprise;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\User;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProjectListOrderAndClientCreateButtonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            ProjectStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_project_list_defaults_to_newest_first(): void
    {
        $dataTable = app(ProjectDataTable::class);
        $order = $dataTable->html()->getOptions()['order'] ?? null;

        $this->assertSame([[0, 'desc']], $order);
    }

    public function test_client_show_has_create_project_button_and_lists_newest_projects_first(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Proyectos',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $olderProject = Project::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'name' => 'Proyecto Antiguo',
            'responsible_id' => $user->id,
            'status_id' => 1,
        ]);

        $newerProject = Project::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'name' => 'Proyecto Nuevo',
            'responsible_id' => $user->id,
            'status_id' => 1,
        ]);

        $this->assertGreaterThan($olderProject->id, $newerProject->id);

        $response = $this->actingAs($user)->get(route('client.show', $client->id));

        $response->assertOk();
        $response->assertSee(route('project.create').'?enterprise_id='.$client->id, false);
        $response->assertSee('Ingresar proyecto', false);
        $response->assertSee(
            'Creado el '.$client->created_at->format('d/m/Y H:i'),
            false,
        );
        $response->assertDontSee('Detailed client information', false);
        $response->assertDontSee(__('Create').' '.__('Project'), false);
        $response->assertSeeInOrder([
            'Proyecto Nuevo',
            'Proyecto Antiguo',
        ]);

        $html = $response->getContent();
        $projectsToggle = strpos($html, 'data-bs-target="#clientProjectsBlock"');
        $this->assertNotFalse($projectsToggle);
        $projectsSection = substr($html, max(0, $projectsToggle - 420), 900);
        $this->assertStringContainsString('<div class="card mb-4">', $projectsSection);
        $this->assertStringContainsString('card-header d-flex flex-nowrap justify-content-between align-items-center gap-2 py-3', $projectsSection);
        $this->assertStringContainsString('id="clientProjectsBlock"', $html);
        $this->assertStringContainsString('<div class="card-body border-top">', substr($html, $projectsToggle));
        $this->assertStringContainsString('<table class="table table-hover mb-0">', substr($html, $projectsToggle));
        $this->assertStringNotContainsString('<div class="mb-4">', $projectsSection);
    }

    public function test_client_project_rows_leave_missing_values_blank(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Sin Datos',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $project = Project::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'name' => 'Proyecto Sin Datos',
            'responsible_id' => $user->id,
            'status_id' => ProjectStatus::STATUS_FINISHED,
        ]);
        $project->forceFill([
            'date_start' => null,
            'date_end' => null,
            'created_at' => null,
            'updated_at' => null,
        ])->save();

        $html = $this->actingAs($user)
            ->get(route('client.show', $client->id))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/Proyecto Sin Datos<\/a>.*?<\/td>\s*<td class="text-muted small">\s*<\/td>\s*<td>[^<]*<\/td>\s*<td>\s*<\/td>/s',
            $html,
        );
    }

    public function test_project_create_preselects_enterprise_from_query_string(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Prefill',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $response = $this->actingAs($user)->get(route('project.create', [
            'enterprise_id' => $client->id,
        ]));

        $response->assertOk();
        $response->assertSee('option value="'.$client->id.'" selected', false);
        $response->assertSee('Cliente Prefill', false);
    }
}
