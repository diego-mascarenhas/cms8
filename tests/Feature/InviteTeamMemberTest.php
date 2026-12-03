<?php

namespace Tests\Feature;

use App\Livewire\Teams\TeamMemberManager;
use App\Mail\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Jetstream\Features;
use Livewire\Livewire;
use Tests\TestCase;

class InviteTeamMemberTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_members_can_be_invited_to_team(): void
    {
        if (! Features::sendsTeamInvitations())
        {
            $this->markTestSkipped('Team invitations not enabled.');
        }

        Mail::fake();

        $this->actingAs($user = User::factory()->withPersonalTeam()->create());

        $component = Livewire::test(TeamMemberManager::class, ['team' => $user->currentTeam])
            ->set('addTeamMemberForm', [
                'email' => 'test@example.com',
                'role' => 'admin',
            ])->call('addTeamMember');

        Mail::assertSent(TeamInvitation::class);

        $this->assertCount(1, $user->currentTeam->fresh()->teamInvitations);
    }

    public function test_team_member_invitations_can_be_cancelled(): void
    {
        if (! Features::sendsTeamInvitations())
        {
            $this->markTestSkipped('Team invitations not enabled.');
        }

        Mail::fake();

        $this->actingAs($user = User::factory()->withPersonalTeam()->create());

        // Add the team member...
        $component = Livewire::test(TeamMemberManager::class, ['team' => $user->currentTeam])
            ->set('addTeamMemberForm', [
                'email' => 'test@example.com',
                'role' => 'admin',
            ])->call('addTeamMember');

        $invitationId = $user->currentTeam->fresh()->teamInvitations->first()->id;

        // Cancel the team invitation...
        $component->call('cancelTeamInvitation', $invitationId);

        $this->assertCount(0, $user->currentTeam->fresh()->teamInvitations);
    }

    public function test_team_admin_can_invite_members(): void
    {
        if (! Features::sendsTeamInvitations())
        {
            $this->markTestSkipped('Team invitations not enabled.');
        }

        Mail::fake();

        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;
        $admin = User::factory()->create();
        $team->users()->attach($admin, ['role' => 'admin']);
        $admin->forceFill(['current_team_id' => $team->id])->save();

        $this->actingAs($admin);

        Livewire::test(TeamMemberManager::class, ['team' => $team])
            ->set('addTeamMemberForm', [
                'email' => 'invited-by-admin@example.com',
                'role' => 'editor',
            ])->call('addTeamMember');

        Mail::assertSent(TeamInvitation::class);
        $this->assertCount(1, $team->fresh()->teamInvitations);
    }
}
