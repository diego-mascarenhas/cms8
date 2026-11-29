<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Enterprise;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\TaskCommunication;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SiteAssistantProjectPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            ProjectStatusSeeder::class,
            TaskStatusSeeder::class,
            ContactStatusSeeder::class,
        ]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_a_client_can_clarify_a_change_and_then_start_the_agent(): void
    {
        config(['services.cursor.api_key' => 'test-key']);
        Http::fake([
            'https://api.cursor.com/v1/agents' => Http::response([
                'agent' => [
                    'id' => 'bc-plan',
                    'url' => 'https://cursor.com/agents/bc-plan',
                ],
                'run' => ['id' => 'run-plan', 'status' => 'CREATING'],
            ]),
        ]);

        [$owner, $project] = $this->clientProject('ana@example.com', 'https://github.com/acme/web');
        Sanctum::actingAs($owner);

        $this->getJson(route('api.assistant.client-projects', ['email' => 'Ana@example.com']))
            ->assertOk()
            ->assertJsonPath('projects.0.id', $project->id)
            ->assertJsonPath('projects.0.name', 'Sitio')
            ->assertJsonPath('projects.0.has_repository', true)
            ->assertJsonMissing(['cursor_repository' => 'https://github.com/acme/web']);

        $noted = $this->postJson(route('api.assistant.client-projects.plan'), [
            'email' => 'ana@example.com',
            'project_id' => $project->id,
            'note' => 'El botón de compra tiene que ser azul.',
        ])->assertOk()
            ->assertJsonPath('has_repository', true)
            ->json();

        $this->postJson(route('api.assistant.client-projects.plan'), [
            'email' => 'ana@example.com',
            'project_id' => $project->id,
            'task_id' => $noted['task_id'],
            'note' => 'Solo en la ficha del producto.',
        ])->assertOk()
            ->assertJsonPath('task_id', $noted['task_id']);

        $this->assertSame(2, TaskCommunication::query()->where('task_id', $noted['task_id'])->count());

        $this->postJson(route('api.assistant.client-projects.agent'), [
            'email' => 'ana@example.com',
            'project_id' => $project->id,
        ])->assertOk()
            ->assertJsonPath('name', 'Sitio')
            ->assertJsonPath('branch', 'idoneo/sitio');

        Http::assertSent(function ($request): bool
        {
            $text = (string) data_get($request->data(), 'prompt.text');

            return $request->url() === 'https://api.cursor.com/v1/agents'
                && str_contains($text, 'El botón de compra tiene que ser azul.')
                && str_contains($text, 'idoneo/sitio')
                && data_get($request->data(), 'repos.0.url') === 'https://github.com/acme/web';
        });
    }

    public function test_another_email_cannot_open_the_project(): void
    {
        [$owner, $project] = $this->clientProject('ana@example.com', null);
        Sanctum::actingAs($owner);

        $this->postJson(route('api.assistant.client-projects.plan'), [
            'email' => 'otro@example.com',
            'project_id' => $project->id,
            'note' => 'Cambiá el título.',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'No encuentro ese proyecto en la cuenta.');

        $this->assertSame(0, Task::withoutGlobalScopes()->count());
    }

    public function test_the_agent_stays_off_without_a_repository(): void
    {
        [$owner, $project] = $this->clientProject('ana@example.com', null);
        Sanctum::actingAs($owner);

        $this->postJson(route('api.assistant.client-projects.plan'), [
            'email' => 'ana@example.com',
            'project_id' => $project->id,
            'note' => 'Cambiá el título.',
        ])->assertOk();

        $this->postJson(route('api.assistant.client-projects.agent'), [
            'email' => 'ana@example.com',
            'project_id' => $project->id,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Ese proyecto no tiene repositorio.');
    }

    /**
     * @return array{0: User, 1: Project}
     */
    private function clientProject(string $email, ?string $repository): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->first();
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $owner->assignRole('admin');

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Ana SA',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $contact = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'email' => $email,
            'status_id' => ContactStatus::query()->where('name', 'Cliente')->value('id'),
            'creator_id' => $owner->id,
            'responsible_id' => $owner->id,
        ]);
        $enterprise->contacts()->attach($contact->id);

        $board = TaskBoard::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Tablero',
            'description' => 'Test',
            'is_default' => false,
            'order' => 0,
        ]);
        $project = Project::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'board_id' => $board->id,
            'name' => 'Sitio',
            'responsible_id' => $owner->id,
            'status_id' => 1,
            'data' => $repository ? ['cursor_repository' => $repository] : [],
        ]);

        return [$owner->fresh(), $project];
    }
}
