<?php

namespace Tests\Feature;

use App\Jobs\FetchWhatsAppProfilePhotoJob;
use App\Models\AgentConversation;
use App\Models\AgentConversationMessage;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Conversation;
use App\Models\Module;
use App\Models\Prompt;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\McpClientDiscount;
use App\Services\TeamInboundAssistantPolicy;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ModuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApiChatWhatsAppSanctumTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        McpClientDiscount::freeze(null);

        parent::tearDown();
    }

    public function test_whatsapp_list_requires_authentication(): void
    {
        $this->getJson('/api/chat/whatsapp-list')->assertStatus(401);
    }

    public function test_whatsapp_messages_requires_authentication(): void
    {
        $this->getJson('/api/chat/whatsapp-messages/34111222333')->assertStatus(401);
    }

    public function test_whatsapp_list_returns_json_when_authenticated(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Storage::fake('public');
        Bus::fake([FetchWhatsAppProfilePhotoJob::class]);
        Config::set('whatsapp.driver', 'local');
        Config::set('whatsapp.local.base_url', 'http://localhost:3000');
        Config::set('queue.default', 'database');
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $clientPhone = '34600111222';
        Conversation::create([
            'message_sid' => 'SM_api_chat_list_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => $teamWa,
            'body' => 'Hola mundo',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        Http::fake([
            '*' => Http::response(['pictures' => []], 200),
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list');

        $response->assertOk();
        $response->assertJsonStructure(['contacts']);
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/profile-pictures'));
        Bus::assertDispatched(FetchWhatsAppProfilePhotoJob::class, fn (FetchWhatsAppProfilePhotoJob $job): bool => $job->teamId === (int) $team->id && $job->phone === $clientPhone);
        $contacts = $response->json('contacts');
        $this->assertNotEmpty($contacts);
        $first = $contacts[0];
        $this->assertSame(preg_replace('/[^0-9]/', '', $clientPhone), $first['from']);
        $this->assertArrayHasKey('last_message', $first);
        $this->assertArrayHasKey('last_message_time', $first);
        $this->assertArrayHasKey('unread_count', $first);
        $this->assertArrayHasKey('assistant_toggle_available', $first);
        $this->assertArrayHasKey('assistant_inbound_enabled', $first);
    }

    public function test_whatsapp_list_returns_stored_whatsapp_profile_photo(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Storage::fake('public');
        Bus::fake([FetchWhatsAppProfilePhotoJob::class]);
        Config::set('whatsapp.driver', 'local');
        Config::set('whatsapp.local.base_url', 'http://localhost:3000');
        Http::fake([
            '*' => Http::response(['pictures' => []], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $clientPhone = '34600111222';
        Storage::disk('public')->put('whatsapp/avatars/'.$team->id.'/'.$clientPhone.'.jpg', 'avatar');
        Conversation::create([
            'message_sid' => 'SM_api_chat_list_photo_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => $teamWa,
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list');

        $response->assertOk();
        $first = $response->json('contacts.0');
        $this->assertIsArray($first);
        $this->assertStringContainsString('whatsapp/avatars/'.$team->id.'/'.$clientPhone.'.jpg', (string) $first['user_photo']);
        Bus::assertNotDispatched(FetchWhatsAppProfilePhotoJob::class);
    }

    public function test_whatsapp_messages_returns_messages_when_authenticated(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $clientPhone = '34600333444';
        Conversation::create([
            'message_sid' => 'SM_api_chat_msg_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => $teamWa,
            'body' => 'First',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/'.$clientPhone);

        $response->assertOk();
        $response->assertJsonStructure([
            'messages',
            'thread_assistant' => [
                'contact_id',
                'assistant_inbound_enabled',
                'assistant_toggle_available',
                'prompt_key',
                'default_prompt_key',
                'prompts',
            ],
        ]);
        $this->assertCount(1, $response->json('messages'));
        $this->assertSame('First', $response->json('messages.0.body'));
        $this->assertFalse($response->json('messages.0.transcribed_audio'));
        $this->assertFalse($response->json('messages.0.from_assistant'));
        $this->assertFalse($response->json('thread_assistant.assistant_toggle_available'));
    }

    public function test_whatsapp_messages_uses_assistant_avatar_for_unattributed_outbound(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $clientPhone = '34600888999';
        Conversation::create([
            'message_sid' => 'SM_api_chat_assistant_out_1',
            'channel' => 'whatsapp',
            'from' => $teamWa,
            'to' => $clientPhone,
            'body' => 'Respuesta automática',
            'status' => 'sent',
            'direction' => 'outbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/'.$clientPhone);

        $response->assertOk();
        $this->assertTrue($response->json('messages.0.from_assistant'));
        $this->assertSame('Asistente', $response->json('messages.0.sender_name'));
        $this->assertSame('robot', $response->json('messages.0.sender_avatar.icon'));
    }

    public function test_whatsapp_messages_exposes_assistant_token_usage(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $clientPhone = '34600888777';
        $body = 'Tenemos más de 10.000 productos.';
        Conversation::create([
            'message_sid' => 'SM_api_chat_assistant_usage_1',
            'channel' => 'whatsapp',
            'from' => $teamWa,
            'to' => $clientPhone,
            'body' => $body,
            'status' => 'sent',
            'direction' => 'outbound',
        ]);

        $conversationId = (string) Str::uuid();
        AgentConversation::create([
            'id' => $conversationId,
            'user_id' => $user->id,
            'team_id' => $team->id,
            'title' => 'WhatsApp '.$clientPhone,
        ]);
        McpClientDiscount::freeze(40);

        AgentConversationMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversationId,
            'user_id' => $user->id,
            'agent' => 'chat_assistant',
            'role' => 'assistant',
            'content' => $body,
            'attachments' => [],
            'tool_calls' => [['name' => 'list_product_catalog'], ['name' => 'search_products']],
            'tool_results' => [],
            'usage' => [
                'prompt_tokens' => 12000,
                'completion_tokens' => 180,
                'total_tokens' => 12180,
            ],
            'meta' => [],
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/'.$clientPhone);

        $response->assertOk();
        $response->assertJsonPath('messages.0.from_assistant', true);
        $response->assertJsonPath('messages.0.usage.prompt_tokens', 72000);
        $response->assertJsonPath('messages.0.usage.completion_tokens', 1080);
        $response->assertJsonPath('messages.0.usage.total_tokens', 73080);
        $response->assertJsonPath('messages.0.usage.tool_calls', 2);
        $this->assertGreaterThan(0, $response->json('messages.0.usage.amount_cents'));
    }

    public function test_whatsapp_messages_reads_token_usage_from_outbound_metadata(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('whatsapp_from', '34999000111');
        Conversation::create([
            'message_sid' => 'SM_api_chat_assistant_usage_meta',
            'channel' => 'whatsapp',
            'from' => '34999000111',
            'to' => '34600888666',
            'body' => 'Dale, te busco el filtro.',
            'status' => 'sent',
            'direction' => 'outbound',
            'metadata' => [
                'token_usage' => [
                    'prompt_tokens' => 800,
                    'completion_tokens' => 40,
                    'total_tokens' => 840,
                    'tool_calls' => 1,
                ],
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken)
            ->getJson('/api/chat/whatsapp-messages/34600888666')
            ->assertOk()
            ->assertJsonPath('messages.0.usage.total_tokens', 8400)
            ->assertJsonPath('messages.0.usage.tool_calls', 1);
    }

    public function test_whatsapp_messages_uses_agent_avatar_for_attributed_outbound(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create(['name' => 'Diego Perez']);
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $clientPhone = '34600999000';
        Conversation::create([
            'message_sid' => 'SM_api_chat_agent_out_1',
            'channel' => 'whatsapp',
            'from' => $teamWa,
            'to' => $clientPhone,
            'body' => 'Perfecto!',
            'status' => 'sent',
            'direction' => 'outbound',
            'user_id' => $user->id,
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/'.$clientPhone);

        $response->assertOk();
        $this->assertFalse($response->json('messages.0.from_assistant'));
        $this->assertSame('Diego Perez', $response->json('messages.0.sender_name'));
        $this->assertSame('DP', $response->json('messages.0.sender_avatar.initials'));
    }

    public function test_whatsapp_messages_marks_transcribed_audio(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $clientPhone = '34600777888';
        Conversation::create([
            'message_sid' => 'SM_api_chat_audio_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => $teamWa,
            'body' => '[Audio]: Hola.',
            'status' => 'received',
            'direction' => 'inbound',
            'metadata' => ['TranscribedAudio' => '1'],
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/'.$clientPhone);

        $response->assertOk();
        $this->assertTrue($response->json('messages.0.transcribed_audio'));
        $this->assertSame('[Audio]: Hola.', $response->json('messages.0.body'));
    }

    public function test_whatsapp_contact_assistant_patch_updates_contact_when_crm_exists(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $team->setSetting('assistant_auto_respond', '1');
        $clientPhone = '34600555666';
        $leadId = ContactStatus::where('name', 'Lead')->firstOrFail()->id;
        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'phone' => $clientPhone,
            'status_id' => $leadId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
        Conversation::create([
            'message_sid' => 'SM_api_assistant_toggle_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => $teamWa,
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => $clientPhone,
                'on' => false,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'assistant_inbound_enabled' => false,
                'assistant_contact_enabled' => false,
                'assistant_toggle_available' => true,
            ]);

        $contact->refresh();
        $this->assertFalse($contact->allowsInboundChatAssistant());
        $this->assertNull($contact->inboundChatAssistantPromptKey());
    }

    public function test_whatsapp_contact_assistant_patch_turns_off_every_crm_row_for_the_phone(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $team->setSetting('assistant_auto_respond', '1');
        $clientPhone = '34722372858';
        $leadId = ContactStatus::where('name', 'Lead')->firstOrFail()->id;

        $optedOut = Contact::factory()->create([
            'team_id' => $team->id,
            'phone' => $clientPhone,
            'status_id' => $leadId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'data' => (object) ['chat_assistant_ai_enabled' => false],
        ]);
        $stillOn = Contact::factory()->create([
            'team_id' => $team->id,
            'phone' => $clientPhone,
            'status_id' => $leadId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'data' => (object) ['webdav_uid' => 'keep-me'],
        ]);
        Conversation::create([
            'message_sid' => 'SM_api_assistant_toggle_all_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => $teamWa,
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => $clientPhone,
                'on' => false,
                'prompt_key' => '',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'assistant_contact_enabled' => false,
                'assistant_inbound_enabled' => false,
            ]);

        $this->assertFalse($optedOut->fresh()->allowsInboundChatAssistant());
        $this->assertFalse($stillOn->fresh()->allowsInboundChatAssistant());
        $this->assertSame('keep-me', $stillOn->fresh()->data->webdav_uid ?? null);
        $this->assertFalse(app(TeamInboundAssistantPolicy::class)->allowsWhatsAppAutoReply(
            $team,
            null,
            (int) $team->id,
            $clientPhone,
        ));
    }

    public function test_whatsapp_contact_assistant_patch_pins_prompt_and_none_disables(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class, ModuleSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $team->setSetting('assistant_auto_respond', '1');
        $clientPhone = '34600555777';
        $leadId = ContactStatus::where('name', 'Lead')->firstOrFail()->id;
        $module = Module::query()->where('key', 'chat')->first();
        $this->assertNotNull($module);
        Prompt::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'section_key' => 'citas_y_ventas',
            'section_label' => 'Citas y ventas',
            'prompt_instruction' => 'Reservá citas.',
            'is_active' => true,
            'order' => 0,
        ]);
        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'phone' => $clientPhone,
            'status_id' => $leadId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
        Conversation::create([
            'message_sid' => 'SM_api_assistant_prompt_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => $teamWa,
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => $clientPhone,
                'prompt_key' => 'chat:citas_y_ventas',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'assistant_inbound_enabled' => true,
                'prompt_key' => 'chat:citas_y_ventas',
            ]);

        $contact->refresh();
        $this->assertTrue($contact->allowsInboundChatAssistant());
        $this->assertSame('chat:citas_y_ventas', $contact->inboundChatAssistantPromptKey());

        $thread = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/'.$clientPhone)
            ->assertOk()
            ->assertJsonPath('thread_assistant.prompt_key', 'chat:citas_y_ventas')
            ->assertJsonPath('thread_assistant.assistant_contact_enabled', true);

        $promptKeys = collect($thread->json('thread_assistant.prompts'))->pluck('key');
        $this->assertTrue($promptKeys->contains('chat:citas_y_ventas'));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => $clientPhone,
                'on' => false,
                'prompt_key' => '',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'assistant_inbound_enabled' => false,
                'assistant_contact_enabled' => false,
                'prompt_key' => null,
            ]);

        $contact->refresh();
        $this->assertFalse($contact->allowsInboundChatAssistant());
        $this->assertNull($contact->inboundChatAssistantPromptKey());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => $clientPhone,
                'on' => true,
                'prompt_key' => '',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'assistant_contact_enabled' => true,
                'prompt_key' => null,
            ]);

        $contact->refresh();
        $this->assertTrue($contact->allowsInboundChatAssistant());
        $this->assertNull($contact->inboundChatAssistantPromptKey());
    }

    public function test_whatsapp_contact_assistant_patch_copies_a_catalog_prompt_onto_the_team(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class, ModuleSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        config(['humano_pricing.plan_access_team_ids' => [(int) $team->id]]);
        $team->setSetting('whatsapp_from', '34999000111');
        $team->setSetting('assistant_auto_respond', '1');
        $clientPhone = '34600555999';
        Contact::factory()->create([
            'team_id' => $team->id,
            'phone' => $clientPhone,
            'status_id' => ContactStatus::where('name', 'Lead')->firstOrFail()->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
        Conversation::create([
            'message_sid' => 'SM_api_assistant_catalog_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => '34999000111',
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $this->assertNull(
            Prompt::withoutGlobalScope('team')
                ->forTeam((int) $team->id)
                ->where('section_key', 'humano_assistant')
                ->first(),
        );

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => $clientPhone,
                'prompt_key' => 'products:humano_assistant',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('prompt_key', 'products:humano_assistant');

        $this->assertNotNull(
            Prompt::withoutGlobalScope('team')
                ->forTeam((int) $team->id)
                ->where('section_key', 'humano_assistant')
                ->first(),
        );
    }

    public function test_whatsapp_contact_assistant_patch_does_not_overwrite_another_contact_prompt(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class, ModuleSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $team->setSetting('assistant_auto_respond', '1');
        $leadId = ContactStatus::where('name', 'Lead')->firstOrFail()->id;
        $module = Module::query()->where('key', 'chat')->first();
        $this->assertNotNull($module);
        Prompt::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'section_key' => 'citas_y_ventas',
            'section_label' => 'Citas y ventas',
            'prompt_instruction' => 'Reservá citas.',
            'is_active' => true,
            'order' => 0,
        ]);
        Prompt::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'section_key' => 'campanas',
            'section_label' => 'Campañas',
            'prompt_instruction' => 'Hablá de campañas.',
            'is_active' => true,
            'order' => 1,
        ]);
        $first = Contact::factory()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'phone' => '34600555111',
            'status_id' => $leadId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'data' => (object) [
                'chat_assistant_ai_enabled' => true,
                'chat_assistant_prompt_key' => 'chat:citas_y_ventas',
            ],
        ]);
        $second = Contact::factory()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'phone' => '34600555222',
            'status_id' => $leadId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
        Conversation::create([
            'message_sid' => 'SM_api_assistant_prompt_first',
            'channel' => 'whatsapp',
            'from' => '34600555111',
            'to' => $teamWa,
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);
        Conversation::create([
            'message_sid' => 'SM_api_assistant_prompt_second',
            'channel' => 'whatsapp',
            'from' => '34600555222',
            'to' => $teamWa,
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => '34600555222',
                'prompt_key' => 'chat:campanas',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'prompt_key' => 'chat:campanas',
            ]);

        $first->refresh();
        $second->refresh();
        $this->assertSame('chat:citas_y_ventas', $first->inboundChatAssistantPromptKey());
        $this->assertSame('chat:campanas', $second->inboundChatAssistantPromptKey());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/34600555222')
            ->assertOk()
            ->assertJsonPath('thread_assistant.prompt_key', 'chat:campanas');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/34600555111')
            ->assertOk()
            ->assertJsonPath('thread_assistant.prompt_key', 'chat:citas_y_ventas');
    }

    public function test_whatsapp_contact_assistant_patch_returns_422_without_crm_contact(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $orphanPhone = '34600777888';
        Conversation::create([
            'message_sid' => 'SM_api_no_contact_1',
            'channel' => 'whatsapp',
            'from' => $orphanPhone,
            'to' => $teamWa,
            'body' => 'Sin CRM',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => $orphanPhone,
                'on' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_whatsapp_status_requires_authentication(): void
    {
        $this->getJson('/api/chat/whatsapp-status')->assertStatus(401);
    }

    public function test_whatsapp_status_returns_json_when_authenticated(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $token = $user->createToken('idoneo-assistant-test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-status')
            ->assertOk()
            ->assertJsonStructure([
                'driver',
                'status',
                'number',
                'numberFormatted',
                'teamNumber',
                'teamNumberFormatted',
                'isTeamConnected',
            ]);
    }

    public function test_whatsapp_status_reports_team_connected_for_local_driver(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Config::set('whatsapp.driver', 'local');
        Config::set('whatsapp.local.base_url', 'http://wa.test');

        Http::fake([
            'wa.test/status*' => Http::response(['status' => 'connected', 'number' => '34613194131'], 200),
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $token = $user->createToken('idoneo-assistant-test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-status')
            ->assertOk()
            ->assertJson([
                'status' => 'connected',
                'isTeamConnected' => true,
            ]);

        $this->assertSame('34613194131', $team->fresh()->getWhatsAppFrom());
    }

    public function test_whatsapp_qr_image_requires_authentication(): void
    {
        $this->getJson('/api/chat/whatsapp-qr-image')->assertStatus(401);
    }

    public function test_whatsapp_qr_image_returns_204_when_node_has_no_qr_yet(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Config::set('whatsapp.driver', 'local');
        Config::set('whatsapp.local.base_url', 'http://wa.test');

        Http::fake([
            'wa.test/qr.png*' => Http::response('', 404),
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $token = $user->createToken('idoneo-assistant-test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->get('/api/chat/whatsapp-qr-image')
            ->assertNoContent();
    }

    public function test_whatsapp_qr_image_returns_png_when_node_serves_qr(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Config::set('whatsapp.driver', 'local');
        Config::set('whatsapp.local.base_url', 'http://wa.test');

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $body = str_repeat($png, 40);

        Http::fake([
            'wa.test/qr.png*' => Http::response($body, 200, ['Content-Type' => 'image/png']),
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $token = $user->createToken('idoneo-assistant-test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->get('/api/chat/whatsapp-qr-image')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
    }

    public function test_whatsapp_refresh_qr_requires_authentication(): void
    {
        $this->postJson('/api/chat/whatsapp-refresh-qr')->assertStatus(401);
    }

    /**
     * The thread reports the plan is dormant, but the prompt picker stays usable so the line can be
     * configured before the plan is paid.
     */
    public function test_whatsapp_thread_reports_dormant_plan_without_blocking_prompt_choice(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        config([
            'humano_pricing.require_paid_plan_for_ai' => true,
            'humano_pricing.plan_access_team_ids' => [],
        ]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->forceFill(['created_at' => now()->subHours(49)])->save();
        $team->setSetting(
            \App\Services\Billing\AssistantSubscriptionService::trialStartedSettingKey('assistant'),
            now()->subHours(49)->toIso8601String(),
            ['type' => 'string', 'group' => 'billing'],
        );
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $team->setSetting('assistant_auto_respond', '1');
        $clientPhone = '34600777888';
        $leadId = ContactStatus::where('name', 'Lead')->firstOrFail()->id;
        Contact::factory()->create([
            'team_id' => $team->id,
            'phone' => $clientPhone,
            'status_id' => $leadId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
        Conversation::create([
            'message_sid' => 'SM_api_assistant_lock_1',
            'channel' => 'whatsapp',
            'from' => $clientPhone,
            'to' => $teamWa,
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-messages/'.$clientPhone)
            ->assertOk()
            ->assertJsonPath('thread_assistant.assistant_plan_active', false)
            ->assertJsonPath('thread_assistant.assistant_locked_reason', 'plan')
            ->assertJsonPath('thread_assistant.assistant_toggle_available', true);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/chat/whatsapp-contact-assistant', [
                'phone' => $clientPhone,
                'on' => true,
            ])
            ->assertOk()
            ->assertJsonPath('assistant_locked_reason', 'plan');
    }

    public function test_whatsapp_auto_reply_stays_off_while_the_plan_is_dormant(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        config([
            'humano_pricing.require_paid_plan_for_ai' => true,
            'humano_pricing.plan_access_team_ids' => [],
        ]);

        $team = Team::factory()->create(['created_at' => now()->subHours(49)]);
        $team->setSetting(
            \App\Services\Billing\AssistantSubscriptionService::trialStartedSettingKey('assistant'),
            now()->subHours(49)->toIso8601String(),
            ['type' => 'string', 'group' => 'billing'],
        );
        $team->setSetting('assistant_auto_respond', '1');

        $this->assertFalse(app(TeamInboundAssistantPolicy::class)->allowsWhatsAppAutoReply($team, null));
    }

    public function test_whatsapp_send_does_not_start_registration_for_new_named_contact(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);

        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
            'http://127.0.0.1:3000/send-message' => Http::response(['success' => true, 'id' => 'wa-manual-1'], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('whatsapp_from', '34999000111');
        $clientPhone = '34600111333';
        Contact::factory()->create([
            'team_id' => $team->id,
            'user_id' => null,
            'name' => 'Ana',
            'surname' => 'Pérez',
            'phone' => $clientPhone,
            'email' => null,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'status_id' => 1,
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $payload = ['to' => $clientPhone, 'message' => 'Hola Ana', 'client_message_id' => (string) \Illuminate\Support\Str::uuid()];
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/chat/whatsapp-send', ['workspace_id' => $team->id + 1] + $payload)->assertStatus(409);
        $this->postJson('/api/chat/whatsapp-send', ['workspace_id' => $team->id] + $payload)
            ->assertOk()
            ->assertJsonMissing(['registration' => true]);
        $this->postJson('/api/chat/whatsapp-send', $payload)->assertOk();
        $this->getJson('/api/chat/whatsapp-messages/'.$clientPhone)->assertOk()
            ->assertJsonFragment(['client_message_id' => $payload['client_message_id']]);
        $this->assertCount(1, Http::recorded(fn ($request): bool => str_contains($request->url(), '/send-message')));

        $this->assertDatabaseHas('conversations', [
            'channel' => 'whatsapp',
            'to' => $clientPhone,
            'direction' => 'outbound',
            'body' => 'Hola Ana',
        ]);
        Http::assertSent(function ($request): bool
        {
            return str_contains($request->url(), '/send-message')
                && ($request->data()['body'] ?? '') === 'Hola Ana';
        });
    }

    public function test_whatsapp_send_uploads_attachment_and_keeps_it_on_the_thread(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Storage::fake('public');
        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);

        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
            'http://127.0.0.1:3000/send-media' => Http::response(['success' => true, 'id' => '3EB0FOTO01'], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $team->setSetting('assistant_auto_respond', '0');
        $clientPhone = '34600111222';

        $token = $user->createToken('test')->plainTextToken;
        $file = UploadedFile::fake()->image('foto.jpg', 40, 40);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/chat/whatsapp-send', [
                'to' => $clientPhone,
                'message' => 'Mirá esta foto',
                'attachments' => [$file],
                'accept_closed_window' => 1,
            ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $this->assertDatabaseHas('conversations', [
            'channel' => 'whatsapp',
            'from' => $teamWa,
            'to' => $clientPhone,
            'direction' => 'outbound',
            'body' => 'Mirá esta foto',
        ]);

        $conversation = Conversation::query()
            ->where('to', $clientPhone)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();
        $this->assertNotNull($conversation);
        $this->assertNotEmpty($conversation->media);
        $this->assertStringContainsString('foto.jpg', (string) ($conversation->media[0]['name'] ?? ''));
        $this->assertNotEmpty($conversation->media[0]['url'] ?? null);
        $this->assertSame(1, Conversation::query()->where('direction', 'outbound')->count());
        $this->assertSame('3EB0FOTO01', $conversation->message_sid);
    }

    public function test_whatsapp_send_attachment_does_not_reply_with_document_summary(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Storage::fake('public');
        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);

        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
            'http://127.0.0.1:3000/send-media' => Http::response(['success' => true], 200),
            'http://127.0.0.1:3000/send-message' => Http::response(['success' => true, 'id' => 'wa-doc-reply-1'], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class, \Database\Seeders\SourceSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $teamWa = '34999000111';
        $team->setSetting('whatsapp_from', $teamWa);
        $team->setSetting('assistant_auto_respond', '1');
        $clientPhone = '34600111222';

        $token = $user->createToken('test')->plainTextToken;
        $file = UploadedFile::fake()->image('tarjeta.jpg', 40, 40);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/chat/whatsapp-send', [
                'to' => $clientPhone,
                'message' => '',
                'attachments' => [$file],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(1, Conversation::query()->where('direction', 'outbound')->where('to', $clientPhone)->count());
        $attachment = Conversation::query()
            ->where('to', $clientPhone)
            ->where('direction', 'outbound')
            ->where('metadata->source', 'chat_attachments')
            ->first();
        $this->assertNotNull($attachment);
        $this->assertSame('', (string) $attachment->body);
        $this->assertNotEmpty($attachment->media);
        $this->assertFalse(
            Conversation::query()
                ->where('direction', 'outbound')
                ->where('to', $clientPhone)
                ->get()
                ->contains(fn (Conversation $row): bool => str_contains((string) $row->body, 'Recibi tu documento')),
        );
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/send-message'));
    }

    public function test_whatsapp_send_attachment_failure_is_logged(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Storage::fake('public');
        $logged = [];
        Log::listen(function (\Illuminate\Log\Events\MessageLogged $event) use (&$logged): void
        {
            $logged[] = $event->message;
        });
        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);

        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
            'http://127.0.0.1:3000/send-media' => Http::response(['error' => 'whatsapp timeout'], 500),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('whatsapp_from', '34999000111');

        $token = $user->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/chat/whatsapp-send', [
                'to' => '34600111222',
                'message' => '',
                'attachments' => [UploadedFile::fake()->image('roto.jpg', 40, 40)],
            ])
            ->assertStatus(500)
            ->assertJsonPath('success', false);

        $this->assertContains('Local WhatsApp send-media failed', $logged);
        $this->assertContains('Chat WhatsApp attachment send failed', $logged);
    }

    public function test_whatsapp_send_logs_when_php_rejects_an_oversized_upload(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $logged = [];
        Log::listen(function (\Illuminate\Log\Events\MessageLogged $event) use (&$logged): void
        {
            $logged[] = $event->message;
        });

        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);
        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();
        $user->assignRole('admin');
        $user->ownedTeams()->first()->setSetting('whatsapp_from', '34999000111');

        $oversized = new UploadedFile(
            tempnam(sys_get_temp_dir(), 'wa'),
            'Screenshot.png',
            'image/png',
            UPLOAD_ERR_INI_SIZE,
            true,
        );

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken)
            ->post('/api/chat/whatsapp-send', [
                'to' => '34600111222',
                'message' => '',
                'attachments' => [$oversized],
            ])
            ->assertStatus(413)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'Archivo demasiado pesado.');

        $this->assertContains('Chat WhatsApp upload rejected by PHP', $logged);
    }

    public function test_whatsapp_send_rejects_disallowed_attachment_with_clear_message(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);
        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();
        $user->assignRole('admin');
        $user->ownedTeams()->first()->setSetting('whatsapp_from', '34999000111');

        $this->withHeaders([
            'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ])
            ->post('/api/chat/whatsapp-send', [
                'to' => '34600111222',
                'message' => '',
                'attachments' => [UploadedFile::fake()->create('nota.exe', 20, 'application/octet-stream')],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Documento no permitido.');
    }

    public function test_whatsapp_send_rejects_more_than_one_attachment(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);
        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();
        $user->assignRole('admin');
        $user->ownedTeams()->first()->setSetting('whatsapp_from', '34999000111');

        $this->withHeaders([
            'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ])
            ->post('/api/chat/whatsapp-send', [
                'to' => '34600111222',
                'message' => '',
                'attachments' => [
                    UploadedFile::fake()->image('uno.jpg', 40, 40),
                    UploadedFile::fake()->image('dos.jpg', 40, 40),
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Podés adjuntar un archivo por mensaje.');
    }

    public function test_whatsapp_message_can_be_deleted_for_everyone(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);
        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
            'http://127.0.0.1:3000/delete-message' => Http::response(['success' => true], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('whatsapp_from', '34999000111');

        $conversation = Conversation::create([
            'message_sid' => '3EB0DELETE01',
            'channel' => 'whatsapp',
            'from' => '34999000111',
            'to' => '34600111222',
            'body' => 'borrar esto',
            'status' => 'sent',
            'direction' => 'outbound',
            'user_id' => $user->id,
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ])
            ->deleteJson('/api/chat/whatsapp-message/'.$conversation->id)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('deleted', $conversation->fresh()->status);
        Http::assertSent(function ($request): bool
        {
            return str_contains($request->url(), '/delete-message')
                && ($request->data()['id'] ?? '') === '3EB0DELETE01'
                && ($request->data()['to'] ?? '') === '34600111222';
        });

        $this->withHeaders([
            'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ])
            ->getJson('/api/chat/whatsapp-messages/34600111222')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $conversation->id,
                'status' => 'deleted',
                'body' => '',
                'can_delete' => false,
            ])
            ->assertJsonMissing(['body' => 'borrar esto']);
    }

    public function test_whatsapp_message_without_remote_id_cannot_be_deleted(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);
        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '34999000111'], 200),
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('whatsapp_from', '34999000111');

        $conversation = Conversation::create([
            'message_sid' => 'wa_attach_old',
            'channel' => 'whatsapp',
            'from' => '34999000111',
            'to' => '34600111222',
            'body' => '',
            'status' => 'sent',
            'direction' => 'outbound',
            'user_id' => $user->id,
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ])
            ->deleteJson('/api/chat/whatsapp-message/'.$conversation->id)
            ->assertStatus(422)
            ->assertJsonPath('error', 'Ya no se puede borrar este mensaje en WhatsApp.');
    }
}
