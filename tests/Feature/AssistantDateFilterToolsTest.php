<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\Module;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Service;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AssistantToolsService;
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

class AssistantDateFilterToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            TaskStatusSeeder::class,
            ProjectStatusSeeder::class,
        ]);

        Module::query()->firstOrCreate(
            ['key' => 'tickets'],
            [
                'name' => 'Tickets',
                'icon' => 'ticket',
                'description' => 'Support tickets',
                'is_core' => false,
                'status' => 1,
            ],
        );
    }

    public function test_search_contacts_filters_by_created_date(): void
    {
        $user = $this->createAdminWithTeam();
        $teamId = (int) $user->currentTeam->id;
        $yesterday = now()->subDay()->startOfDay();
        $today = now()->startOfDay();

        $old = Contact::factory()->create([
            'team_id' => $teamId,
            'creator_id' => $user->id,
            'name' => 'Old',
            'surname' => 'Contact',
            'created_at' => $yesterday,
            'updated_at' => $yesterday,
        ]);
        Contact::factory()->create([
            'team_id' => $teamId,
            'creator_id' => $user->id,
            'name' => 'New',
            'surname' => 'Contact',
            'created_at' => $today,
            'updated_at' => $today,
        ]);

        $out = $this->assistantTools($user)->execute('search_contacts', [
            'created_from' => $yesterday->toDateString(),
            'created_to' => $yesterday->toDateString(),
        ]);

        $this->assertStringContainsString('Old Contact', $out);
        $this->assertStringContainsString((string) $old->id, $out);
        $this->assertStringNotContainsString('New Contact', $out);
        $this->assertStringContainsString('created on '.$yesterday->toDateString(), $out);
    }

    public function test_search_clients_filters_by_created_date(): void
    {
        $user = $this->createAdminWithTeam();
        $teamId = (int) $user->currentTeam->id;
        $yesterday = now()->subDay()->toDateString();
        $today = now()->toDateString();

        $old = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'name' => 'Old Client SA',
            'code' => 'OLD1',
            'type_id' => 1,
            'status_id' => 2,
        ]);
        $old->forceFill([
            'created_at' => $yesterday.' 10:00:00',
            'updated_at' => $yesterday.' 10:00:00',
        ])->saveQuietly();

        $new = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'name' => 'New Client SA',
            'code' => 'NEW1',
            'type_id' => 1,
            'status_id' => 2,
        ]);
        $new->forceFill([
            'created_at' => $today.' 10:00:00',
            'updated_at' => $today.' 10:00:00',
        ])->saveQuietly();

        $out = $this->assistantTools($user)->execute('search_clients', [
            'created_from' => $yesterday,
            'created_to' => $yesterday,
        ]);

        $this->assertStringContainsString('Old Client SA', $out);
        $this->assertStringContainsString((string) $old->id, $out);
        $this->assertStringNotContainsString('New Client SA', $out);
    }

    public function test_list_services_filters_by_created_date(): void
    {
        $user = $this->createAdminWithTeam();
        $teamId = (int) $user->currentTeam->id;
        $yesterday = now()->subDay()->toDateString();
        $today = now()->toDateString();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'name' => 'Service Client',
            'code' => 'SVC1',
            'type_id' => 1,
            'status_id' => 2,
        ]);

        $old = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $client->id,
            'description' => 'Hosting ayer',
            'operation' => 'sell',
            'status' => 4,
            'price' => 10,
        ]);
        $old->forceFill([
            'created_at' => $yesterday.' 12:00:00',
            'updated_at' => $yesterday.' 12:00:00',
        ])->saveQuietly();

        $new = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $client->id,
            'description' => 'Hosting hoy',
            'operation' => 'sell',
            'status' => 4,
            'price' => 20,
        ]);
        $new->forceFill([
            'created_at' => $today.' 12:00:00',
            'updated_at' => $today.' 12:00:00',
        ])->saveQuietly();

        $out = $this->assistantTools($user)->execute('list_services', [
            'created_from' => $yesterday,
            'created_to' => $yesterday,
        ]);

        $this->assertStringContainsString('Hosting ayer', $out);
        $this->assertStringContainsString((string) $old->id, $out);
        $this->assertStringNotContainsString('Hosting hoy', $out);
    }

    public function test_list_tickets_and_search_tasks_filter_by_created_date(): void
    {
        $user = $this->createAdminWithTeam();
        $team = $user->currentTeam;
        $team->enableModule('tickets');
        $teamId = (int) $team->id;
        $yesterday = now()->subDay();
        $today = now();

        $ticketYesterday = Ticket::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'user_id' => $user->id,
            'subject' => 'Ticket ayer',
            'description' => 'Ayer',
            'status' => 'open',
            'priority' => 'medium',
        ]);
        $ticketYesterday->forceFill([
            'created_at' => $yesterday,
            'updated_at' => $yesterday,
        ])->saveQuietly();

        $ticketToday = Ticket::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'user_id' => $user->id,
            'subject' => 'Ticket hoy',
            'description' => 'Hoy',
            'status' => 'open',
            'priority' => 'medium',
        ]);
        $ticketToday->forceFill([
            'created_at' => $today,
            'updated_at' => $today,
        ])->saveQuietly();

        $toDo = TaskStatus::query()->where('name', 'TO_DO')->firstOrFail();
        $taskYesterday = Task::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'title' => 'Task ayer',
            'description' => '',
            'responsible_id' => $user->id,
            'status_id' => $toDo->id,
            'start_date' => $yesterday->toDateString(),
            'due_date' => $yesterday->copy()->addDay()->toDateString(),
            'order' => 0,
        ]);
        $taskYesterday->forceFill([
            'created_at' => $yesterday,
            'updated_at' => $yesterday,
        ])->saveQuietly();

        $taskToday = Task::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'title' => 'Task hoy',
            'description' => '',
            'responsible_id' => $user->id,
            'status_id' => $toDo->id,
            'start_date' => $today->toDateString(),
            'due_date' => $today->copy()->addDay()->toDateString(),
            'order' => 0,
        ]);
        $taskToday->forceFill([
            'created_at' => $today,
            'updated_at' => $today,
        ])->saveQuietly();

        $tools = $this->assistantTools($user);

        $tickets = $tools->execute('list_tickets', [
            'created_from' => $yesterday->toDateString(),
            'created_to' => $yesterday->toDateString(),
        ]);
        $this->assertStringContainsString('Ticket ayer', $tickets);
        $this->assertStringNotContainsString('Ticket hoy', $tickets);

        $tasks = $tools->execute('search_tasks', [
            'created_from' => $yesterday->toDateString(),
            'created_to' => $yesterday->toDateString(),
        ]);
        $this->assertStringContainsString('Task ayer', $tasks);
        $this->assertStringNotContainsString('Task hoy', $tasks);
    }

    public function test_list_projects_filters_by_created_date(): void
    {
        $user = $this->createAdminWithTeam();
        $teamId = (int) $user->currentTeam->id;
        $yesterday = now()->subDay();
        $today = now();
        $status = ProjectStatus::query()->firstOrFail();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'name' => 'Project Client',
            'code' => 'PRJ1',
            'type_id' => 1,
            'status_id' => 2,
        ]);

        $projectYesterday = Project::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'enterprise_id' => $client->id,
            'name' => 'Proyecto ayer',
            'responsible_id' => $user->id,
            'status_id' => $status->id,
            'date_start' => $yesterday->toDateString(),
            'date_end' => $yesterday->copy()->addMonth()->toDateString(),
        ]);
        $projectYesterday->forceFill([
            'created_at' => $yesterday,
            'updated_at' => $yesterday,
        ])->saveQuietly();

        $projectToday = Project::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'enterprise_id' => $client->id,
            'name' => 'Proyecto hoy',
            'responsible_id' => $user->id,
            'status_id' => $status->id,
            'date_start' => $today->toDateString(),
            'date_end' => $today->copy()->addMonth()->toDateString(),
        ]);
        $projectToday->forceFill([
            'created_at' => $today,
            'updated_at' => $today,
        ])->saveQuietly();

        $out = $this->assistantTools($user)->execute('list_projects', [
            'created_from' => $yesterday->toDateString(),
            'created_to' => $yesterday->toDateString(),
            'include_closed' => true,
        ]);

        $this->assertStringContainsString('Proyecto ayer', $out);
        $this->assertStringNotContainsString('Proyecto hoy', $out);
    }

    public function test_date_filter_schema_properties_are_registered(): void
    {
        $defs = collect(app(AssistantToolsService::class)->getDefinitions())->keyBy('name');

        foreach ([
            'search_contacts',
            'search_clients',
            'list_pipeline_contacts',
            'search_tasks',
            'list_projects',
            'list_tickets',
            'search_tickets',
            'list_services',
        ] as $tool)
        {
            $this->assertArrayHasKey($tool, $defs->all());
            $props = $defs[$tool]['input_schema']['properties'];
            $this->assertArrayHasKey('created_from', $props, $tool);
            $this->assertArrayHasKey('created_to', $props, $tool);
        }
    }

    private function assistantTools(User $user): AssistantToolsService
    {
        $this->actingAs($user);
        $service = app(AssistantToolsService::class);
        $service->clearRequestContext();
        $service->setRequestContext($user->id, $user->currentTeam->id, null);

        return $service;
    }

    private function createAdminWithTeam(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();

        return $user->refresh();
    }
}
