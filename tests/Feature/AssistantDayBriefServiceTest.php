<?php

namespace Tests\Feature;

use App\Livewire\AssistantChat;
use App\Models\AgentConversationMessage;
use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\List60;
use App\Models\List60Status;
use App\Models\Module;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\User;
use App\Services\AssistantDayBriefService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\List60StatusesSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AssistantDayBriefServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(TaskStatusSeeder::class);
        $this->seed(ProjectStatusSeeder::class);
        $this->seed(List60StatusesSeeder::class);
        $this->seed(EnterpriseTypeSeeder::class);
        $this->seed(EnterpriseStatusSeeder::class);
        $this->seed(CountrySeeder::class);
        $this->seed(LanguageSeeder::class);
        $this->seed(ContactStatusSeeder::class);
    }

    public function test_sentence_keeps_only_the_three_most_urgent_items(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam;
        $this->enableModules($team, ['tasks', 'list60', 'projects']);
        $todo = TaskStatus::query()->where('name', 'TO_DO')->firstOrFail();

        $this->task($user, $team, $todo->id, now()->subDays(2)->toDateString(), 'Vencida A');
        $this->task($user, $team, $todo->id, now()->subDay()->toDateString(), 'Vencida B');
        $this->task($user, $team, $todo->id, now()->toDateString(), 'Para hoy');
        $this->task($user, $team, $todo->id, now()->addDays(4)->toDateString(), 'Más adelante');

        $this->listEntry($user, $team, 'Sin contactar', now()->addWeek()->toDateString(), 'Ana');
        $this->listEntry($user, $team, '1 Contacto', now()->subDay()->toDateString(), 'Luis');
        $this->listEntry($user, $team, 'Parado', now()->subDay()->toDateString(), 'Parado');
        $this->listEntry($user, $team, '1 Contacto', now()->addWeek()->toDateString(), 'Después');

        $other = User::factory()->create();
        $this->task($other, $team, $todo->id, now()->subDay()->toDateString(), 'De otro');

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme',
            'type_id' => 1,
            'status_id' => 2,
        ]);
        $this->project($user, $team, $enterprise->id, ProjectStatus::STATUS_BUDGET, 'Web');
        $this->project($user, $team, $enterprise->id, ProjectStatus::STATUS_TO_INVOICE, 'Hosting');

        $sentence = app(AssistantDayBriefService::class)->sentence($user, $team);

        $this->assertSame(
            'Hoy tenés 2 tareas vencidas, 2 contactos para conversar y 1 presupuesto por hacer.',
            $sentence,
        );
    }

    public function test_a_single_item_stays_one_short_sentence(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam;
        $this->enableModules($team, ['list60']);
        $this->listEntry($user, $team, 'Sin contactar', now()->addDay()->toDateString(), 'Ana');

        $this->assertSame(
            'Hoy tenés 1 contacto para conversar.',
            app(AssistantDayBriefService::class)->sentence($user, $team),
        );
    }

    public function test_deliver_posts_once_per_day_and_says_nothing_when_the_day_is_quiet(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam;
        $this->enableModules($team, ['tasks', 'projects']);
        $this->actingAs($user);

        $service = app(AssistantDayBriefService::class);
        $this->assertNull($service->deliver($user, $team));
        $this->assertSame(0, AgentConversationMessage::query()->count());

        $todo = TaskStatus::query()->where('name', 'TO_DO')->firstOrFail();
        $this->task($user, $team, $todo->id, now()->toDateString(), 'Llamar');

        $first = $service->deliver($user, $team);
        $this->assertSame('Hoy tenés 1 tarea para hoy.', $first);
        $this->assertNull($service->deliver($user, $team));
        $this->assertSame(1, AgentConversationMessage::query()
            ->get()
            ->filter(fn (AgentConversationMessage $message): bool => ($message->meta['kind'] ?? null) === AssistantDayBriefService::META_KIND)
            ->count());
    }

    public function test_already_delivered_matches_meta_on_text_column(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam;
        $this->enableModules($team, ['tasks']);
        $todo = TaskStatus::query()->where('name', 'TO_DO')->firstOrFail();
        $this->task($user, $team, $todo->id, now()->toDateString(), 'Llamar');

        $service = app(AssistantDayBriefService::class);
        $this->assertSame('Hoy tenés 1 tarea para hoy.', $service->deliver($user, $team));
        $this->assertNull($service->deliver($user, $team));
    }

    public function test_opening_the_assistant_shows_todays_line(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam;
        $this->enableModules($team, ['projects']);
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme',
            'type_id' => 1,
            'status_id' => 2,
        ]);
        $this->project($user, $team, $enterprise->id, ProjectStatus::STATUS_TO_INVOICE, 'Cierre');

        Livewire::actingAs($user)
            ->test(AssistantChat::class)
            ->assertSee('Hoy tenés 1 proyecto por facturar.');
    }

    /**
     * @param  list<string>  $keys
     */
    private function enableModules(Team $team, array $keys): void
    {
        foreach ($keys as $key)
        {
            Module::query()->firstOrCreate(
                ['key' => $key],
                [
                    'name' => $key,
                    'icon' => 'box',
                    'description' => $key,
                    'status' => 1,
                ],
            );
            $team->enableModule($key);
        }
    }

    private function task(User $user, Team $team, int $statusId, string $dueDate, string $title): void
    {
        Task::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'title' => $title,
            'description' => '',
            'responsible_id' => $user->id,
            'status_id' => $statusId,
            'start_date' => now()->subWeek()->toDateString(),
            'due_date' => $dueDate,
            'order' => 0,
        ]);
    }

    private function listEntry(User $user, Team $team, string $statusName, string $dateNext, string $name): void
    {
        $contact = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => $name,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'language' => 'es',
        ]);
        $status = List60Status::query()->where('name', $statusName)->firstOrFail();

        List60::query()->create([
            'contact_id' => $contact->id,
            'type_id' => 1,
            'date_next' => $dateNext,
            'responsible_id' => $user->id,
            'status_id' => $status->id,
        ]);
    }

    private function project(User $user, Team $team, int $enterpriseId, int $statusId, string $name): void
    {
        Project::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterpriseId,
            'name' => $name,
            'responsible_id' => $user->id,
            'status_id' => $statusId,
        ]);
    }
}
