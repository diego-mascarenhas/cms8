<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\Module;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\TaskStatus;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientTaskVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
            TaskStatusSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            ProjectStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);

        foreach (['tasks', 'projects'] as $key)
        {
            Module::query()->firstOrCreate(
                ['key' => $key],
                [
                    'name' => ucfirst($key),
                    'icon' => 'layout',
                    'description' => 'Test',
                    'is_core' => false,
                    'status' => 1,
                ],
            );
        }
    }

    public function test_client_cannot_open_the_task_board(): void
    {
        [$owner, $provider, $client, , $ownTask, $otherTask, $generalTask] = $this->clientTaskSetup();
        $unrelatedStaff = $this->staffWithoutClientTasks($provider, 'Staff Ajeno Kanban');

        $this->actingAs($client)
            ->get(route('task.index', [
                'view' => 'kanban',
                'responsible_id' => 'all',
            ]))
            ->assertDeniedForBrowser();

        $this->actingAs($client)
            ->get(route('kanban'))
            ->assertDeniedForBrowser();

        $this->actingAs($client)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee(__('View Kanban'), false)
            ->assertDontSee($ownTask->title, false);

        $this->actingAs($owner)
            ->get(route('task.index', [
                'view' => 'kanban',
                'responsible_id' => 'all',
            ]))
            ->assertOk()
            ->assertSee($generalTask->title, false)
            ->assertDontSee($ownTask->title, false)
            ->assertDontSee($otherTask->title, false)
            ->assertSee('Tablero general', false)
            ->assertSee($unrelatedStaff->name, false);
    }

    public function test_client_cannot_open_another_groups_task(): void
    {
        [, , $client, , $ownTask, $otherTask] = $this->clientTaskSetup();

        $this->actingAs($client)
            ->get(route('task.show', $ownTask->id))
            ->assertDeniedForBrowser();

        $this->actingAs($client)
            ->get(route('task.show', $otherTask->id))
            ->assertDeniedForBrowser();
    }

    public function test_client_cannot_create_a_task_on_the_general_board(): void
    {
        [, $provider, $client, , , , $generalTask] = $this->clientTaskSetup();
        $status = TaskStatus::query()->first();

        $this->actingAs($client)
            ->post(route('task.store'), [
                'title' => 'Tarea fuera de proyecto',
                'description' => '',
                'responsible_id' => $client->id,
                'start_date' => now()->toDateString(),
                'due_date' => now()->toDateString(),
                'status_id' => $status->id,
                'board_id' => $generalTask->board_id,
            ])
            ->assertDeniedForBrowser();

        $this->assertDatabaseMissing('tasks', [
            'team_id' => $provider->id,
            'title' => 'Tarea fuera de proyecto',
        ]);
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: User, 3: User, 4: Task, 5: Task, 6: Task}
     */
    private function clientTaskSetup(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $provider = $owner->currentTeam;
        $owner->assignRole('admin');
        $provider->enableModule('tasks');
        $provider->enableModule('projects');

        $client = $this->clientOnTeam($provider, $owner, 'Cliente Propio');
        $otherClient = $this->clientOnTeam($provider, $owner, 'Otro Grupo');

        $generalBoard = TaskBoard::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'name' => 'Tablero general',
            'is_default' => 1,
            'order' => 0,
        ]);

        $ownBoard = TaskBoard::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'name' => 'Proyecto propio',
            'is_default' => 0,
            'order' => 1,
        ]);

        $otherBoard = TaskBoard::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'name' => 'Proyecto ajeno',
            'is_default' => 0,
            'order' => 2,
        ]);

        $this->projectForClient($provider->id, $owner->id, $client, $ownBoard->id, 'Proyecto propio');
        $this->projectForClient($provider->id, $owner->id, $otherClient, $otherBoard->id, 'Proyecto ajeno');

        $status = TaskStatus::query()->first();

        $ownTask = $this->createTask($ownBoard, $status, $owner, 'Tarea del cliente propio');
        $otherTask = $this->createTask($otherBoard, $status, $owner, 'Tarea del otro grupo');
        $generalTask = $this->createTask($generalBoard, $status, $owner, 'Tarea interna del equipo');

        return [$owner->fresh(['currentTeam.modules', 'roles']), $provider->fresh('modules'), $client, $otherClient, $ownTask, $otherTask, $generalTask];
    }

    private function staffWithoutClientTasks($team, string $name): User
    {
        $staff = User::factory()->create([
            'name' => $name,
        ]);
        $staff->assignRole('collaborator');
        $team->users()->attach($staff, ['role' => 'collaborator']);

        return $staff;
    }

    private function clientOnTeam($team, User $owner, string $name): User
    {
        $client = User::factory()->withPersonalTeam()->create([
            'name' => $name,
        ]);
        $client->assignRole('admin');
        $client->teams()->attach($team->id, ['role' => 'client']);
        $client->forceFill(['current_team_id' => $team->id])->save();

        Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $client->id,
            'email' => $client->email,
            'name' => $name,
            'surname' => 'Cliente',
            'phone' => '34600000'.str_pad((string) $client->id, 3, '0', STR_PAD_LEFT),
            'creator_id' => $owner->id,
            'responsible_id' => $owner->id,
            'status_id' => 1,
            'country' => 724,
            'language' => 'es',
        ]);

        return $client->fresh(['currentTeam.modules', 'roles', 'teams']);
    }

    private function projectForClient(int $teamId, int $ownerId, User $client, int $boardId, string $name): Project
    {
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'name' => $name.' Empresa',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $contact = Contact::withoutGlobalScopes()
            ->where('user_id', $client->id)
            ->where('team_id', $teamId)
            ->firstOrFail();

        $enterprise->contacts()->attach($contact->id);

        return Project::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'enterprise_id' => $enterprise->id,
            'board_id' => $boardId,
            'name' => $name,
            'responsible_id' => $ownerId,
            'status_id' => 9,
        ]);
    }

    private function createTask(TaskBoard $board, TaskStatus $status, User $responsible, string $title): Task
    {
        return Task::withoutGlobalScopes()->create([
            'team_id' => $board->team_id,
            'board_id' => $board->id,
            'responsible_id' => $responsible->id,
            'status_id' => $status->id,
            'title' => $title,
            'description' => '',
            'start_date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'order' => 0,
        ]);
    }
}
