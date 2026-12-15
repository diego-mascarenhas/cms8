<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\AssignableTeamUsers;
use App\View\Components\TeamUsersSelect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssignableTeamUsersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'collaborator', 'editor', 'client'] as $role)
        {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_excludes_team_clients_even_when_they_have_spatie_admin(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $owner = User::factory()->withPersonalTeam()->create(['name' => 'Zoe Owner']);
        $team = $owner->ownedTeams()->firstOrFail();
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $owner->assignRole('admin');

        $staff = User::factory()->create(['name' => 'Staff Member']);
        $team->users()->attach($staff, ['role' => 'collaborator']);
        $staff->assignRole('collaborator');

        $foreignClient = User::factory()->create(['name' => 'AF Construcciones S.R.L.']);
        $team->users()->attach($foreignClient, ['role' => 'client']);
        $foreignClient->assignRole('admin');

        $assignable = AssignableTeamUsers::forTeam($team->fresh());

        $this->assertTrue($assignable->contains('id', $owner->id));
        $this->assertTrue($assignable->contains('id', $staff->id));
        $this->assertFalse($assignable->contains('id', $foreignClient->id));
        $this->assertSame($owner->id, $assignable->first()->id);
        $this->assertFalse(
            AssignableTeamUsers::optionsForTeam($team->fresh())->contains('AF Construcciones S.R.L.'),
        );
    }

    public function test_owner_counts_once_even_when_also_on_the_team_pivot(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $owner = User::factory()->withPersonalTeam()->create(['name' => 'CEO Alone']);
        $team = $owner->ownedTeams()->firstOrFail();
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $team->users()->attach($owner->id, ['role' => 'admin']);

        $assignable = AssignableTeamUsers::forTeam($team->fresh());

        $this->assertCount(1, $assignable);
        $this->assertSame($owner->id, $assignable->first()->id);
    }

    public function test_team_users_select_options_exclude_foreign_clients(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $owner = User::factory()->withPersonalTeam()->create(['name' => 'Diego Mascarenhas']);
        $team = $owner->ownedTeams()->firstOrFail();
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $owner->assignRole('admin');

        $foreignClient = User::factory()->create(['name' => 'Agrosem S.R.L.']);
        $team->users()->attach($foreignClient, ['role' => 'client']);
        $foreignClient->assignRole('admin');

        $this->actingAs($owner);

        foreach (['Asesor', 'Responsible', 'Colaborador'] as $label)
        {
            $component = new TeamUsersSelect(
                selected: $owner->id,
                label: $label,
                id: 'responsible_id',
            );

            $this->assertArrayHasKey($owner->id, $component->options->all());
            $this->assertArrayNotHasKey($foreignClient->id, $component->options->all());
            $this->assertFalse($component->options->contains('Agrosem S.R.L.'));
        }
    }

    public function test_role_filter_uses_membership_pivot_not_spatie(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->firstOrFail();
        $owner->forceFill(['current_team_id' => $team->id])->save();

        $clientWithAdminSpatie = User::factory()->create(['name' => 'Aguila Andina S.A.']);
        $team->users()->attach($clientWithAdminSpatie, ['role' => 'client']);
        $clientWithAdminSpatie->assignRole('admin');

        $realAdmin = User::factory()->create(['name' => 'Real Admin']);
        $team->users()->attach($realAdmin, ['role' => 'admin']);
        $realAdmin->assignRole('admin');

        $this->actingAs($owner);

        $component = new TeamUsersSelect(
            selected: null,
            label: 'Admin',
            id: 'admin_id',
            role: 'admin',
        );

        $this->assertArrayHasKey($realAdmin->id, $component->options->all());
        $this->assertArrayNotHasKey($clientWithAdminSpatie->id, $component->options->all());
    }

    public function test_playable_team_switches_collaborator_without_current_team(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->firstOrFail();
        $owner->forceFill(['current_team_id' => $team->id])->save();

        $collaborator = User::factory()->create(['current_team_id' => null]);
        $team->users()->attach($collaborator, ['role' => 'collaborator']);
        $collaborator->assignRole('collaborator');

        $this->assertNull($collaborator->fresh()->currentTeam);
        $this->assertTrue(AssignableTeamUsers::includes($collaborator, $team));

        $resolved = AssignableTeamUsers::playableTeamFor($collaborator->fresh());

        $this->assertNotNull($resolved);
        $this->assertSame($team->id, $resolved->id);
        $this->assertSame($team->id, $collaborator->fresh()->current_team_id);
    }

    public function test_playable_team_rejects_client_pivot_membership(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->firstOrFail();
        $owner->forceFill(['current_team_id' => $team->id])->save();

        $client = User::factory()->create(['current_team_id' => null]);
        $team->users()->attach($client, ['role' => 'client']);
        $client->assignRole('collaborator');

        $this->assertNull(AssignableTeamUsers::playableTeamFor($client->fresh()));
        $this->assertNull($client->fresh()->current_team_id);
    }
}
