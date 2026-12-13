<?php

namespace Tests\Feature\Api;

use App\Contracts\WhatsAppGateway;
use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Enterprise;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\Module;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\TaskStatus;
use App\Models\TeamSnapshot;
use App\Models\Ticket;
use App\Models\User;
use App\Services\InboxReplyTargetService;
use App\Services\UserResolverService;
use App\Support\WhatsAppDriver;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitGameApiTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return $user;
    }

    public function test_guests_and_non_managers_cannot_read_or_store_company_data(): void
    {
        $this->getJson('/api/growhit-game')->assertUnauthorized();
        $this->patchJson('/api/growhit-game/tasks/1/status')->assertUnauthorized();
        $this->putJson('/api/growhit-game/simulation')->assertUnauthorized();
        $user = $this->manager();
        $member = User::factory()->create(['current_team_id' => $user->current_team_id]);
        $member->assignRole('admin');
        $user->currentTeam->users()->attach($member->id, ['role' => 'employee']);
        $this->withToken($member->createToken('game-test')->plainTextToken);
        $this->getJson('/api/growhit-game')->assertForbidden();
        $this->patchJson('/api/growhit-game/tasks/1/status')->assertForbidden();
        $this->putJson('/api/growhit-game/simulation')->assertForbidden();
    }

    public function test_operations_require_the_same_player_team_and_configured_whatsapp_line(): void
    {
        $base = '/api/growhit-game/operations/';
        $this->getJson($base.'contacts')->assertUnauthorized();
        $user = $this->manager();
        $team = $user->currentTeam;
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $this->getJson($base.'sections/opportunities'.$query)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($base.'projects'.$query)->assertOk()->assertJsonPath('team.id', $team->id);
        $this->getJson($base.'sections/unknown'.$query)->assertNotFound();
        $this->getJson($base.'contacts?gameUser='.$user->id.'&gameTeam=9999')->assertConflict();
        $this->getJson($base.'tickets?gameUser=9999&gameTeam='.$team->id)->assertConflict();
        $module = Module::query()->firstOrCreate(['key' => 'mailer'], ['name' => 'Mailer']);
        $team->modules()->detach($module->id);
        $this->getJson($base.'emails'.$query)->assertOk();
        $this->assertFalse($team->modules()->whereKey($module->id)->exists());
        $this->getJson($base.'whatsapp'.$query)->assertStatus(424);
        $this->postJson($base.'whatsapp/send'.$query, ['confirmed' => true, 'to' => '12345678', 'message' => 'Test'])->assertStatus(424);
        $employee = $this->teammate($user, 'employee');
        Auth::forgetGuards();
        $this->withToken($employee->createToken('game-test')->plainTextToken)
            ->getJson($base.'contacts?gameUser='.$employee->id.'&gameTeam='.$team->id)->assertForbidden();
    }

    public function test_hidden_modules_remain_usable_without_changing_the_team_menu(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $operations = [
            'mailer' => ['emails', 'mailer'],
            'paid_ads' => ['ads', 'sections/integrations'],
            'tickets' => ['tickets'],
            'orders' => ['orders'],
            'products' => ['products'],
        ];
        foreach ($operations as $key => $paths)
        {
            $module = Module::query()->firstOrCreate(['key' => $key], ['name' => $key]);
            $team->modules()->syncWithoutDetaching([$module->id => ['status' => 0]]);
            foreach ($paths as $path)
            {
                $this->getJson('/api/growhit-game/operations/'.$path.$query)->assertOk()->assertJsonStructure(['data']);
            }
            $this->assertDatabaseHas('module_team', ['team_id' => $team->id, 'module_id' => $module->id, 'status' => 0]);
        }
    }

    public function test_enabled_operations_return_lists_without_importing_or_publishing(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        foreach (['mailer', 'paid_ads', 'products', 'orders'] as $key)
        {
            $module = Module::query()->firstOrCreate(['key' => $key], ['name' => $key]);
            $team->modules()->syncWithoutDetaching([$module->id => ['status' => 1]]);
        }
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id.'&page=1&per_page=20';
        foreach (['ads', 'emails', 'mailer', 'contacts', 'orders', 'products', 'services', 'invoices', 'payments', 'hosting',
            'sections/meetings', 'sections/campaigns', 'sections/surveys', 'sections/servers', 'sections/funnels',
            'sections/automations', 'sections/integrations', 'sections/landing', 'sections/posts', 'sections/media', 'sections/multimedia'] as $key)
        {
            $response = $this->getJson('/api/growhit-game/operations/'.$key.$query);
            $this->assertSame(200, $response->status(), $key.': '.substr($response->getContent(), 0, 350));
            $response->assertJsonStructure(['data']);
        }
    }

    public function test_whatsapp_replies_require_a_team_thread_and_explicit_confirmation(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $team->setSetting(WhatsAppDriver::SETTING_KEY, WhatsAppDriver::TWILIO);
        $team->setSetting('whatsapp_from', '34999000111');
        $gateway = $this->createMock(WhatsAppGateway::class);
        $gateway->expects($this->once())->method('sendMessage')->with('34600111222', 'Reply', null, $user->id)->willReturn('ok');
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $thread = Conversation::query()->create([
            'from' => '34600111222', 'to' => '34999000111', 'channel' => 'whatsapp',
            'body' => 'Hello', 'message_sid' => 'growhit-inbound', 'direction' => 'inbound', 'status' => 'received',
        ]);
        $url = '/api/growhit-game/operations/whatsapp';
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $this->getJson($url.$query)->assertOk()->assertJsonPath('contacts.0.last_message', 'Hello');
        $this->assertSame('received', $thread->refresh()->status);
        $this->postJson($url.'/open/34600111222'.$query, ['confirmed' => true])->assertOk()->assertJsonPath('messages.0.body', 'Hello');
        $this->assertSame('read', $thread->refresh()->status);
        $this->app->instance(UserResolverService::class, $this->createMock(UserResolverService::class));
        $send = $url.'/send'.$query;
        $body = ['to' => '34600111222', 'message' => 'Reply', 'confirmed' => true];
        $this->postJson($send, ['confirmed' => false] + $body)->assertUnprocessable();
        $this->postJson($send, ['message' => '/accesos'] + $body)->assertUnprocessable();
        $this->postJson($send, ['to' => '34600333444'] + $body)->assertForbidden();
        $this->postJson($send, $body)->assertOk()->assertJsonPath('success', true);
        $targets = $this->createMock(InboxReplyTargetService::class);
        $targets->method('forWhatsAppThread')->willReturn(['channel' => 'web', 'session_key' => 'web', 'phone' => null]);
        $this->app->instance(InboxReplyTargetService::class, $targets);
        $this->postJson($send, $body)->assertConflict();
    }

    public function test_ticket_replies_require_confirmation_and_cannot_cross_teams(): void
    {
        Mail::fake();
        $other = $this->manager();
        $outside = Ticket::factory()->open()->create(['team_id' => $other->current_team_id, 'user_id' => $other->id]);
        $user = $this->manager();
        $team = $user->currentTeam;
        $module = Module::query()->firstOrCreate(['key' => 'tickets'], ['name' => 'Tickets']);
        $team->modules()->syncWithoutDetaching([$module->id => ['status' => 0]]);
        $ticket = Ticket::factory()->open()->create(['team_id' => $team->id, 'user_id' => $user->id]);
        $url = '/api/growhit-game/operations/tickets';
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $this->getJson($url.$query)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ticket->id);
        $this->getJson($url.'/'.$outside->id.$query)->assertNotFound();
        $reply = $url.'/'.$ticket->id.'/response'.$query;
        $this->postJson($reply, ['message' => 'Test'])->assertUnprocessable();
        $this->postJson($reply, ['message' => 'Note', 'confirmed' => true, 'is_internal_note' => true])->assertUnprocessable();
        $this->assertCount(0, $ticket->responses()->get());
        $this->postJson($reply, ['message' => 'Test', 'confirmed' => true])->assertOk()->assertJsonPath('success', true);
        $this->assertSame('Test', $ticket->responses()->firstOrFail()->message);
        $this->assertFalse($team->fresh()->hasModule('tickets'));
        $ticket->update(['status' => 'closed']);
        $this->postJson($reply, ['message' => 'Late answer', 'confirmed' => true])->assertConflict();
        $this->assertSame(1, $ticket->responses()->count());
    }

    public function test_login_and_logout_with_the_existing_cms_session_api(): void
    {
        $user = $this->manager();
        $this->withoutHeader('Authorization');
        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('userId', $user->id)
            ->assertJsonPath('team.id', $user->current_team_id);
        $this->postJson('/api/auth/logout')->assertOk();
        Auth::forgetGuards();
        $this->getJson('/api/growhit-game')->assertUnauthorized();
    }

    public function test_company_data_and_game_saves_are_scoped_to_the_active_team_and_player(): void
    {
        $other = $this->manager();
        $user = $this->manager();
        $department = EnterpriseDepartment::query()->create(['name' => 'Studio', 'color' => '#bbbbbb']);
        foreach ([$other, $user] as $actor)
        {
            EnterpriseOrganization::query()->create([
                'team_id' => $actor->current_team_id,
                'department_id' => $department->id,
                'name' => 'Planning '.$actor->id,
                'description' => 'Planning',
                'responsible_id' => $actor->id,
                'time_allocation' => '8 hs semanales',
            ]);
        }
        TeamSnapshot::query()->create([
            'team_id' => $user->current_team_id, 'type' => TeamSnapshot::TYPE_GROWHIT_SIMULATION,
            'key' => 'player:'.$other->id, 'payload' => ['private' => true], 'captured_at' => now(),
        ]);
        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('revision', 0)->assertJsonPath('saved', null)
            ->assertJsonCount(1, 'processes')->assertJsonPath('processes.0.name', 'Planning '.$user->id)
            ->assertJsonPath('people.0.id', $user->id)->assertJsonMissingPath('people.0.email');
        $body = [
            'teamId' => $user->current_team_id, 'userId' => $user->id, 'revision' => 0,
            'company' => ['areas' => [['name' => 'Lab', 'color' => '#111111']], 'people' => [], 'clients' => [], 'positions' => []],
        ];
        $url = '/api/growhit-game/simulation';
        $this->putJson($url, [])->assertUnprocessable();
        $invalid = $body;
        $invalid['company']['positions'][] = ['name' => 'Design', 'area' => 0, 'person' => 4, 'hours' => 4];
        $this->putJson($url, $invalid)->assertUnprocessable()->assertJsonValidationErrors('company.positions');
        $this->putJson($url, ['teamId' => $other->current_team_id] + $body)->assertConflict();
        $this->putJson($url, ['userId' => $other->id] + $body)->assertConflict();
        $revision = $this->putJson($url, $body)->assertOk()->json('revision');
        $this->putJson($url, $body)->assertConflict();
        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('saved.areas.0.name', 'Lab')->assertJsonPath('revision', $revision)
            ->assertJsonPath('departments.0.name', 'Studio');

        $this->assertSame(2, EnterpriseOrganization::query()->count());
    }

    private function teammate(User $owner, string $role = 'admin'): User
    {
        $peer = User::factory()->create(['current_team_id' => $owner->current_team_id]);
        $peer->assignRole('admin');
        $owner->currentTeam->users()->attach($peer->id, ['role' => $role]);

        return $peer;
    }

    public function test_presence_is_self_reported_scoped_and_expires(): void
    {
        $url = '/api/growhit-game/presence';
        $this->getJson($url)->assertUnauthorized();
        $owner = $this->manager();
        $peer = $this->teammate($owner);
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $this->patchJson($url, $scope + ['presence' => 'meeting'])->assertUnprocessable();
        $this->patchJson($url, ['teamId' => 9999, 'presence' => 'office'] + $scope)->assertConflict();
        $this->patchJson($url, ['userId' => $peer->id, 'presence' => 'mobile'] + $scope)->assertConflict();
        $this->patchJson($url, ['presence' => 'mobile'] + $scope)->assertOk()
            ->assertJsonFragment(['id' => $owner->id, 'presence' => 'mobile']);
        Auth::forgetGuards();
        $this->withToken($peer->createToken('game-test')->plainTextToken);
        $query = $url.'?teamId='.$owner->current_team_id.'&userId='.$peer->id;
        $this->getJson($query)->assertOk()->assertJsonFragment(['id' => $owner->id, 'presence' => 'mobile']);
        $this->travel(91)->seconds();
        $this->getJson($query)->assertOk()->assertJsonFragment(['id' => $owner->id, 'presence' => 'unknown']);
    }

    public function test_presence_uses_timed_team_events_and_excludes_private_guest_data(): void
    {
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        $this->travelTo(now()->utc()->setTime(10, 0));
        $other = $this->manager();
        $owner = $this->manager();
        $peer = $this->teammate($owner);
        $team = ['team_id' => $owner->current_team_id];
        $person = Contact::factory()->create($team + ['user_id' => $owner->id]);
        $linked = Contact::factory()->create($team + ['email' => $peer->email]);
        $guest = Contact::factory()->create($team + ['name' => 'Ana', 'surname' => 'Gil']);
        $outside = Contact::factory()->create(['team_id' => $other->current_team_id]);
        $person->absences()->create($team + ['absence_date' => today(), 'reason' => 'Private']);
        $event = $team + ['title' => 'Planning', 'start' => now()->subMinutes(10), 'end' => now()->addMinutes(20), 'all_day' => false, 'notes' => 'Private'];
        CalendarEvent::query()->create($event)->guests()->sync([$person->id, $linked->id, $guest->id, $outside->id]);
        foreach ([['all_day' => true], ['end' => now()], ['team_id' => $other->current_team_id]] as $change)
        {
            CalendarEvent::query()->create($change + $event)->guests()->attach($person->id);
        }
        $url = '/api/growhit-game/presence?teamId='.$owner->current_team_id.'&userId='.$owner->id;
        $response = $this->getJson($url)->assertOk()->assertJsonCount(1, 'meetings')
            ->assertJsonPath('meetings.0.title', 'Planning')->assertJsonPath('meetings.0.guests', ['Ana Gil'])
            ->assertJsonFragment(['id' => $owner->id, 'presence' => 'away'])
            ->assertDontSee('Private')->assertDontSee($guest->email);
        $this->assertEqualsCanonicalizing([$owner->id, $peer->id], $response->json('meetings.0.members'));
        $this->travel(20)->minutes();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'meetings');
    }

    public function test_simulated_schedule_only_changes_the_private_save(): void
    {
        $owner = $this->manager();
        $url = '/api/growhit-game/simulation';
        $body = ['userId' => $owner->id, 'teamId' => $owner->current_team_id, 'revision' => 0, 'company' => [
            'areas' => [['name' => 'Lab']], 'clients' => [], 'positions' => [],
            'people' => [['name' => 'Alex', 'presence' => 'mobile']],
            'agenda' => [['title' => 'Plan', 'start' => 540, 'end' => 600, 'members' => [0], 'guests' => []]],
            'cafe' => [[
                'id' => 1, 'version' => 1, 'name' => 'Ideas', 'description' => '', 'archived' => false,
                'messages' => [['author' => 'Alex', 'senderId' => 1, 'text' => 'Private', 'at' => now()->toISOString()]],
            ]],
        ]];
        foreach (['end' => 540, 'members' => [2]] as $key => $value)
        {
            $invalid = $body;
            $invalid['company']['agenda'][0][$key] = $value;
            $this->putJson($url, $invalid)->assertUnprocessable();
        }
        $this->putJson($url, $body)->assertOk();
        $this->getJson('/api/growhit-game')->assertJsonPath('saved.agenda.0.title', 'Plan')
            ->assertJsonPath('saved.cafe.0.messages.0.text', 'Private');
        $this->getJson('/api/growhit-game/cafe?teamId='.$owner->current_team_id.'&userId='.$owner->id)
            ->assertOk()->assertJsonCount(0, 'topics');
        $this->assertSame(0, CalendarEvent::query()->count());
    }

    public function test_cafe_topics_are_shared_with_players_but_separate_from_private_games_and_other_teams(): void
    {
        $url = '/api/growhit-game/cafe';
        $this->getJson($url)->assertUnauthorized();
        $outsider = $this->manager();
        $owner = $this->manager();
        $peer = $this->teammate($owner);
        $employee = $this->teammate($owner, 'employee');
        $scope = $url.'?teamId='.$owner->current_team_id.'&userId=';
        $create = ['action' => 'create', 'name' => 'Ideas', 'description' => 'Share proposals'];
        $this->postJson($scope.$peer->id, $create)->assertConflict();
        $this->postJson($scope.$owner->id, ['action' => 'create', 'name' => '  '])->assertUnprocessable();
        $topic = $this->postJson($scope.$owner->id, $create)->assertOk()->assertJsonPath('version', 1)->json('id');
        $this->postJson($scope.$owner->id, ['name' => 'IDEAS'] + $create)->assertUnprocessable();
        $this->getJson('/api/growhit-game')->assertJsonPath('saved', null);
        Auth::forgetGuards();
        $this->withToken($peer->createToken('game-test')->plainTextToken);
        $this->getJson($scope.$peer->id)->assertJsonPath('topics.0.name', 'Ideas');
        $target = ['topicId' => $topic, 'version' => 1];
        $message = ['action' => 'message', 'text' => 'Hello', 'senderId' => $owner->id];
        $this->postJson($scope.$peer->id, $target + $message)->assertOk()->assertJsonPath('messages.0.senderId', $peer->id);
        $this->postJson($scope.$peer->id, $target + ['action' => 'edit', 'name' => 'Lab'])
            ->assertOk()->assertJsonPath('version', 2)->assertJsonPath('messages.0.text', 'Hello');
        $this->postJson($scope.$peer->id, $target + ['action' => 'archive'])->assertConflict();
        $target['version'] = 2;
        $this->postJson($scope.$peer->id, $target + ['action' => 'archive'])->assertOk()->assertJsonPath('archived', true);
        $target['version'] = 3;
        $this->postJson($scope.$peer->id, $target + $message)->assertConflict();
        $this->postJson($scope.$peer->id, $target + ['action' => 'reopen'])->assertOk()->assertJsonPath('archived', false);
        $this->getJson($scope.$peer->id.'&topicId='.$topic)->assertJsonPath('topics.0.messages.0.text', 'Hello');
        Auth::forgetGuards();
        $this->withToken($employee->createToken('game-test')->plainTextToken)->getJson($scope.$employee->id)->assertForbidden();
        Auth::forgetGuards();
        $other = $url.'?teamId='.$outsider->current_team_id.'&userId='.$outsider->id;
        $this->withToken($outsider->createToken('game-test')->plainTextToken)->getJson($other)->assertJsonCount(0, 'topics');
        $this->getJson($other.'&topicId='.$topic)->assertNotFound();
        $this->postJson($other, $target + $message)->assertNotFound();
    }

    public function test_chat_is_private_and_only_marks_displayed_incoming_messages_as_read(): void
    {
        $url = '/api/growhit-game/chat';
        $owner = $this->manager();
        $peer = $this->teammate($owner);
        $third = $this->teammate($owner);
        $body = ['teamId' => $owner->current_team_id, 'userId' => $owner->id, 'peerId' => $peer->id];
        $this->postJson($url.'?'.http_build_query($body), ['text' => 'First'])->assertOk();
        $this->postJson($url, $body + ['text' => 'Second'])->assertOk();
        $this->getJson('/api/growhit-game')->assertJsonPath('saved', null)->assertJsonMissing(['text' => 'First']);

        Auth::forgetGuards();
        $this->withToken($third->createToken('game-test')->plainTextToken);
        $other = ['teamId' => $owner->current_team_id, 'userId' => $third->id, 'peerId' => $peer->id];
        $this->getJson($url.'?'.http_build_query($other))->assertOk()->assertJsonCount(0, 'messages')
            ->assertJsonMissing(['text' => 'Second']);

        Auth::forgetGuards();
        $this->withToken($peer->createToken('game-test')->plainTextToken);
        $reply = ['teamId' => $owner->current_team_id, 'userId' => $peer->id, 'peerId' => $owner->id];
        $this->getJson($url.'?'.http_build_query($reply))->assertOk()->assertJsonPath('messages.0.senderId', $owner->id)
            ->assertJsonPath('messages.1.text', 'Second')->assertJsonFragment(['unread' => 2]);
        $this->patchJson($url.'?'.http_build_query($reply), ['through' => 1])->assertOk();
        $this->postJson($url, $reply + ['text' => 'Answer'])->assertOk();
        $this->getJson($url.'?'.http_build_query($reply))->assertJsonFragment(['unread' => 1])
            ->assertJsonPath('messages.0.read', true)->assertJsonPath('messages.1.read', false)
            ->assertJsonPath('messages.2.senderId', $peer->id);
        $this->assertSame(1, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_GROWHIT_CHAT)->count());
    }

    public function test_chat_rejects_unavailable_players_invalid_messages_and_stale_sessions(): void
    {
        $url = '/api/growhit-game/chat';
        $this->getJson($url)->assertUnauthorized();
        $outside = $this->manager();
        $owner = $this->manager();
        $employee = $this->teammate($owner, 'employee');
        $peer = $this->teammate($owner);
        $identity = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonFragment(['id' => $peer->id, 'canChat' => true])
            ->assertJsonFragment(['id' => $employee->id, 'canChat' => false]);
        $this->getJson($url.'?'.http_build_query($identity))->assertOk()->assertJsonCount(1, 'contacts')
            ->assertJsonPath('contacts.0.id', $peer->id)->assertJsonMissingPath('contacts.0.email');
        foreach ([$outside, $owner, $employee] as $invalid)
        {
            $this->postJson($url, $identity + ['peerId' => $invalid->id, 'text' => 'Hello'])->assertForbidden();
        }
        $body = $identity + ['peerId' => $peer->id];
        $this->postJson($url, $body + ['text' => '  '])->assertUnprocessable();
        $this->postJson($url, $body + ['text' => str_repeat('a', 1001)])->assertUnprocessable();
        $this->postJson($url, ['userId' => $peer->id, 'text' => 'Hello'] + $body)->assertConflict();
        $this->postJson($url, ['teamId' => $outside->current_team_id, 'text' => 'Hello'] + $body)->assertConflict();
        $this->patchJson($url, $body)->assertUnprocessable();
        $this->assertSame(0, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_GROWHIT_CHAT)->count());
    }

    public function test_catalog_and_tasks_include_unused_departments_and_standalone_work_only_for_the_active_team(): void
    {
        $this->seed(TaskStatusSeeder::class);
        $other = $this->manager();
        $user = $this->manager();
        $department = EnterpriseDepartment::query()->create(['name' => 'Without processes', 'color' => '#456abc']);
        $status = TaskStatus::query()->where('name', 'TO_DO')->firstOrFail();
        $done = TaskStatus::query()->where('name', 'DONE')->firstOrFail();
        $board = TaskBoard::query()->create(['name' => 'General', 'team_id' => $user->current_team_id, 'is_default' => false, 'order' => 0]);
        $fields = [
            'title' => 'Standalone', 'status_id' => $status->id, 'order' => 1,
            'start_date' => today(), 'due_date' => today()->addDay(),
        ];
        $mine = ['team_id' => $user->current_team_id, 'responsible_id' => $user->id];
        $task = Task::query()->create($mine + $fields);
        Task::query()->create(['board_id' => $board->id] + $mine + $fields);
        $outside = Task::query()->create(['team_id' => $other->current_team_id, 'responsible_id' => $other->id] + $fields);

        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('departments.0.id', $department->id)->assertJsonCount(0, 'processes')
            ->assertJsonPath('permissions.roles', true)->assertJsonPath('permissions.departments', true)
            ->assertJsonPath('role', 'owner')->assertJsonCount(4, 'statuses')
            ->assertJsonCount(2, 'tasks')->assertJsonPath('tasks.0.standalone', true)
            ->assertJsonPath('tasks.1.standalone', true)->assertJsonPath('tasks.0.canChangeStatus', true);

        $url = '/api/growhit-game/tasks/'.$task->id.'/status';
        $body = ['userId' => $user->id, 'teamId' => $user->current_team_id, 'previousStatusId' => $status->id, 'statusId' => $done->id];
        $this->patchJson('/api/growhit-game/tasks/'.$outside->id.'/status', $body)->assertNotFound();
        $this->patchJson($url, ['statusId' => 9999] + $body)->assertUnprocessable();
        $this->patchJson($url, ['userId' => $other->id] + $body)->assertConflict();
        $this->patchJson($url, ['teamId' => $other->current_team_id] + $body)->assertConflict();
        $this->assertSame($status->id, $task->refresh()->status_id);
        $this->patchJson($url, $body)->assertOk()->assertJsonPath('status', 'DONE');
        $this->patchJson($url, $body)->assertConflict();
        $this->assertSame($done->id, $task->refresh()->status_id);
        $this->assertSame($status->id, $outside->refresh()->status_id);
        $this->putJson('/api/tasks/'.$task->id.'/status', ['status_id' => $status->id])->assertOk();
        $this->assertSame($status->id, $task->refresh()->status_id);
    }

    public function test_real_work_is_linked_by_board_and_finance_excludes_bank_details(): void
    {
        $this->seed([EnterpriseTypeSeeder::class, EnterpriseStatusSeeder::class, ProjectStatusSeeder::class, TaskStatusSeeder::class]);
        $user = $this->manager();
        $team = ['team_id' => $user->current_team_id];
        $client = Enterprise::query()->create($team + ['name' => 'Studio', 'type_id' => 1, 'status_id' => 1]);
        $board = TaskBoard::query()->create($team + ['name' => 'Launch', 'is_default' => false, 'order' => 0]);
        Project::query()->create($team + [
            'name' => 'Web', 'board_id' => $board->id, 'enterprise_id' => $client->id,
            'responsible_id' => $user->id, 'status_id' => 1,
        ]);
        Task::query()->create($team + [
            'title' => 'Review', 'board_id' => $board->id, 'order' => 1,
            'responsible_id' => $user->id, 'status_id' => TaskStatus::query()->where('name', 'DONE')->firstOrFail()->id,
            'start_date' => today(), 'due_date' => today()->addDay(), 'estimated_hours' => 3.5,
        ]);
        TeamSnapshot::query()->create($team + [
            'type' => TeamSnapshot::TYPE_FINANCE_DASHBOARD, 'key' => 'year:'.now()->year,
            'captured_at' => now(), 'payload' => [
                'cash_position' => ['liquid_assets' => 950, 'reporting_currency' => 'EUR', 'accounts' => ['private']],
                'flow_projection' => ['avg_monthly_income' => 500, 'avg_monthly_expense' => 400],
            ],
        ]);

        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('clients.0.id', $client->id)->assertJsonPath('projects.0.enterprise_id', $client->id)
            ->assertJsonPath('tasks.0.board_id', $board->id)->assertJsonPath('tasks.0.hours', 3.5)
            ->assertJsonPath('tasks.0.standalone', false)
            ->assertJsonPath('tasks.0.status', 'DONE')->assertJsonPath('finance.cash', 950)
            ->assertJsonMissingPath('finance.accounts')->assertJsonMissingPath('clients.0.email');
        $this->getJson('/api/growhit-game/operations/projects?gameUser='.$user->id.'&gameTeam='.$user->current_team_id)
            ->assertOk()->assertJsonPath('data.data.0.hours', 3.5)
            ->assertJsonPath('data.data.0.client.name', 'Studio')->assertJsonMissingPath('data.data.0.data');
    }
}
