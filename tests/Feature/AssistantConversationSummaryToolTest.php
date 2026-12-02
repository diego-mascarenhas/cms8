<?php

namespace Tests\Feature;

use App\Models\AgentConversation;
use App\Models\AgentConversationMessage;
use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\Team;
use App\Models\User;
use App\Services\AssistantToolsService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Ai\AnonymousAgent;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantConversationSummaryToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CountrySeeder::class);
        $this->seed(LanguageSeeder::class);
        $this->seed(ContactStatusSeeder::class);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_summarize_client_conversation_returns_the_thread_digest(): void
    {
        $user = $this->createAdminWithTeam();
        $contact = Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => 'Ana',
            'surname' => 'Cliente',
            'email' => 'ana@example.com',
        ]);
        ContactInteraction::query()->create([
            'contact_id' => $contact->id,
            'user_id' => $user->id,
            'type' => 'note',
            'subject' => 'Precio',
            'body' => 'Preguntó el precio del plan y cuántos usuarios entran.',
            'occurred_at' => now()->subHour(),
        ]);

        AnonymousAgent::fake([
            '{"summary":"Preguntó el precio del plan.\nQuiere saber el límite de usuarios.\nResponder hoy con cifras.","intent_key":"buy","channel":"note","subject":"","reply":"El plan incluye hasta 5 usuarios."}',
        ]);

        $out = $this->assistantTools($user)->execute('summarize_client_conversation', [
            'query' => 'Ana Cliente',
        ]);

        $this->assertStringContainsString('Resumen de la charla con Ana Cliente', $out);
        $this->assertStringContainsString('Preguntó el precio del plan.', $out);
        $this->assertStringContainsString('Intención: Comprar', $out);
        $this->assertStringContainsString('El plan incluye hasta 5 usuarios.', $out);
    }

    public function test_summarize_client_conversation_says_when_there_is_no_thread(): void
    {
        $user = $this->createAdminWithTeam();
        Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => 'Bruno',
            'surname' => 'Silencio',
            'email' => 'bruno@example.com',
        ]);

        $out = $this->assistantTools($user)->execute('summarize_client_conversation', [
            'query' => 'Bruno Silencio',
        ]);

        $this->assertStringContainsString('No hay mensajes para resumir.', $out);
    }

    public function test_schedules_the_activity_for_the_same_client(): void
    {
        $user = $this->createAdminWithTeam();
        $contact = Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => 'Ana',
            'surname' => 'Cliente',
            'email' => 'ana@example.com',
        ]);

        $conversation = AgentConversation::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'team_id' => $user->currentTeam->id,
            'title' => 'Chat',
        ]);
        AgentConversationMessage::query()->create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'agent' => 'chat_assistant',
            'role' => 'assistant',
            'content' => 'Resumen de la charla con Ana.',
            'attachments' => [],
            'tool_calls' => [],
            'tool_results' => [[
                'name' => 'summarize_client_conversation',
                'arguments' => ['query' => 'Ana Cliente'],
                'result' => 'Resumen de la charla con Ana Cliente (contact id '.$contact->id.'): preguntó el precio.',
            ]],
            'usage' => [],
            'meta' => [],
        ]);

        $out = $this->assistantTools($user)->execute('create_contact_interaction', [
            'query' => 'el mismo',
            'tipo' => 'llamada',
            'asunto' => 'Seguimiento',
            'fecha' => '2026-06-02 10:00:00',
        ]);

        $this->assertStringContainsString('Actividad registrada', $out);

        $interaction = ContactInteraction::query()->where('contact_id', $contact->id)->first();
        $this->assertNotNull($interaction);
        $this->assertSame('call', $interaction->type->value);
        $this->assertSame('Seguimiento', $interaction->subject);
        $this->assertSame('2026-06-02 10:00:00', $interaction->occurred_at?->format('Y-m-d H:i:s'));
    }

    private function assistantTools(User $user): AssistantToolsService
    {
        $this->actingAs($user);
        $service = app(AssistantToolsService::class);
        $service->clearRequestContext();
        $service->setRequestContext($user->id, (int) $user->currentTeam->id, null);

        return $service;
    }

    private function createAdminWithTeam(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->current_team_id = $team->id;
        $user->save();
        $user->assignRole($role);

        return $user->refresh();
    }
}
