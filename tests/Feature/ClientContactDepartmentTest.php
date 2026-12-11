<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Enterprise;
use App\Models\EnterpriseDepartment;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientContactDepartmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            ContactStatusSeeder::class,
        ]);
    }

    public function test_admin_can_assign_and_clear_contact_department_from_client_show(): void
    {
        [$user, $client, $contact] = $this->createClientWithLinkedContact();

        $department = EnterpriseDepartment::query()->create([
            'name' => 'Comercial',
            'color' => '#696cff',
        ]);

        $this->actingAs($user)
            ->get(route('client.show', $client->id))
            ->assertOk()
            ->assertSee('modalContactDepartment', false)
            ->assertSee('client-contact-department-btn', false)
            ->assertSee('ti-building-community', false)
            ->assertSee('+54 9 11 3353 5974', false)
            ->assertDontSee('>5491133535974<', false);

        $blank = Contact::withoutGlobalScopes()->create([
            'team_id' => $client->team_id,
            'name' => 'Sin Datos',
            'surname' => '',
            'email' => null,
            'phone' => null,
            'status_id' => ContactStatus::query()->value('id') ?? 1,
            'creator_id' => $user->id,
            'country' => 724,
            'language' => 'es',
        ]);
        $blank->enterprises()->attach($client->id, ['department_id' => null]);

        $html = $this->actingAs($user)
            ->get(route('client.show', $client->id))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/Sin Datos\s*<\/td>\s*<td\s*>\s*<\/td>\s*<td\s*>\s*<\/td>\s*<td>\s*<span class="client-contact-department-label">\s*<\/span>/',
            $html,
        );

        $this->actingAs($user)
            ->postJson(route('client.contact-department', $client->id), [
                'contact_id' => $contact->id,
                'department_id' => $department->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('department_id', $department->id)
            ->assertJsonPath('department_name', 'Comercial');

        $this->assertDatabaseHas('contact_enterprise', [
            'contact_id' => $contact->id,
            'enterprise_id' => $client->id,
            'department_id' => $department->id,
        ]);

        $this->actingAs($user)
            ->postJson(route('client.contact-department', $client->id), [
                'contact_id' => $contact->id,
                'department_id' => null,
            ])
            ->assertOk()
            ->assertJsonPath('department_id', null)
            ->assertJsonPath('department_name', '');

        $this->assertDatabaseHas('contact_enterprise', [
            'contact_id' => $contact->id,
            'enterprise_id' => $client->id,
            'department_id' => null,
        ]);
    }

    public function test_cannot_update_department_for_unlinked_contact(): void
    {
        [$user, $client] = $this->createClientWithLinkedContact();
        $statusId = ContactStatus::query()->value('id') ?? 1;
        $other = Contact::withoutGlobalScopes()->create([
            'team_id' => $client->team_id,
            'name' => 'Otro',
            'status_id' => $statusId,
            'creator_id' => $user->id,
            'country' => 724,
            'language' => 'es',
        ]);

        $this->actingAs($user)
            ->postJson(route('client.contact-department', $client->id), [
                'contact_id' => $other->id,
                'department_id' => null,
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    /**
     * @return array{0: User, 1: Enterprise, 2: Contact}
     */
    private function createClientWithLinkedContact(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Área',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $statusId = ContactStatus::query()->value('id') ?? 1;
        $contact = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Germán',
            'surname' => 'Rodriguez',
            'email' => 'german@example.com',
            'phone' => '5491133535974',
            'status_id' => $statusId,
            'creator_id' => $user->id,
            'country' => 724,
            'language' => 'es',
        ]);
        $contact->enterprises()->attach($client->id, ['department_id' => null]);

        return [$user, $client, $contact];
    }
}
