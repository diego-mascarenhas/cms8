<?php

namespace Tests\Feature;

use App\Livewire\Teams\TeamMemberManager;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RemoveTeamMemberTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_members_can_be_removed_from_teams(): void
    {
        $this->actingAs($user = User::factory()->withPersonalTeam()->create());

        $user->currentTeam->users()->attach(
            $otherUser = User::factory()->create(),
            ['role' => 'admin'],
        );

        $component = Livewire::test(TeamMemberManager::class, ['team' => $user->currentTeam])
            ->set('teamMemberIdBeingRemoved', $otherUser->id)
            ->call('removeTeamMember');

        $this->assertCount(0, $user->currentTeam->fresh()->users);
    }

    public function test_team_admin_can_remove_other_members(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;

        $admin = User::factory()->create();
        $editor = User::factory()->create();
        $team->users()->attach($admin, ['role' => 'admin']);
        $team->users()->attach($editor, ['role' => 'editor']);
        $admin->forceFill(['current_team_id' => $team->id])->save();

        $this->actingAs($admin);

        Livewire::test(TeamMemberManager::class, ['team' => $team])
            ->set('teamMemberIdBeingRemoved', $editor->id)
            ->call('removeTeamMember');

        $this->assertFalse($team->fresh()->users->contains($editor));
    }

    public function test_editor_cannot_remove_team_members(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;

        $editor = User::factory()->create();
        $other = User::factory()->create();
        $team->users()->attach($editor, ['role' => 'editor']);
        $team->users()->attach($other, ['role' => 'editor']);
        $editor->forceFill(['current_team_id' => $team->id])->save();

        $this->actingAs($editor);

        Livewire::test(TeamMemberManager::class, ['team' => $team])
            ->set('teamMemberIdBeingRemoved', $other->id)
            ->call('removeTeamMember')
            ->assertStatus(403);
    }

    public function test_only_team_owner_can_delete_the_team(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;

        $admin = User::factory()->create();
        $team->users()->attach($admin, ['role' => 'admin']);
        $admin->forceFill(['current_team_id' => $team->id])->save();

        $this->assertTrue($owner->can('delete', $team));
        $this->assertFalse($admin->can('delete', $team));
    }
}
