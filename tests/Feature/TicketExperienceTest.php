<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\User;
use App\Services\GameExperienceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TicketExperienceTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $client;

    private Ticket $ticket;

    private MockInterface $experience;

    protected function setUp(): void
    {
        parent::setUp();
        $this->experience = $this->mock(GameExperienceService::class);
        $this->staff = User::factory()->withPersonalTeam()->create();
        $team = $this->staff->ownedTeams()->firstOrFail();
        $this->staff->switchTeam($team);
        $this->staff->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));
        $this->enableTeamModules($team, ['tickets']);
        $this->client = User::factory()->create(['current_team_id' => $team->id]);
        $this->client->assignRole(Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']));
        $team->users()->attach($this->client, ['role' => 'client']);
        $this->ticket = Ticket::factory()->open()->create(['team_id' => $team->id, 'user_id' => $this->client->id]);
    }

    public function test_game_and_web_replies_use_the_latest_public_customer_inbound_once(): void
    {
        $ticket = $this->ticket;
        $this->experience->shouldReceive('award')->once()->with(
            $ticket->team_id,
            $this->staff->id,
            'ticket_reply',
            "ticket:{$ticket->id}:inbound:initial",
            Mockery::on(fn (\DateTimeInterface $date): bool => $date->getTimestamp() === $ticket->created_at->getTimestamp()),
        );
        $url = "/api/growhit-game/operations/tickets/{$ticket->id}/response?gameTeam={$ticket->team_id}&gameUser={$this->staff->id}";
        $this->withToken($this->staff->createToken('game-test')->plainTextToken);
        $this->postJson($url, ['message' => 'Not confirmed'])->assertUnprocessable();
        $this->postJson($url, ['message' => 'First reply', 'confirmed' => true])->assertOk();
        $this->postJson($url, ['message' => 'Follow-up', 'confirmed' => true])->assertOk();

        $this->travel(5)->minutes();
        $route = route('ticket.response', $ticket->id);
        $this->actingAs($this->client, 'web')->post($route, ['message' => 'More details'])->assertSessionHas('success');
        $inbound = $ticket->responses()->reorder('id', 'desc')->firstOrFail();
        $this->experience->shouldReceive('award')->once()->with(
            $ticket->team_id,
            $this->staff->id,
            'ticket_reply',
            "ticket:{$ticket->id}:inbound:{$inbound->id}",
            Mockery::on(fn (\DateTimeInterface $date): bool => $date->getTimestamp() === $inbound->created_at->getTimestamp()),
        );
        $this->actingAs($this->staff, 'web')->post($route, ['message' => 'Private', 'is_internal_note' => true])->assertSessionHas('success');
        $this->post($route, ['message' => 'Second answer'])->assertSessionHas('success');
    }

    public function test_assignment_and_closure_require_real_staff_changes(): void
    {
        $ticket = $this->ticket;
        $other = User::factory()->create();
        $this->staff->currentTeam->users()->attach($other, ['role' => 'collaborator']);
        foreach (['assignment', 'ticket_resolved'] as $action)
        {
            $this->experience->shouldReceive('award')->once()->with($ticket->team_id, $this->staff->id, $action, "ticket:{$ticket->id}");
        }

        $this->withToken($this->staff->createToken('tickets-test')->plainTextToken);
        $this->postJson("/api/tickets/{$ticket->id}/assign", ['assigned_to' => $other->id])->assertOk();
        $this->postJson("/api/tickets/{$ticket->id}/assign", ['assigned_to' => $other->id])->assertOk();
        $this->postJson("/api/tickets/{$ticket->id}/assign", ['assigned_to' => null])->assertOk();
        $this->postJson("/api/tickets/{$ticket->id}/status", ['status' => 'closed'])->assertOk();
        $this->postJson("/api/tickets/{$ticket->id}/close")->assertOk();
    }

    public function test_positive_client_rating_rewards_the_assignee(): void
    {
        $ticket = $this->ticket;
        $ticket->update(['status' => 'closed', 'assigned_to' => $this->staff->id]);
        $this->experience->shouldReceive('award')->once()->with($ticket->team_id, $this->staff->id, 'positive_rating', "ticket:{$ticket->id}");
        $this->withToken($this->client->createToken('tickets-test')->plainTextToken);
        $this->postJson("/api/tickets/{$ticket->id}/rate", [
            'tiempo_respuesta' => 3, 'atencion' => 4, 'solucion' => 5,
        ])->assertOk();
    }

    public function test_unassigned_ticket_rating_credits_the_public_responder_not_the_note_author(): void
    {
        $ticket = $this->ticket;
        $ticket->responses()->create(['user_id' => $this->staff->id, 'message' => 'Fixed', 'is_internal_note' => false]);
        $ticket->responses()->create(['user_id' => User::factory()->create()->id, 'message' => 'Private', 'is_internal_note' => true]);
        $ticket->update(['status' => 'closed']);
        $this->experience->shouldReceive('award')->once()->with($ticket->team_id, $this->staff->id, 'positive_rating', "ticket:{$ticket->id}");
        $this->actingAs($this->client)->post(route('ticket.rate', $ticket->id), [
            'tiempo_respuesta' => 5, 'atencion' => 5, 'solucion' => 5,
        ])->assertSessionHas('success');
    }

    public function test_client_closure_and_low_rating_do_not_award_experience(): void
    {
        $this->experience->shouldNotReceive('award');
        $this->ticket->update(['assigned_to' => $this->staff->id]);
        $this->actingAs($this->client)->post(route('ticket.close', $this->ticket->id))->assertSessionHas('success');
        $this->post(route('ticket.rate', $this->ticket->id), [
            'tiempo_respuesta' => 3, 'atencion' => 3, 'solucion' => 5,
        ])->assertSessionHas('success');
    }
}
