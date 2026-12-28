<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Conversation;
use App\Models\Module;
use App\Models\Prompt;
use App\Models\Team;
use App\Models\User;
use App\Services\AssistantAutomationRunner;
use App\Support\ChatMessageAvatar;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ModuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SharedWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private Team $workspace;

    private Team $source;

    private User $owner;

    private User $staff;

    private string $number = '34600111222';

    private string $peer = '34600333444';

    private string $mode = 'away';

    private string $since = '2026-12-25T12:00:00.000Z';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);
        $this->owner = User::factory()->create();
        $this->source = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false]);
        $this->source->setSetting('whatsapp_from', $this->number);
        $this->source->setSetting('whatsapp_service_url', 'https://personal.test');
        $this->workspace = Team::factory()->create(['personal_team' => false]);
        $this->workspace->setSetting('whatsapp_from', '34600555666');
        $this->staff = User::factory()->create();
        foreach ([$this->owner, $this->staff] as $user)
        {
            $user->assignRole('collaborator');
            $this->workspace->users()->attach($user->id, ['role' => 'collaborator']);
            $user->forceFill(['current_team_id' => $this->workspace->id])->save();
        }
        foreach ([$this->number => 'Personal history', '34600555666' => 'Company history'] as $to => $text)
        {
            Conversation::query()->create(['channel' => 'whatsapp', 'from' => $this->peer, 'to' => (string) $to, 'body' => $text, 'direction' => 'inbound',
                'status' => 'received', 'metadata' => ['whatsapp_absence' => $this->source->id.':'.$this->since]]);
        }
    }

    private function share(): void
    {
        Http::fake(['personal.test/status*availability=1' => fn () => Http::response([
            'status' => 'connected', 'number' => $this->number, 'availability' => $this->mode, 'info_updated_at' => $this->since,
        ])]);
        $this->owner->switchTeam($this->source);
        $this->actingAs($this->owner)->put(route('team-settings.chat.whatsapp-share', [$this->source, $this->workspace, $this->number]))
            ->assertRedirect(route('team-settings.edit', [$this->source, 'chat']));
    }

    public function test_only_current_absence_threads_are_visible_with_history_and_direct_access_expires(): void
    {
        $this->source->setSetting('whatsapp_share_always', '0');
        $this->share();
        foreach ([$this->peer, '34600777888'] as $from)
        {
            Conversation::query()->create(['channel' => 'whatsapp', 'direction' => 'inbound', 'from' => $from,
                'to' => $this->number, 'body' => 'Earlier message', 'status' => 'read']);
        }
        $args = [$this->workspace, $this->source, $this->number];
        $url = route('api.chat.shared.show', [...$args, $this->peer]);
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'messages');
        $this->getJson(route('api.chat.shared.show', [...$args, '34600777888']))->assertNotFound();
        $list = route('api.chat.whatsapp-list', ['include_shared' => 1]);
        $this->getJson($list)->assertJsonCount(2, 'contacts');
        $this->since = '2026-12-25T13:00:00.000Z';
        foreach (['away', 'unknown', 'available', 'prompt', 'funnel'] as $mode)
        {
            $this->mode = $mode;
            $this->getJson($list)->assertJsonCount(1, 'contacts');
            $this->getJson($url)->assertNotFound();
            $this->postJson($url, ['message' => 'Blocked', 'client_message_id' => (string) \Illuminate\Support\Str::uuid()])->assertNotFound();
        }
    }

    public function test_profile_routes_only_choose_unique_active_source_team_options(): void
    {
        $this->seed(ModuleSeeder::class);
        $runner = app(AssistantAutomationRunner::class);
        foreach ([$this->source, $this->workspace] as $team)
        {
            Prompt::withoutGlobalScope('team')->create([
                'team_id' => $team->id, 'module_id' => Module::where('key', 'chat')->firstOrFail()->id,
                'section_key' => 'sales'.$team->id, 'section_label' => 'Ventas', 'prompt_instruction' => 'Hello',
                'is_active' => true, 'order' => 0,
            ]);
        }
        $this->assertSame(['prompt_key' => 'chat:sales'.$this->source->id], $runner->whatsAppProfileRoute($this->source, ['prompt' => 'ventas']));
        $attributes = ['team_id' => $this->source->id, 'name' => 'Alta', 'channels' => ['whatsapp' => true]];
        Automation::factory()->funnel()->inactive()->create($attributes);
        Automation::factory()->funnel()->create(['channels' => ['chat' => true]] + $attributes);
        $this->assertSame([], $runner->whatsAppProfileRoute($this->source, ['funnel' => 'Alta']));
        $flow = Automation::factory()->funnel()->create($attributes);
        $this->assertSame(['automation_id' => $flow->id], $runner->whatsAppProfileRoute($this->source, ['funnel' => 'ALTA']));
        Automation::factory()->funnel()->create($attributes);
        $this->assertSame([], $runner->whatsAppProfileRoute($this->source, ['funnel' => 'Alta']));
    }

    public function test_receiving_admin_sees_shared_number_owner_and_live_status_until_revoked(): void
    {
        $this->share();
        $this->workspace->users()->updateExistingPivot($this->staff->id, ['role' => 'admin']);
        $settings = route('team-settings.edit', [$this->workspace, 'chat']);
        $args = [$this->workspace, $this->source, $this->number];
        $status = route('chat.shared.status', $args);
        $this->actingAs($this->staff)->get($settings)->assertOk()
            ->assertSee('Compartidos conmigo')->assertSee($this->source->name)
            ->assertSee($this->owner->name)->assertSee('+'.$this->number)
            ->assertDontSee('href="'.route('chat.shared.show', $args).'"', false)->assertSee($status, false)
            ->assertDontSee('<span class="badge bg-label-secondary">'.e($this->workspace->name).'</span>', false);
        Http::fake(['personal.test/status*' => Http::sequence()
            ->push(['status' => 'connected', 'number' => $this->number])
            ->push(['status' => 'connected', 'number' => '34600555666'])
            ->pushStatus(503)]);
        $this->getJson($status)->assertExactJson(['connected' => true]);
        $this->getJson($status)->assertExactJson(['connected' => false]);
        $this->getJson($status)->assertExactJson(['connected' => null]);
        $this->source->whatsappTargets()->detach($this->workspace);
        $this->get($settings)->assertOk()->assertDontSee('+'.$this->number);
        $this->getJson($status)->assertNotFound();
        Http::assertSentCount(3);
    }

    public function test_only_source_owner_can_share_from_chat_settings_with_an_eligible_team(): void
    {
        $this->owner->switchTeam($this->source);
        $settings = route('team-settings.edit', [$this->source, 'chat']);
        $share = route('team-settings.chat.whatsapp-share', [$this->source, $this->workspace, $this->number]);
        $this->actingAs($this->owner)->get($settings)->assertOk()->assertSee($share, false);
        $this->putJson(route('team-settings.chat.whatsapp-share', [$this->source, $this->source, $this->number]))->assertForbidden();
        $this->putJson(route('team-settings.chat.whatsapp-share', [$this->source, $this->workspace, '123']))->assertStatus(409);
        $this->workspace->users()->updateExistingPivot($this->owner->id, ['role' => 'client']);
        $this->putJson($share)->assertForbidden();
        $this->source->users()->attach($this->staff->id, ['role' => 'admin']);
        $this->staff->switchTeam($this->source);
        $this->actingAs($this->staff)->putJson($share)->assertForbidden();
        $this->assertDatabaseCount('team_whatsapp_shares', 0);
    }

    public function test_source_team_blacklist_hides_shared_threads_from_the_destination_inbox(): void
    {
        $visiblePeer = '34600777888';
        Conversation::query()->create([
            'channel' => 'whatsapp', 'direction' => 'inbound', 'from' => $visiblePeer,
            'to' => $this->number, 'body' => 'Visible shared history', 'status' => 'read',
        ]);
        $this->source->setSetting('assistant_whatsapp_blacklist_numbers', $this->peer);
        $this->share();
        $args = [$this->workspace->id, $this->source->id, $this->number, $this->peer];
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $contacts = collect($this->getJson(route('api.chat.whatsapp-list', ['include_shared' => 1]))->assertOk()->json('contacts'));
        $this->assertNotNull($contacts->first(fn (array $contact): bool => ($contact['from'] ?? null) === $visiblePeer && ($contact['shared_number'] ?? null) === $this->number));
        $this->assertNull($contacts->first(fn (array $contact): bool => ($contact['from'] ?? null) === $this->peer && ($contact['shared_number'] ?? null) === $this->number));
        $this->assertNotNull($contacts->first(fn (array $contact): bool => ($contact['from'] ?? null) === $this->peer && empty($contact['shared_number'])));
        $this->getJson(route('api.chat.shared.show', $args))->assertNotFound();
        $this->postJson(route('api.chat.shared.reply', $args), [
            'message' => 'Blocked',
            'client_message_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertNotFound();
        $this->actingAs($this->staff)->get(route('chat.shared.show', $args))->assertNotFound();
        $this->actingAs($this->staff)->get(route('chat.index'))->assertOk()
            ->assertDontSee(route('chat.shared.show', $args), false)
            ->assertSee(route('chat.shared.show', [$this->workspace->id, $this->source->id, $this->number, $visiblePeer]), false);

        $this->source->setSetting('assistant_whatsapp_blacklist_numbers', '');
        $this->workspace->setSetting('assistant_whatsapp_blacklist_numbers', $this->peer);
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $contacts = collect($this->getJson(route('api.chat.whatsapp-list', ['include_shared' => 1]))->assertOk()->json('contacts'));
        $this->assertNotNull($contacts->first(fn (array $contact): bool => ($contact['from'] ?? null) === $this->peer && ($contact['shared_number'] ?? null) === $this->number));
        $this->assertNull($contacts->first(fn (array $contact): bool => ($contact['from'] ?? null) === $this->peer && empty($contact['shared_number'])));
        $this->getJson(route('api.chat.shared.show', $args))->assertOk();
        $this->actingAs($this->staff)->get(route('chat.shared.show', $args))->assertOk();
    }

    public function test_share_always_is_on_by_default_and_shows_threads_without_ausente(): void
    {
        $this->mode = 'unknown';
        $this->share();
        Conversation::query()->create([
            'channel' => 'whatsapp', 'direction' => 'inbound', 'from' => '34600777888',
            'to' => $this->number, 'body' => 'Untagged history', 'status' => 'read',
        ]);
        $this->owner->switchTeam($this->source);
        $html = $this->actingAs($this->owner)->get(route('team-settings.edit', [$this->source, 'chat']))->assertOk()
            ->assertSee('Compartir siempre, sin esperar Ausente')
            ->getContent();
        $this->assertMatchesRegularExpression('/id="whatsapp_share_always"[^>]*checked/', $html);
        $this->assertTrue($this->source->fresh()->sharesWhatsAppAlways());
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $list = route('api.chat.whatsapp-list', ['include_shared' => 1]);
        $this->getJson($list)->assertOk()->assertJsonCount(3, 'contacts')
            ->assertJsonFragment(['from' => $this->peer, 'shared_number' => $this->number])
            ->assertJsonFragment(['from' => '34600777888', 'shared_number' => $this->number]);
        $this->getJson(route('api.chat.shared.show', [$this->workspace, $this->source, $this->number, '34600777888']))
            ->assertOk()->assertJsonFragment(['body' => 'Untagged history']);
    }

    public function test_only_the_source_owner_can_require_ausente_before_sharing_threads(): void
    {
        $this->share();
        $url = route('team-settings.chat.whatsapp-share-always', $this->source);
        $this->actingAs($this->staff)->postJson($url, ['always' => 0])->assertForbidden();
        $this->owner->switchTeam($this->source);
        $this->actingAs($this->owner)->post($url, ['always' => 0])
            ->assertRedirect(route('team-settings.edit', [$this->source, 'chat']));
        $this->assertFalse($this->source->fresh()->sharesWhatsAppAlways());
        $this->mode = 'unknown';
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $this->getJson(route('api.chat.whatsapp-list', ['include_shared' => 1]))->assertOk()->assertJsonCount(1, 'contacts');
        $this->getJson(route('api.chat.shared.show', [$this->workspace, $this->source, $this->number, $this->peer]))->assertNotFound();
        $this->actingAs($this->owner)->post($url, ['always' => 1])->assertRedirect();
        $this->assertTrue($this->source->fresh()->sharesWhatsAppAlways());
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $this->getJson(route('api.chat.shared.show', [$this->workspace, $this->source, $this->number, $this->peer]))->assertOk();
    }

    public function test_only_the_selected_workspace_can_read_and_reply_until_revoked(): void
    {
        $args = [$this->workspace->id, $this->source->id, $this->number, $this->peer];
        $show = route('chat.shared.show', $args);
        $reply = route('chat.shared.reply', $args);
        $this->actingAs($this->staff)->get($show)->assertNotFound();
        $this->share();
        $this->get(route('team-settings.edit', [$this->source, 'chat']))->assertOk()
            ->assertSee('Dejar de compartir')->assertDontSee('>Compartido</span>', false);
        $this->actingAs($this->staff)->get(route('chat.index'))->assertOk()
            ->assertSee(route('chat.shared.show', array_slice($args, 0, 3)), false)->assertDontSee('WhatsApp compartidos');
        $this->get($show)->assertOk()->assertSee('id="chat-list-whatsapp"', false)
            ->assertSeeInOrder(['id="chat-history-body"', 'Personal history', 'action="'.$reply.'"'], false);
        $this->getJson($show)->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.body', 'Personal history');
        $this->post($reply, ['message' => ''])->assertSessionHasErrors('message');
        Http::fake([
            'personal.test/status*' => Http::response(['status' => 'connected', 'number' => $this->number]),
            'personal.test/send-message' => Http::response(['id' => 'shared-reply']),
        ]);
        $this->post($reply, ['message' => 'Hello'])->assertRedirect($show);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://personal.test/send-message'
            && $request['team_id'] === $this->source->id && $request['to'] === $this->peer);
        $this->assertDatabaseHas('conversations', ['from' => $this->number, 'to' => $this->peer, 'user_id' => $this->staff->id, 'body' => 'Hello']);
        $other = Team::factory()->create(['user_id' => $this->staff->id, 'personal_team' => false]);
        $other->users()->attach($this->owner->id, ['role' => 'collaborator']);
        $this->staff->switchTeam($other);
        $this->getJson($show)->assertForbidden();
        $this->get(route('chat.shared.show', [$other->id, ...array_slice($args, 1)]))->assertNotFound();
        $this->actingAs($this->owner)->delete(route('team-settings.chat.whatsapp-revoke', [$this->source, $this->workspace]))->assertRedirect();
        $this->staff->switchTeam($this->workspace);
        $this->actingAs($this->staff)->get($show)->assertNotFound();
        $this->post($reply, ['message' => 'Blocked'])->assertNotFound();
    }

    public function test_shared_selector_reads_and_changes_only_the_source_team_contact_as_a_manager(): void
    {
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class, ModuleSeeder::class]);
        $contacts = [];
        foreach (['source' => $this->source, 'workspace' => $this->workspace] as $key => $team)
        {
            $contacts[$key] = Contact::factory()->create([
                'team_id' => $team->id, 'phone' => $this->peer,
                'status_id' => ContactStatus::where('name', 'Lead')->firstOrFail()->id,
                'creator_id' => $this->owner->id, 'responsible_id' => $this->owner->id,
            ]);
            Prompt::withoutGlobalScope('team')->create([
                'team_id' => $team->id, 'module_id' => Module::where('key', 'chat')->firstOrFail()->id,
                'section_key' => $key, 'section_label' => $key, 'prompt_instruction' => 'Hello',
                'is_active' => true, 'order' => 0,
            ]);
        }
        $this->share();
        $this->owner->switchTeam($this->workspace);
        $args = [$this->workspace, $this->source, $this->number, $this->peer];
        $show = route('api.chat.shared.show', $args);
        $update = route('api.chat.shared.assistant', $args);
        $payload = ['phone' => $this->peer, 'prompt_key' => 'chat:source', 'on' => true];
        $webShow = route('chat.shared.show', $args);
        $webUpdate = route('chat.shared.assistant', $args);
        $this->actingAs($this->staff)->get($webShow)->assertOk()->assertDontSee('id="chat-contact-prompt"', false);
        $this->patchJson($webUpdate, $payload)->assertForbidden();
        $html = $this->actingAs($this->owner)->get($webShow)->assertOk()
            ->assertSee('data-prompt-url="'.$webUpdate.'"', false)->getContent();
        $this->assertSame(1, preg_match('/<select id="chat-contact-prompt".*?<\/select>/s', $html, $picker));
        $this->assertStringContainsString('value="chat:source"', $picker[0]);
        $this->assertStringNotContainsString('value="chat:workspace"', $picker[0]);
        $this->patchJson($webUpdate, ['prompt_key' => 'chat:workspace'] + $payload)->assertUnprocessable();
        $this->patchJson($webUpdate, $payload)->assertOk();
        $this->assertMatchesRegularExpression('/value="chat:source"\s+selected/', $this->get($webShow)->assertOk()->getContent());
        $this->assertNull($contacts['workspace']->refresh()->inboundChatAssistantPromptKey());
        $this->patchJson($webUpdate, ['prompt_key' => ''] + $payload)->assertOk();
        $this->assertNull($contacts['source']->refresh()->inboundChatAssistantPromptKey());
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $this->getJson($show)->assertOk()->assertJsonPath('thread_assistant', null);
        $this->patchJson($update, $payload)->assertForbidden();
        \Laravel\Sanctum\Sanctum::actingAs($this->owner);
        $this->getJson($show)->assertOk()->assertJsonPath('thread_assistant.assistant_toggle_available', true)
            ->assertJsonFragment(['key' => 'chat:source'])->assertJsonMissing(['key' => 'chat:workspace']);
        $this->patchJson($update, ['prompt_key' => 'chat:workspace'] + $payload)->assertUnprocessable();
        $this->patchJson($update, $payload)->assertOk();
        $this->getJson($show)->assertJsonPath('thread_assistant.prompt_key', 'chat:source');
        $this->assertSame('chat:source', $contacts['source']->refresh()->inboundChatAssistantPromptKey());
        $this->assertNull($contacts['workspace']->refresh()->inboundChatAssistantPromptKey());
        $this->patchJson($update, ['phone' => $this->peer, 'on' => false, 'prompt_key' => ''])->assertOk();
        $this->assertFalse($contacts['source']->refresh()->allowsInboundChatAssistant());
        $this->source->whatsappTargets()->detach($this->workspace);
        $this->patchJson($update, $payload)->assertNotFound();
    }

    public function test_assistant_lists_shared_threads_and_replies_only_from_the_granted_number(): void
    {
        $this->share();
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $args = [$this->workspace->id, $this->source->id, $this->number, $this->peer];
        $url = route('api.chat.shared.show', $args);
        $this->getJson(route('api.chat.whatsapp-list'))->assertOk()->assertJsonCount(1, 'contacts');
        $this->getJson(route('api.chat.whatsapp-list', ['include_shared' => 1]))
            ->assertOk()->assertJsonCount(2, 'contacts')
            ->assertJsonFragment([
                'shared_line' => implode('-', array_slice($args, 0, 3)),
                'shared_number' => $this->number,
                'shared_team_name' => $this->source->name,
            ]);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'messages')
            ->assertJsonPath('shared_team_name', $this->source->name)
            ->assertJsonPath('messages.0.body', 'Personal history')->assertJsonPath('whatsapp_session.allow_override', false)
            ->assertJsonPath('messages.0.sender_avatar', null);
        Http::fake([
            'personal.test/status*' => Http::response(['status' => 'connected', 'number' => $this->number]),
            'personal.test/send-message' => Http::response(['id' => 'shared-api-reply']),
        ]);
        $payload = ['message' => 'Hello', 'client_message_id' => (string) \Illuminate\Support\Str::uuid()];
        $this->postJson($url, ['client_message_id' => 'invalid'] + $payload)->assertUnprocessable();
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('success', true);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('success', true);
        $this->getJson($url)->assertJsonCount(2, 'messages')->assertJsonPath('messages.1.client_message_id', $payload['client_message_id'])
            ->assertJsonPath('messages.1.from_assistant', false)
            ->assertJsonPath('messages.1.sender_name', $this->staff->name)
            ->assertJsonPath('messages.1.sender_avatar.initials', ChatMessageAvatar::initialsFromName((string) $this->staff->name));
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->url() === 'https://personal.test/send-message'));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://personal.test/send-message'
            && $request['team_id'] === $this->source->id && $request['to'] === $this->peer);
        $this->source->whatsappTargets()->detach($this->workspace);
        $this->getJson($url)->assertNotFound();
        $this->postJson($url, ['message' => 'Blocked'])->assertNotFound();
    }

    public function test_shared_thread_shows_the_replying_agent_avatar_and_the_assistant_robot(): void
    {
        $this->share();
        Conversation::query()->create([
            'channel' => 'whatsapp', 'direction' => 'outbound', 'from' => $this->number,
            'to' => $this->peer, 'body' => 'Assistant reply', 'user_id' => null,
        ]);
        Conversation::query()->create([
            'channel' => 'whatsapp', 'direction' => 'outbound', 'from' => $this->number,
            'to' => $this->peer, 'body' => 'Owner reply', 'user_id' => $this->owner->id,
        ]);
        $this->owner->forceFill(['profile_photo_path' => 'profile-photos/owner.jpg'])->save();
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $response = $this->getJson(route('api.chat.shared.show', [$this->workspace, $this->source, $this->number, $this->peer]))
            ->assertOk()
            ->assertJsonPath('messages.1.from_assistant', true)
            ->assertJsonPath('messages.1.sender_avatar.icon', 'robot')
            ->assertJsonPath('messages.2.from_assistant', false)
            ->assertJsonPath('messages.2.sender_name', $this->owner->name)
            ->assertJsonPath('messages.2.sender_avatar.initials', ChatMessageAvatar::initialsFromName((string) $this->owner->name));
        $this->assertNotEmpty($response->json('messages.2.sender_avatar.photo_url'));
    }

    public function test_failed_text_can_be_retried_without_a_false_confirmation(): void
    {
        $this->share();
        \Laravel\Sanctum\Sanctum::actingAs($this->staff);
        $url = route('api.chat.shared.show', [$this->workspace, $this->source, $this->number, $this->peer]);
        $payload = ['message' => 'Retry me', 'client_message_id' => (string) \Illuminate\Support\Str::uuid()];
        Http::fake([
            'personal.test/status*' => Http::response(['status' => 'connected', 'number' => $this->number]),
            'personal.test/send-message' => Http::sequence()->push(['success' => false])->push(['id' => 'retry-ok']),
        ]);
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->assertDatabaseMissing('conversations', ['body' => 'Retry me']);
        $this->postJson($url, $payload)->assertOk();
        $this->getJson($url)->assertJsonCount(2, 'messages')->assertJsonFragment(['client_message_id' => $payload['client_message_id']]);
    }

    public function test_sidebar_keeps_the_same_peer_separate_per_line_and_refreshes_the_latest_preview(): void
    {
        $this->share();
        $url = route('chat.shared.show', [$this->workspace, $this->source, $this->number, $this->peer]);
        $this->actingAs($this->staff)->get(route('chat.index'))->assertOk()
            ->assertSee($url, false)->assertSee('Personal history')->assertSee('Company history');
        $this->travel(1)->minute();
        Conversation::query()->create([
            'channel' => 'whatsapp', 'direction' => 'outbound', 'from' => $this->number,
            'to' => $this->peer, 'body' => 'New <reply>',
        ]);
        $this->getJson(route('chat.list'))->assertOk()->assertJsonCount(2, 'contacts')
            ->assertJsonPath('contacts.0.shared_url', $url)
            ->assertJsonPath('contacts.0.last_message', 'New <reply>')
            ->assertJsonPath('contacts.1.last_message', 'Company history');
        $this->get(route('chat.index'))->assertSeeInOrder(['id="chat-list-whatsapp"', $url, 'New &lt;reply&gt;', 'Company history'], false);
        $this->source->whatsappTargets()->detach($this->workspace);
        $this->getJson(route('chat.list'))->assertOk()->assertJsonCount(1, 'contacts')->assertJsonMissingPath('contacts.0.shared_url');
    }

    public function test_shared_contact_uses_the_normal_inbox_identity_and_avatar_beyond_the_first_five_threads(): void
    {
        Storage::fake('public');
        $path = 'whatsapp/avatars/'.$this->source->id.'/'.$this->peer.'.jpg';
        Storage::disk('public')->put($path, 'avatar');
        User::factory()->create(['phone' => $this->peer, 'name' => 'Shared Contact']);
        $this->share();
        $this->travel(1)->minute();
        foreach (range(1, 6) as $i)
        {
            Conversation::query()->create([
                'channel' => 'whatsapp', 'direction' => 'inbound', 'from' => '3460077788'.$i,
                'to' => $this->number, 'body' => 'Recent message', 'status' => 'received',
                'metadata' => ['whatsapp_absence' => $this->source->id.':'.$this->since],
            ]);
        }
        $url = route('chat.shared.show', [$this->workspace, $this->source, $this->number, $this->peer]);
        $this->actingAs($this->staff)->get($url)->assertOk()
            ->assertSeeInOrder(['id="chat-list-whatsapp"', $url, $path, 'Shared Contact', 'chat-history-header', $path, 'Shared Contact'], false);
        $page = $this->getJson(route('chat.list', ['limit' => 2, 'offset' => 6]))->assertOk()
            ->assertJsonPath('total', 8)->json('contacts');
        $row = collect($page)->firstWhere('shared_url', $url);
        $this->assertSame('Shared Contact', $row['user_name']);
        $this->assertStringContainsString($path, $row['user_photo']);
    }

    public function test_clients_cannot_read_or_reply_and_an_unlinked_inbox_stays_empty(): void
    {
        $this->share();
        $this->workspace->removeSetting('whatsapp_from');
        $this->actingAs($this->staff)->getJson(route('chat.messages', $this->peer))
            ->assertOk()->assertJsonCount(0, 'messages');
        $this->workspace->users()->updateExistingPivot($this->staff->id, ['role' => 'client']);
        $args = [$this->workspace->id, $this->source->id, $this->number, $this->peer];
        $this->getJson(route('chat.shared.show', $args))->assertForbidden();
        $this->postJson(route('chat.shared.reply', $args), ['message' => 'Blocked'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_wrong_session_never_falls_back_to_the_work_line(): void
    {
        $this->share();
        Http::fake(['personal.test/status*' => Http::response(['status' => 'connected', 'number' => '34600555666'])]);
        $args = [$this->workspace->id, $this->source->id, $this->number, $this->peer];
        $this->actingAs($this->staff)->post(route('chat.shared.reply', $args), ['message' => 'Blocked'])
            ->assertSessionHasErrors('message');
        Http::assertSentCount(1);
        $this->assertDatabaseMissing('conversations', ['body' => 'Blocked']);
    }

    public function test_sharing_does_not_follow_a_replaced_line_or_departing_owner(): void
    {
        $this->share();
        $args = [$this->workspace->id, $this->source->id, $this->number, $this->peer];
        $this->source->setSetting('whatsapp_from', '34600777888');
        $this->actingAs($this->staff)->get(route('chat.shared.show', $args))->assertNotFound();
        $this->source->setSetting('whatsapp_from', $this->number);
        $this->workspace->users()->detach($this->owner->id);
        $this->get(route('chat.shared.show', $args))->assertNotFound();
        Http::assertNothingSent();
    }
}
