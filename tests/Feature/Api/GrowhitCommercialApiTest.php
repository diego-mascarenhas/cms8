<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\ContactWeeklyAvailability;
use App\Models\Enterprise;
use App\Models\List60;
use App\Models\List60Status;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\List60StatusesSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitCommercialApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);
        $this->seed([
            ProjectStatusSeeder::class,
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            ContactStatusSeeder::class,
            CountrySeeder::class,
            LanguageSeeder::class,
            List60StatusesSeeder::class,
        ]);
    }

    public function test_manager_can_open_and_save_a_project_budget(): void
    {
        [$user, $query] = $this->manager();
        $project = $this->projectFor($user, [
            'data' => [
                'budget_given' => 'Traducir el sitio corporativo al inglés.',
                'suggested_tasks' => [
                    ['title' => 'Traducción', 'unit_price' => 200, 'included' => true],
                ],
            ],
        ]);

        $this->getJson('/api/growhit-game/operations/projects/'.$project->id.$query)
            ->assertOk()
            ->assertJsonPath('data.id', $project->id)
            ->assertJsonPath('data.budget_given', 'Traducir el sitio corporativo al inglés.')
            ->assertJsonPath('data.suggested_tasks.0.title', 'Traducción');

        $this->putJson('/api/growhit-game/operations/projects/'.$project->id.$query, [
            'confirmed' => true,
            'data' => [
                'budget_given' => 'Traducir el sitio corporativo al inglés.',
                'suggested_tasks' => [
                    ['title' => 'Traducción revisada', 'unit_price' => 240, 'included' => true],
                ],
            ],
        ])->assertOk()->assertJsonPath('data.suggested_tasks.0.title', 'Traducción revisada');
    }

    public function test_manager_can_select_collaborators_with_availability(): void
    {
        [$user, $query] = $this->manager();
        $project = $this->projectFor($user);
        $available = $this->collaboratorFor($user, 'Ana Libre', [
            'monday' => true, 'tuesday' => true, 'wednesday' => true, 'thursday' => true, 'friday' => true,
            'saturday' => false, 'sunday' => false,
        ]);
        $busy = $this->collaboratorFor($user, 'Luis Ocupado', [
            'monday' => false, 'tuesday' => false, 'wednesday' => false, 'thursday' => false, 'friday' => false,
            'saturday' => false, 'sunday' => false,
        ]);

        $delivery = now()->addDays(10)->toDateString();
        $response = $this->getJson('/api/growhit-game/operations/projects/'.$project->id.'/collaborators'.$query.'&days=3&delivery_date='.$delivery)
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($available->id));
        $this->assertFalse($ids->contains($busy->id));

        $this->postJson('/api/growhit-game/operations/projects/'.$project->id.'/collaborators'.$query, [
            'confirmed' => true,
            'collaborator_ids' => [$available->id],
        ])->assertOk()->assertJsonPath('data.0.id', $available->id);

        $this->assertTrue($project->collaborators()->where('contact_id', $available->id)->exists());
    }

    public function test_manager_can_create_a_manual_order_and_preview_a_supplier_list(): void
    {
        [$user, $query] = $this->manager();

        $orderId = $this->postJson('/api/growhit-game/operations/orders'.$query, [
            'confirmed' => true,
        ])->assertCreated()->json('data.id');

        $this->putJson('/api/growhit-game/operations/orders/'.$orderId.$query, [
            'confirmed' => true,
            'items' => [
                ['name' => 'Resma A4', 'quantity' => 2, 'unit_price' => 1500],
            ],
        ])->assertOk()->assertJsonPath('data.items.0.name', 'Resma A4');

        $csv = UploadedFile::fake()->createWithContent('lista.csv', "code,name,cost\nA1,Resma A4,800\n");
        $this->post('/api/growhit-game/operations/supplier-price-lists/preview'.$query, [
            'confirmed' => true,
            'file' => $csv,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_staff_can_open_a_follow_up_from_the_list_of_60(): void
    {
        [$user, $query] = $this->manager();
        $enterprise = Enterprise::query()->create([
            'team_id' => $user->current_team_id,
            'name' => 'Studio',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $contact = Contact::factory()->create([
            'team_id' => $user->current_team_id,
            'name' => 'Ada',
            'surname' => 'Lovelace',
            'current_enterprise_id' => $enterprise->id,
        ]);
        $entry = List60::query()->create([
            'contact_id' => $contact->id,
            'type_id' => 1,
            'date_next' => today()->addWeek(),
            'notes' => 'Llamar para retomar la propuesta.',
            'responsible_id' => $user->id,
            'status_id' => List60Status::query()->where('name', 'Sin contactar')->firstOrFail()->id,
        ]);

        $this->getJson('/api/growhit-game/operations/opportunities/'.$entry->id.$query)
            ->assertOk()
            ->assertJsonPath('data.name', 'Ada Lovelace')
            ->assertJsonPath('data.status', 'Sin contactar')
            ->assertJsonPath('data.notes', 'Llamar para retomar la propuesta.')
            ->assertJsonPath('data.contact.enterprise.name', 'Studio');
    }

    public function test_employee_cannot_write_commercial_records(): void
    {
        [$user, $query] = $this->manager();
        $employee = User::factory()->create(['current_team_id' => $user->current_team_id]);
        $employee->assignRole('admin');
        $user->currentTeam->users()->attach($employee->id, ['role' => 'employee']);
        $this->withToken($employee->createToken('game-test')->plainTextToken);

        $this->postJson('/api/growhit-game/operations/orders'.$query, [
            'confirmed' => true,
        ])->assertForbidden();
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function manager(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return [$user, '?gameUser='.$user->id.'&gameTeam='.$user->current_team_id];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function projectFor(User $user, array $overrides = []): Project
    {
        $enterprise = Enterprise::query()->create([
            'team_id' => $user->current_team_id,
            'name' => 'Studio',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        return Project::factory()->create(array_merge([
            'team_id' => $user->current_team_id,
            'enterprise_id' => $enterprise->id,
            'responsible_id' => $user->id,
            'status_id' => 1,
        ], $overrides));
    }

    /**
     * @param  array<string, bool>  $weekdays
     */
    private function collaboratorFor(User $manager, string $name, array $weekdays): Contact
    {
        $collaborator = User::factory()->create(['current_team_id' => $manager->current_team_id]);
        $collaborator->assignRole('collaborator');
        $manager->currentTeam->users()->attach($collaborator->id, ['role' => 'collaborator']);
        $contact = Contact::factory()->create([
            'team_id' => $manager->current_team_id,
            'user_id' => $collaborator->id,
            'name' => $name,
            'surname' => '',
        ]);
        ContactWeeklyAvailability::query()->create(array_merge([
            'team_id' => $manager->current_team_id,
            'contact_id' => $contact->id,
        ], $weekdays));

        return $contact;
    }
}
