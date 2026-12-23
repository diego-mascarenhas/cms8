<?php

namespace Tests\Feature\Api;

use App\Mail\GrowhitVisionFollowUpMail;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\User;
use App\Services\GrowhitVisionAssistantService;
use App\Services\GrowhitVisionSessionService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ModuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitVisionGuestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.stripe.growhit_credits.monthly_free' => 0,
            'services.growhit_vision.agent_key' => 'vision-agent-test-key',
        ]);
        $this->seed([ModuleSeeder::class, ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
    }

    public function test_guest_requires_the_agent_key_and_a_live_session(): void
    {
        $this->postJson('/api/growhit-game/agents/vision-guest', [
            'sessionId' => '11111111-1111-4111-8111-111111111111',
            'name' => 'María',
            'surname' => 'López',
            'email' => 'maria.guest@example.com',
        ])->assertForbidden();

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-guest', [
                'sessionId' => '11111111-1111-4111-8111-111111111111',
                'name' => 'María',
                'surname' => 'López',
                'email' => 'maria.guest@example.com',
            ])
            ->assertNotFound();
    }

    public function test_guest_creates_a_lead_without_replacing_the_session_contact(): void
    {
        Mail::fake();
        $user = $this->manager();
        $team = $user->currentTeam;
        $player = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => 'Lucía',
            'surname' => 'Pérez',
            'email' => $user->email,
            'status_id' => ContactStatus::query()->where('name', 'Cliente')->value('id'),
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, $user->id, false);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $instructions = (string) $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => $sessionId])
            ->json('instructions');
        $this->assertStringContainsString('se acerca otra persona', $instructions);
        $this->assertStringContainsString('nombre, apellido y email', $instructions);
        $this->assertStringContainsString('register_guest', $instructions);
        $this->assertStringContainsString('nina.v@example.com', $instructions);
        $this->assertStringContainsString('show_board', $instructions);
        $this->assertStringContainsString('end_conversation', $instructions);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-guest', [
                'sessionId' => $sessionId,
                'name' => 'María',
                'surname' => 'López',
                'email' => 'maria.guest@example.com',
            ])
            ->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('firstName', 'María')
            ->assertJsonPath('emailed', true);

        $guest = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('email', 'maria.guest@example.com')
            ->first();
        $this->assertNotNull($guest);
        $this->assertSame('María', $guest->name);
        $this->assertSame('López', $guest->surname);
        $this->assertSame('Lead', optional(ContactStatus::find($guest->status_id))->name);

        $snapshot = app(GrowhitVisionSessionService::class)->snapshot($sessionId);
        $this->assertSame($player->id, $snapshot['contact_id']);
        $this->assertTrue($snapshot['identified']);
        $this->assertSame([$guest->id], $snapshot['guest_contact_ids']);
        $this->assertSame('Lucía', $player->fresh()->name);

        Mail::assertSent(GrowhitVisionFollowUpMail::class, fn (GrowhitVisionFollowUpMail $mail) => $mail->hasTo('maria.guest@example.com'));
        $this->assertDatabaseHas('contact_interactions', [
            'contact_id' => $guest->id,
            'type' => 'email',
            'subject' => 'Resumen de la sala de visión',
        ]);
    }

    public function test_guest_on_an_unidentified_demo_session_keeps_the_session_unidentified(): void
    {
        Mail::fake();
        $user = $this->manager();
        $sessionId = app(GrowhitVisionSessionService::class)->open($user->currentTeam->id, null, true);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-guest', [
                'sessionId' => $sessionId,
                'name' => 'Pedro',
                'surname' => 'Ruiz',
                'email' => 'pedro.guest@example.com',
            ])
            ->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('firstName', 'Pedro');

        $snapshot = app(GrowhitVisionSessionService::class)->snapshot($sessionId);
        $this->assertNull($snapshot['contact_id']);
        $this->assertFalse($snapshot['identified']);
        $this->assertCount(1, $snapshot['guest_contact_ids']);
    }

    public function test_existing_guest_fills_a_missing_surname_without_changing_the_session(): void
    {
        Mail::fake();
        $user = $this->manager();
        $team = $user->currentTeam;
        $existing = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => 'Sofía',
            'surname' => null,
            'email' => 'sofia.guest@example.com',
            'status_id' => ContactStatus::query()->where('name', 'Lead')->value('id'),
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, $user->id, false);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);
        $playerId = app(GrowhitVisionSessionService::class)->snapshot($sessionId)['contact_id'];

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-guest', [
                'sessionId' => $sessionId,
                'name' => 'Sofía',
                'surname' => 'Martín',
                'email' => 'sofia.guest@example.com',
            ])
            ->assertOk()
            ->assertJsonPath('saved', true);

        $this->assertSame('Martín', $existing->fresh()->surname);
        $this->assertSame($playerId, app(GrowhitVisionSessionService::class)->snapshot($sessionId)['contact_id']);
        $this->assertSame($existing->id, app(GrowhitVisionSessionService::class)->snapshot($sessionId)['guest_contact_ids'][0]);
    }

    public function test_guest_rejects_missing_fields_and_a_completed_session(): void
    {
        $user = $this->manager();
        $sessionId = app(GrowhitVisionSessionService::class)->open($user->currentTeam->id, $user->id, false);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-guest', [
                'sessionId' => $sessionId,
                'name' => 'María',
                'email' => 'maria.guest@example.com',
            ])
            ->assertUnprocessable();

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-guest', [
                'sessionId' => $sessionId,
                'name' => 'María',
                'surname' => 'López',
                'email' => 'no-es-un-email',
            ])
            ->assertUnprocessable();

        app(GrowhitVisionSessionService::class)->merge($sessionId, ['completed' => true]);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-guest', [
                'sessionId' => $sessionId,
                'name' => 'María',
                'surname' => 'López',
                'email' => 'maria.guest@example.com',
            ])
            ->assertUnprocessable();
    }

    private function manager(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');

        return $user;
    }
}
