<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\ContactIntent;
use App\Models\ContactSentimentHistory;
use App\Models\ContactStatus;
use App\Models\User;
use App\Services\GrowhitVisionAssistantService;
use App\Services\GrowhitVisionSessionService;
use Database\Seeders\ContactSentimentSeeder;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ModuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitVisionStateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.stripe.growhit_credits.monthly_free' => 0,
            'services.growhit_vision.agent_key' => 'vision-agent-test-key',
        ]);
        $this->seed([
            ModuleSeeder::class,
            ContactStatusSeeder::class,
            ContactSentimentSeeder::class,
            CountrySeeder::class,
            LanguageSeeder::class,
        ]);
    }

    public function test_state_requires_the_agent_key_and_a_live_session(): void
    {
        $this->postJson('/api/growhit-game/agents/vision-state', [
            'sessionId' => '11111111-1111-4111-8111-111111111111',
            'sentiment' => '2',
            'intent' => 'buy',
        ])->assertForbidden();

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-state', [
                'sessionId' => '11111111-1111-4111-8111-111111111111',
                'sentiment' => '2',
                'intent' => 'buy',
            ])
            ->assertNotFound();
    }

    public function test_an_unidentified_session_keeps_emotion_and_intent_until_identify(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, null, true);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-state', [
                'sessionId' => $sessionId,
                'sentiment' => 'preocupado',
                'intent' => 'comprar',
                'notes' => 'Está serio y con anteojos.',
            ])
            ->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('persisted', false)
            ->assertJsonPath('sentimentId', 2)
            ->assertJsonPath('intent', 'buy');

        $snapshot = app(GrowhitVisionSessionService::class)->snapshot($sessionId);
        $this->assertSame(2, $snapshot['sentiment_id']);
        $this->assertSame(ContactIntent::query()->where('key', 'buy')->value('id'), $snapshot['intent_id']);
        $this->assertSame(0, ContactSentimentHistory::query()->count());

        $instructions = (string) $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => $sessionId])
            ->json('instructions');
        $this->assertStringContainsString('El estado emocional y la intención los guarda el sistema', $instructions);
        $this->assertStringContainsString('se queda callada', $instructions);
        $this->assertStringContainsString('En el saludo inicial no llames herramientas.', $instructions);
        $this->assertStringContainsString('Estado emocional de esta charla: Negativo.', $instructions);
        $this->assertStringContainsString('Intención de esta charla:', $instructions);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-identify', [
                'sessionId' => $sessionId,
                'name' => 'Ana García',
                'email' => 'ana.state@example.com',
            ])
            ->assertOk()
            ->assertJsonPath('identified', true);

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('email', 'ana.state@example.com')
            ->first();
        $this->assertNotNull($contact);
        $this->assertDatabaseHas('contact_sentiment_histories', [
            'contact_id' => $contact->id,
            'sentiment_id' => 2,
            'intent_id' => ContactIntent::query()->where('key', 'buy')->value('id'),
        ]);
    }

    public function test_an_identified_player_session_writes_sentiment_history(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $contact = Contact::withoutGlobalScopes()->create([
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

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-state', [
                'sessionId' => $sessionId,
                'sentiment' => '4',
                'intent' => 'work',
                'notes' => 'Se la ve contenta, con el pelo castaño.',
            ])
            ->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('persisted', true)
            ->assertJsonPath('sentimentId', 4)
            ->assertJsonPath('intent', 'work');

        $this->assertDatabaseHas('contact_sentiment_histories', [
            'contact_id' => $contact->id,
            'sentiment_id' => 4,
            'intent_id' => ContactIntent::query()->where('key', 'work')->value('id'),
        ]);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-state', [
                'sessionId' => $sessionId,
                'sentiment' => '4',
                'intent' => 'work',
                'notes' => 'Se la ve contenta, con el pelo castaño.',
            ])
            ->assertOk()
            ->assertJsonPath('persisted', true);

        $this->assertSame(1, ContactSentimentHistory::query()->where('contact_id', $contact->id)->count());

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-state', [
                'sessionId' => $sessionId,
                'sentiment' => '5',
                'intent' => 'buy',
            ])
            ->assertOk();

        $this->assertSame(2, ContactSentimentHistory::query()->where('contact_id', $contact->id)->count());
        $this->assertSame(5, $contact->fresh()->currentSentiment?->sentiment_id);
    }

    public function test_complete_persists_a_pending_session_state(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, null, true);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        app(GrowhitVisionAssistantService::class)->rememberState($sessionId, 'contento', 'other', 'Toma un mate.');

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-identify', [
                'sessionId' => $sessionId,
                'name' => 'Nora Díaz',
                'email' => 'nora.state@example.com',
            ])
            ->assertOk();

        ContactSentimentHistory::query()->delete();
        app(GrowhitVisionSessionService::class)->merge($sessionId, ['state_persisted_contact_id' => null]);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-complete', ['sessionId' => $sessionId])
            ->assertOk()
            ->assertJsonPath('recorded', true);

        $contact = Contact::withoutGlobalScopes()
            ->where('email', 'nora.state@example.com')
            ->first();
        $this->assertNotNull($contact);
        $this->assertDatabaseHas('contact_sentiment_histories', [
            'contact_id' => $contact->id,
            'sentiment_id' => 4,
            'intent_id' => ContactIntent::query()->where('key', 'other')->value('id'),
        ]);
    }

    public function test_invalid_emotion_or_intent_is_rejected(): void
    {
        $user = $this->manager();
        $sessionId = app(GrowhitVisionSessionService::class)->open($user->currentTeam->id, $user->id, false);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-state', [
                'sessionId' => $sessionId,
                'sentiment' => '9',
                'intent' => 'buy',
            ])
            ->assertUnprocessable();

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-state', [
                'sessionId' => $sessionId,
                'sentiment' => '3',
                'intent' => 'bailar',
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
