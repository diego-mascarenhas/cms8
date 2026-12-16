<?php

namespace Tests\Feature;

use App\Enums\WhatsAppPauseReason;
use App\Mail\WhatsAppAutoReplyPaused;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Team;
use App\Services\ChatAssistantReplyService;
use App\Services\WhatsApp\WhatsAppAutoReplyGuard;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WhatsAppAutoReplyGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '34600000099';

    private const LINE = '34600000001';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'whatsapp.driver' => 'local',
            'whatsapp.local.base_url' => 'http://localhost:3000',
            'whatsapp.local.webhook_secret' => null,
            'ai.providers.anthropic.key' => null,
            'ai.providers.openai.key' => null,
        ]);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class]);
        Role::findOrCreate('admin');
        Bus::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([
            'localhost:3000/*' => fn ($request) => isset($request['ping_id'])
                ? Http::response(['success' => true, 'ping' => true])
                : Http::response(['success' => true, 'id' => uniqid('out_')]),
        ]);
        $this->mock(ChatAssistantReplyService::class)->shouldNotReceive('getReply');
        $this->team = Team::factory()->create();
        $this->team->setSetting('whatsapp_from', self::LINE);
        $this->team->setSetting('assistant_auto_respond', '1');
    }

    public function test_bot_interrupts_registration_and_only_one_alert_is_queued_while_inbound_messages_are_saved(): void
    {
        $this->receive('invoice', 'Tus facturas ya están disponibles.')->assertJsonPath('registration', true);
        $this->receive('bot', "*Asistente Virtual*\n¿En qué puedo ayudarte?")->assertJsonPath('auto_ai_skipped', 'auto_reply_paused');
        $this->receive('bot', "*Asistente Virtual*\n¿En qué puedo ayudarte?")->assertJsonPath('duplicate', true);
        $this->travel(63)->minutes();
        $this->receive('again', 'Espero haber resuelto tus dudas.')->assertJsonPath('auto_ai_skipped', 'auto_reply_paused');
        $this->receive('ping', '/ping', ['is_direct_chat' => true])->assertJsonPath('ping', true);

        $this->assertTrue(app(WhatsAppAutoReplyGuard::class)->isDisabled($this->team->id, self::PHONE));
        $this->assertSame(3, Conversation::query()->where('direction', 'inbound')->count());
        $this->assertDatabaseMissing('conversations', ['message_sid' => 'ping']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => ($request['ping_id'] ?? null) === 'ping' && ! isset($request['body']));
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, 1);
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, function (WhatsAppAutoReplyPaused $mail): bool
        {
            $mail->assertSeeInHtml(route('chat.index', ['phone' => self::PHONE]));
            $mail->assertSeeInHtml('hasta que lo reactives manualmente');
            $mail->assertDontSeeInHtml('24 horas');
            $mail->assertDontSeeInHtml('Tus facturas');

            return $mail->hasTo($this->team->owner->email) && $mail->reason === WhatsAppPauseReason::AutomatedSender;
        });
    }

    public function test_pause_does_not_block_document_ingestion_or_send_acknowledgements(): void
    {
        $this->receive('bot', 'Respuesta automática: no responder.');
        $response = $this->receive('attachment', 'Factura', [
            'mediaUrl' => 'https://cdn.example.com/factura-2026.pdf',
            'mediaContentType' => 'application/pdf',
        ])->assertJsonPath('document_ingestion', true);

        $this->assertDatabaseHas('document_ingestions', ['conversation_id' => $response->json('conversation_id')]);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/send-message'));
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, 1);
    }

    public function test_first_message_can_disable_the_assistant_until_manually_enabled_in_chat(): void
    {
        $this->receive('bot', '*Asistente Virtual* Hola');
        $guard = app(WhatsAppAutoReplyGuard::class);
        $contact = Contact::query()->where('team_id', $this->team->id)->where('phone', self::PHONE)->sole();
        $this->assertFalse($contact->allowsInboundChatAssistant());
        $contact->pinInboundChatAssistantPrompt('chat:citas_y_ventas');
        Cache::store('array')->flush();
        $this->travel(90)->days();
        $this->assertTrue($guard->isDisabled($this->team->id, self::PHONE));
        $this->assertFalse($guard->isDisabled($this->team->id, '34600000098'));
        $this->receive('still-paused', 'Hola')->assertJsonPath('auto_ai_skipped', 'auto_reply_paused');
        Http::assertNothingSent();
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, 1);

        $owner = $this->team->owner;
        $owner->forceFill(['current_team_id' => $this->team->id])->save();
        $owner->assignRole('admin');
        $this->actingAs($owner)->patchJson('/api/chat/whatsapp-contact-assistant', [
            'phone' => self::PHONE,
            'on' => true,
        ])->assertOk()->assertJsonPath('assistant_contact_enabled', true);
        $this->assertFalse($guard->isDisabled($this->team->id, self::PHONE));
        $this->receive('person', 'Necesito un asistente virtual para mi empresa')->assertJsonPath('registration', true);
        Http::assertSentCount(1);
        $this->receive('new-incident', '*Asistente Virtual* Hola');
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, 2);
    }

    public function test_only_matching_contacts_on_the_affected_team_are_disabled_and_other_data_is_preserved(): void
    {
        $fields = [
            'team_id' => $this->team->id,
            'creator_id' => $this->team->user_id,
            'phone' => self::PHONE,
            'status_id' => 1,
            'data' => (object) ['chat_assistant_prompt_key' => 'chat:citas_y_ventas', 'webdav_uid' => 'keep-me'],
        ];
        $contacts = Contact::factory()->count(2)->create($fields);
        $otherTeam = Team::factory()->create();
        $other = Contact::factory()->create(['team_id' => $otherTeam->id, 'creator_id' => $otherTeam->user_id] + $fields);

        $this->receive('bot', '*Asistente Virtual* Hola');
        foreach ($contacts as $contact)
        {
            $contact->refresh();
            $this->assertFalse($contact->allowsInboundChatAssistant());
            $this->assertNull($contact->inboundChatAssistantPromptKey());
            $this->assertSame('keep-me', $contact->data->webdav_uid);
        }
        $this->assertTrue($other->fresh()->allowsInboundChatAssistant());
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, 1);
    }

    public static function registrationSteps(): array
    {
        return [['name'], ['email']];
    }

    #[DataProvider('registrationSteps')]
    public function test_third_failed_attempt_stops_registration_without_a_third_retry(string $step): void
    {
        $this->outbound(['registration_step' => $step]);
        $this->receive('invalid-1', '???')->assertJsonPath('registration_handoff', false);
        $this->receive('invalid-1', '???')->assertJsonPath('duplicate', true);
        $this->receive('invalid-2', '123')->assertJsonPath('registration_handoff', false);
        Mail::assertNothingQueued();
        $this->receive('invalid-3', '!!!')->assertJsonPath('registration_handoff', true);
        $this->travel(2)->days();
        $this->receive('invalid-4', '???')->assertJsonPath('auto_ai_skipped', 'auto_reply_paused');
        Http::assertSentCount(2);
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, 1);
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, fn ($mail): bool => $mail->reason === WhatsAppPauseReason::RegistrationFailures);
    }

    public function test_progress_resets_failed_attempts_and_another_teams_registration_is_ignored(): void
    {
        $this->outbound(['registration_step' => 'name']);
        $this->receive('first', '???');
        $this->receive('second', '123');
        $this->outbound(['registration_step' => 'email'], '34600000002');
        $this->receive('name', 'Ana Pérez')->assertJsonPath('registration_handoff', false);
        $this->assertSame('email', Conversation::query()->where('from', self::LINE)->latest('id')->first()->metadata['registration_step']);
        $this->outbound(['registration_step' => 'name']);
        $this->receive('third', '???')->assertJsonPath('registration_handoff', false);
        Mail::assertNothingQueued();
    }

    public function test_repeated_exchanges_are_detected_but_repeated_messages_alone_are_not(): void
    {
        $message = 'Seleccioná una de estas opciones';
        $this->inbound($message);
        $this->inbound($message);
        $guard = app(WhatsAppAutoReplyGuard::class);
        $this->assertFalse($guard->shouldSkipAutoReply($this->team->id, $this->inbound($message)));
        $this->outbound();
        $this->inbound($message);
        $this->outbound();
        $this->receive('menu', 'SELECCIONÁ   una de estas opciones')->assertJsonPath('auto_ai_skipped', 'auto_reply_paused');
        Http::assertNothingSent();
        Mail::assertQueued(WhatsAppAutoReplyPaused::class, fn ($mail): bool => $mail->reason === WhatsAppPauseReason::RepeatedExchange);
    }

    public function test_a_manual_reply_from_the_phone_breaks_the_automatic_exchange_pattern(): void
    {
        $message = '¿Me enviás el presupuesto?';
        $this->inbound($message);
        $this->outbound();
        $this->inbound($message);
        $this->outbound(['source' => 'whatsapp_phone']);

        $this->assertFalse(app(WhatsAppAutoReplyGuard::class)->shouldSkipAutoReply($this->team->id, $this->inbound($message)));
        Mail::assertNothingQueued();
    }

    public function test_contact_with_replies_already_disabled_does_not_generate_a_pause_alert(): void
    {
        Contact::factory()->create([
            'team_id' => $this->team->id,
            'creator_id' => $this->team->user_id,
            'user_id' => null,
            'phone' => self::PHONE,
            'status_id' => 1,
            'data' => (object) ['chat_assistant_ai_enabled' => false],
        ]);

        $this->receive('bot', '*Asistente Virtual* Hola');
        $this->assertDatabaseHas('conversations', ['message_sid' => 'bot']);
        $this->assertTrue(app(WhatsAppAutoReplyGuard::class)->isDisabled($this->team->id, self::PHONE));
        Http::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_queue_failure_does_not_resume_the_loop_or_break_the_webhook(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Queue offline'));
        $this->receive('bot', '*Asistente Virtual* Hola')->assertJsonPath('auto_ai_skipped', 'auto_reply_paused');
        $this->receive('repeat', 'Hola')->assertJsonPath('auto_ai_skipped', 'auto_reply_paused');
        Http::assertNothingSent();
    }

    private function receive(string $id, string $body, array $extra = []): TestResponse
    {
        return $this->postJson(route('webhook.whatsapp-local'), $extra + [
            'from' => self::PHONE,
            'to' => self::LINE,
            'body' => $body,
            'id' => $id,
            'team_id' => $this->team->id,
        ])->assertOk();
    }

    private function inbound(string $message): Conversation
    {
        return Conversation::query()->create([
            'from' => self::PHONE,
            'to' => self::LINE,
            'body' => $message,
            'direction' => 'inbound',
        ]);
    }

    private function outbound(array $metadata = [], string $line = self::LINE): void
    {
        Conversation::query()->create([
            'from' => $line,
            'to' => self::PHONE,
            'body' => 'Respuesta',
            'metadata' => $metadata,
            'status' => 'sent',
            'direction' => 'outbound',
        ]);
    }
}
