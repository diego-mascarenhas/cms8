<?php

namespace Tests\Feature\Api;

use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitTeamMemberApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: User}
     */
    private function managerWithEditor(): array
    {
        foreach (['admin', 'editor', 'marketing', 'employee'] as $role)
        {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $owner = User::factory()->withPersonalTeam()->create(['name' => 'Dueña']);
        $owner->forceFill(['current_team_id' => $owner->ownedTeams()->firstOrFail()->id])->save();
        $owner->assignRole('admin');

        $editor = User::factory()->create(['name' => 'REVISION ALPHA S.A.S.']);
        $owner->currentTeam->users()->attach($editor, ['role' => 'editor']);
        $editor->forceFill(['current_team_id' => $owner->current_team_id])->save();
        $editor->assignRole('editor');

        $this->withToken($owner->createToken('game-test')->plainTextToken);

        return [$owner, $editor];
    }

    public function test_manager_can_change_a_member_role_and_see_it_on_the_snapshot(): void
    {
        [$owner, $editor] = $this->managerWithEditor();

        $this->postJson('/api/growhit-game/people', [
            'teamId' => $owner->current_team_id,
            'userId' => $owner->id,
            'memberId' => $editor->id,
            'role' => 'marketing',
            'confirmed' => true,
        ])
            ->assertOk()
            ->assertJsonFragment(['id' => $editor->id, 'name' => 'REVISION ALPHA S.A.S.', 'role' => 'marketing']);

        $this->assertSame('marketing', $editor->fresh()->teams()->where('teams.id', $owner->current_team_id)->first()?->pivot?->role);
        $this->assertTrue($editor->fresh()->hasRole('marketing'));
        $this->assertFalse($editor->fresh()->hasRole('editor'));
    }

    public function test_manager_can_remove_a_member_and_vacate_their_assignments(): void
    {
        [$owner, $editor] = $this->managerWithEditor();
        $department = EnterpriseDepartment::query()->create([
            'team_id' => $owner->current_team_id,
            'name' => 'Marketing',
            'color' => '#ff8bb2',
        ]);
        $position = EnterpriseOrganization::query()->create([
            'team_id' => $owner->current_team_id,
            'department_id' => $department->id,
            'name' => 'Publicidad',
            'description' => 'Publicidad',
            'responsible_id' => $editor->id,
            'time_allocation' => '8 h semanales',
            'order' => 1,
        ]);

        $this->postJson('/api/growhit-game/people/remove', [
            'teamId' => $owner->current_team_id,
            'userId' => $owner->id,
            'memberId' => $editor->id,
            'confirmed' => true,
        ])
            ->assertOk()
            ->assertJsonMissing(['id' => $editor->id, 'name' => 'REVISION ALPHA S.A.S.']);

        $this->assertFalse($editor->fresh()->teams()->where('teams.id', $owner->current_team_id)->exists());
        $this->assertSame($editor->id, $position->fresh()->responsible_id);
    }

    public function test_owner_cannot_be_removed_or_reassigned_and_strangers_are_rejected(): void
    {
        [$owner, $editor] = $this->managerWithEditor();

        $this->postJson('/api/growhit-game/people/remove', [
            'teamId' => $owner->current_team_id,
            'userId' => $owner->id,
            'memberId' => $owner->id,
            'confirmed' => true,
        ])->assertStatus(422);

        $this->postJson('/api/growhit-game/people', [
            'teamId' => $owner->current_team_id,
            'userId' => $owner->id,
            'memberId' => $owner->id,
            'role' => 'employee',
            'confirmed' => true,
        ])->assertStatus(422);
    }

    public function test_editor_cannot_change_team_roles(): void
    {
        [$owner, $editor] = $this->managerWithEditor();

        $this->withToken($editor->createToken('editor-test')->plainTextToken)
            ->postJson('/api/growhit-game/people', [
                'teamId' => $owner->current_team_id,
                'userId' => $editor->id,
                'memberId' => $owner->id,
                'role' => 'employee',
                'confirmed' => true,
            ])->assertForbidden();
    }
}
