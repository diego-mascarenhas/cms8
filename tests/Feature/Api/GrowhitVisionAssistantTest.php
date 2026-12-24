<?php

namespace Tests\Feature\Api;

use App\Enums\AutomationKind;
use App\Mail\GrowhitVisionFollowUpMail;
use App\Models\Automation;
use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\ContactStatus;
use App\Models\Module;
use App\Models\Prompt;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionAssistantService;
use App\Services\GrowhitVisionSessionService;
use App\Support\DemoTeam;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ModuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitVisionAssistantTest extends TestCase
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

    private function manager(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');

        return $user;
    }

    private function prompt(Team $team, string $sectionKey, string $instruction): Prompt
    {
        $module = Module::query()->where('key', 'chat')->firstOrFail();

        return Prompt::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'section_key' => $sectionKey,
            'section_label' => $sectionKey,
            'prompt_instruction' => $instruction,
            'is_active' => true,
            'order' => 0,
        ]);
    }

    public function test_context_requires_the_agent_key_and_a_live_session(): void
    {
        $this->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => '11111111-1111-4111-8111-111111111111'])
            ->assertForbidden();

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => '11111111-1111-4111-8111-111111111111'])
            ->assertNotFound();
    }

    public function test_a_player_session_loads_contact_context_and_the_assigned_prompt(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $this->prompt($team, 'vision_recepcion', 'Hablá como recepción de Growhit.');
        $contactPrompt = $this->prompt($team, 'vision_cliente', 'Tratá a esta persona como cliente activo.');
        app(GrowhitVisionAssistantService::class)->selectTeam($team, 'chat:vision_recepcion', null);

        $contact = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => 'Lucía',
            'surname' => 'Pérez',
            'email' => $user->email,
            'status_id' => ContactStatus::query()->where('name', 'Cliente')->value('id'),
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'data' => ['notes' => 'Pidió una demo la semana pasada.', 'vision_prompt_key' => 'chat:vision_cliente'],
        ]);

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, $user->id, false);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => $sessionId])
            ->assertOk()
            ->assertJsonPath('identified', true)
            ->assertJsonPath('firstName', 'Lucía')
            ->assertJsonFragment(['greeting' => 'Saludá a Lucía por su nombre, con cordialidad, y preguntale cómo está. No pidas email ni otros datos.']);

        $instructions = (string) $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => $sessionId])
            ->json('instructions');

        $this->assertStringContainsString('Lucía Pérez', $instructions);
        $this->assertStringContainsString('show_board', $instructions);
        $this->assertStringContainsString('dibujes algo, un diagrama o una ecuación', $instructions);
        $this->assertStringContainsString('Company Brain', $instructions);
        $this->assertStringContainsString('Se conecta solo a Claude, ChatGPT o Gemini', $instructions);
        $this->assertStringContainsString('No digas que se puede usar cualquier IA', $instructions);
        $this->assertStringNotContainsString('Se conecta a la IA que ya usan', $instructions);
        $this->assertStringContainsString('No pidas nombre, email ni WhatsApp en el saludo', $instructions);
        $this->assertStringContainsString('Pidió una demo la semana pasada.', $instructions);
        $this->assertStringContainsString('Tratá a esta persona como cliente activo.', $instructions);
        $this->assertStringNotContainsString('Hablá como recepción de Growhit.', $instructions);
        $this->assertSame($contact->id, app(GrowhitVisionSessionService::class)->snapshot($sessionId)['contact_id']);
        $this->assertSame('chat:vision_cliente', $contactPrompt->module->key.':'.$contactPrompt->section_key);
    }

    public function test_demo_identify_creates_a_lead_and_complete_logs_activity_and_email(): void
    {
        Mail::fake();
        $team = Team::factory()->create(['name' => 'Demo']);
        config(['registration.demo_team_ids' => [$team->id]]);
        $this->assertTrue(DemoTeam::current()?->is($team));
        app(AiWallet::class)->configure($team->id, 'prepaid', 500, $team->user_id, 'grant');

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, null, true);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $demoContext = $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => $sessionId])
            ->assertOk()
            ->assertJsonPath('identified', false)
            ->assertJsonPath('greeting', 'Saludá con cordialidad, preguntale cómo está y decile que estás para charlar. No pidas nombre, email ni ningún dato.');
        $demoInstructions = (string) $demoContext->json('instructions');
        $this->assertStringContainsString('show_board', $demoInstructions);
        $this->assertStringContainsString('dibujes algo, un diagrama o una ecuación', $demoInstructions);
        $this->assertStringContainsString('nina.v@example.com', $demoInstructions);
        $this->assertStringContainsString('end_conversation', $demoInstructions);
        $this->assertStringContainsString('Company Brain', $demoInstructions);
        $this->assertStringContainsString('si quiere saber de los servicios de Growhit', $demoInstructions);
        $this->assertStringContainsString('cerebro de la compañía', $demoInstructions);
        $this->assertStringContainsString('Configurá, Conectá, y Hablá y decidí', $demoInstructions);
        $this->assertStringContainsString('Se conecta solo a Claude, ChatGPT o Gemini', $demoInstructions);
        $this->assertStringContainsString('No digas que se puede usar cualquier IA', $demoInstructions);
        $this->assertStringNotContainsString('Se conecta a la IA que ya usan', $demoInstructions);
        $this->assertStringNotContainsString('se conecta la IA que ya usan', $demoInstructions);
        $this->assertStringContainsString('Respondé primero', $demoInstructions);
        $this->assertStringContainsString('no pidas nombre, email, WhatsApp', $demoInstructions);
        $this->assertStringContainsString('No lo repitas en cada turno', $demoInstructions);
        $this->assertStringNotContainsString('después de aportar valor pedí nombre', $demoInstructions);
        $this->assertStringNotContainsString('En cada turno, después de responder', $demoInstructions);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-identify', [
                'sessionId' => $sessionId,
                'name' => 'Ana García',
                'email' => 'ana.vision@example.com',
            ])
            ->assertOk()
            ->assertJsonPath('identified', true)
            ->assertJsonPath('firstName', 'Ana');

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('email', 'ana.vision@example.com')
            ->first();
        $this->assertNotNull($contact);
        $this->assertSame('Lead', optional(ContactStatus::find($contact->status_id))->name);

        app(GrowhitVisionAssistantService::class)->recordTurn($sessionId, 'Quiero probar Growhit', 'Cuando quieras te creo la cuenta.');

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-complete', [
                'sessionId' => $sessionId,
                'followUp' => 'email',
            ])
            ->assertOk()
            ->assertJsonPath('recorded', true)
            ->assertJsonPath('followedUp', true);

        $this->assertDatabaseHas('contact_interactions', [
            'contact_id' => $contact->id,
            'type' => 'call',
            'subject' => 'Sala de visión Growhit',
        ]);
        $this->assertTrue(
            ContactInteraction::withoutGlobalScopes()
                ->where('contact_id', $contact->id)
                ->where('type', 'email')
                ->exists(),
        );
        Mail::assertSent(GrowhitVisionFollowUpMail::class, fn (GrowhitVisionFollowUpMail $mail) => $mail->hasTo('ana.vision@example.com'));
    }

    public function test_a_vision_funnel_can_be_assigned_as_the_team_entry(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $prompt = $this->prompt($team, 'vision_entrada', 'Empezá el embudo de visión.');
        $funnel = Automation::factory()->funnel()->withPrompt('chat:vision_entrada')->withChannels([
            'vision' => true,
        ])->create([
            'team_id' => $team->id,
            'kind' => AutomationKind::Funnel,
        ]);
        app(GrowhitVisionAssistantService::class)->selectTeam($team, 'chat:vision_entrada', $funnel->id);

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, $user->id, false);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $instructions = (string) $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => $sessionId])
            ->json('instructions');

        $this->assertStringContainsString('Empezá el embudo de visión.', $instructions);
        $this->assertStringContainsString($funnel->name, $instructions);
        $this->assertSame($funnel->id, app(GrowhitVisionSessionService::class)->snapshot($sessionId)['funnel_id']);
        $this->assertSame('chat:vision_entrada', $prompt->module->key.':'.$prompt->section_key);
    }

    public function test_identify_and_complete_store_the_camera_jpeg_as_the_contact_photo(): void
    {
        Storage::fake('public');
        $team = Team::factory()->create(['name' => 'Demo']);
        config(['registration.demo_team_ids' => [$team->id]]);
        app(AiWallet::class)->configure($team->id, 'prepaid', 500, $team->user_id, 'grant');

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, null, true);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-identify', [
                'sessionId' => $sessionId,
                'name' => 'Ana García',
                'email' => 'ana.photo@example.com',
                'image' => $this->jpegBase64(40, 20),
            ])
            ->assertOk()
            ->assertJsonPath('identified', true);

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('email', 'ana.photo@example.com')
            ->first();
        $this->assertNotNull($contact);
        $path = 'contacts/photos/'.$team->id.'/'.$contact->id.'.jpg';
        Storage::disk('public')->assertExists($path);
        $this->assertStringContainsString($path, $contact->avatarUrl());
        $first = Storage::disk('public')->get($path);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-complete', [
                'sessionId' => $sessionId,
                'image' => $this->jpegBase64(85, 200),
            ])
            ->assertOk()
            ->assertJsonPath('recorded', true);

        $this->assertNotSame($first, Storage::disk('public')->get($path));
        $this->assertStringContainsString($path, $contact->fresh()->avatarUrl());
    }

    public function test_identify_accepts_an_email_dictated_with_arroba_and_punto(): void
    {
        $team = Team::factory()->create(['name' => 'Demo']);
        config(['registration.demo_team_ids' => [$team->id]]);
        app(AiWallet::class)->configure($team->id, 'prepaid', 500, $team->user_id, 'grant');

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, null, true);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-identify', [
                'sessionId' => $sessionId,
                'name' => 'Diego',
                'email' => 'diego punto prueba arroba example punto com',
            ])
            ->assertOk()
            ->assertJsonPath('identified', true)
            ->assertJsonPath('firstName', 'Diego');

        $this->assertTrue(
            Contact::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->where('email', 'diego.prueba@example.com')
                ->exists(),
        );
    }

    public function test_identify_keeps_the_email_when_the_camera_frame_is_not_a_jpeg(): void
    {
        $team = Team::factory()->create(['name' => 'Demo']);
        config(['registration.demo_team_ids' => [$team->id]]);
        app(AiWallet::class)->configure($team->id, 'prepaid', 500, $team->user_id, 'grant');

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, null, true);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-identify', [
                'sessionId' => $sessionId,
                'name' => 'Ana García',
                'email' => 'ana.invalid-photo@example.com',
                'image' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            ])
            ->assertOk()
            ->assertJsonPath('identified', true);

        $this->assertTrue(
            Contact::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->where('email', 'ana.invalid-photo@example.com')
                ->exists(),
        );
    }

    public function test_demo_identify_accepts_a_phone_without_an_email(): void
    {
        $team = Team::factory()->create(['name' => 'Demo']);
        config(['registration.demo_team_ids' => [$team->id]]);
        app(AiWallet::class)->configure($team->id, 'prepaid', 500, $team->user_id, 'grant');

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, null, true);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-identify', [
                'sessionId' => $sessionId,
                'name' => 'Nora Díaz',
                'email' => '',
                'phone' => '5491112345678',
            ])
            ->assertOk()
            ->assertJsonPath('identified', true)
            ->assertJsonPath('firstName', 'Nora');

        $this->assertTrue(
            Contact::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->where('phone', '5491112345678')
                ->exists(),
        );
    }

    public function test_a_funnel_without_the_vision_channel_is_not_used(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $this->prompt($team, 'vision_entrada', 'Empezá el embudo de visión.');
        $funnel = Automation::factory()->funnel()->withPrompt('chat:vision_entrada')->create([
            'team_id' => $team->id,
        ]);
        $team->setSetting(GrowhitVisionAssistantService::FUNNEL_SETTING, (string) $funnel->id, [
            'group' => 'chat',
            'type' => 'text',
            'is_encrypted' => false,
        ]);

        $sessionId = app(GrowhitVisionSessionService::class)->open($team->id, $user->id, false);
        app(GrowhitVisionAssistantService::class)->prepare($sessionId);

        $this->assertNull(app(GrowhitVisionSessionService::class)->snapshot($sessionId)['funnel_id']);
        $instructions = (string) $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson('/api/growhit-game/agents/vision-context', ['sessionId' => $sessionId])
            ->json('instructions');
        $this->assertStringNotContainsString($funnel->name, $instructions);
    }

    private function jpegBase64(int $quality = 70, int $shade = 40): string
    {
        $image = imagecreatetruecolor(12, 12);
        $color = imagecolorallocate($image, $shade, $shade, $shade);
        imagefilledrectangle($image, 0, 0, 11, 11, $color);
        ob_start();
        imagejpeg($image, null, $quality);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return base64_encode($bytes);
    }
}
