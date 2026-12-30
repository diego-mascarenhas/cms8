<?php

namespace Tests\Feature\Api;

use App\Enums\EmailPlan;
use App\Helpers\EmailTrackingHelper;
use App\Jobs\ResumeMessageCampaign;
use App\Jobs\SendMessageCampaignJob;
use App\Mail\TestMessageMail;
use App\Models\Category;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Message;
use App\Models\MessageDelivery;
use App\Models\MessageDeliveryStat;
use App\Models\Module;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\MessageTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MessageApiWriteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
            MessageTypeSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: string}
     */
    private function adminWithToken(bool $configureSender = false): array
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        Module::query()->firstOrCreate(
            ['key' => 'mailer'],
            [
                'name' => 'Mailer',
                'icon' => 'send',
                'description' => 'Email campaigns and marketing automation',
                'is_core' => false,
                'status' => 1,
            ],
        );

        Module::query()->firstOrCreate(
            ['key' => 'templates'],
            [
                'name' => 'Templates',
                'icon' => 'template',
                'description' => 'Templates management module',
                'is_core' => false,
                'status' => 1,
            ],
        );

        Module::query()->firstOrCreate(
            ['key' => 'contacts'],
            [
                'name' => 'Contacts',
                'icon' => 'users',
                'description' => 'Contacts module',
                'is_core' => false,
                'status' => 1,
            ],
        );

        $team->enableModule('mailer');
        $team->enableModule('templates');
        $team->enableModule('contacts');

        if ($configureSender)
        {
            $team->setSetting('mail_from_name', 'Mailer Team');
            $team->setSetting('mail_from_address', 'mailer@example.test');
        }

        $token = $user->createToken('idoneo-mailer-test')->plainTextToken;

        return [$user, $team, $token];
    }

    public function test_can_create_update_and_delete_message(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $create = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Spring Campaign',
                'text' => 'Newsletter subject line',
                'mail_html' => '<p>Hello {{name}}</p>',
                'show_unsubscribe' => true,
                'enable_open_tracking' => true,
                'enable_click_tracking' => false,
                'min_hours_between_emails' => 24,
            ]);

        $create->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Spring Campaign')
            ->assertJsonPath('data.type_id', 1)
            ->assertJsonPath('data.mail_html', '<p>Hello {{name}}</p>')
            ->assertJsonPath('data.show_unsubscribe', true)
            ->assertJsonPath('data.enable_open_tracking', true)
            ->assertJsonPath('data.enable_click_tracking', false)
            ->assertJsonPath('data.min_hours_between_emails', 24);

        $messageId = $create->json('data.id');
        $this->assertNotNull($messageId);
        $this->assertDatabaseHas('messages', [
            'id' => $messageId,
            'team_id' => $team->id,
            'name' => 'Spring Campaign',
            'type_id' => 1,
        ]);

        $update = $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/message/'.$messageId, [
                'name' => 'Spring Campaign Updated',
                'text' => 'Updated subject line',
            ]);

        $update->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Spring Campaign Updated')
            ->assertJsonPath('data.text', 'Updated subject line');

        $preview = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$messageId.'/preview');

        $preview->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => ['html', 'subject', 'text'],
            ]);

        $delete = $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/message/'.$messageId);

        $delete->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSoftDeleted('messages', ['id' => $messageId]);
    }

    public function test_message_list_shows_sender_name_and_email(): void
    {
        [, , $token] = $this->adminWithToken(configureSender: true);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Spring Campaign',
                'text' => 'Newsletter subject line',
                'mail_html' => '<p>Hello</p>',
            ])
            ->assertCreated();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message')
            ->assertOk()
            ->assertJsonPath('data.0.sender_name', 'Mailer Team')
            ->assertJsonPath('data.0.sender_email', 'mailer@example.test');
    }

    public function test_start_fails_without_sender_config(): void
    {
        [, $team, $token] = $this->adminWithToken(configureSender: false);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'No Sender',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/start');

        $response->assertStatus(400)
            ->assertJsonPath('success', false);

        $message->refresh();
        $this->assertFalse((bool) $message->status_id);
    }

    public function test_start_and_pause_with_sender_configured(): void
    {
        [, $team, $token] = $this->adminWithToken(configureSender: true);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Ready Campaign',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);

        $start = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/start');

        $start->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status.key', 'sending');

        $message->refresh();
        $this->assertTrue((bool) $message->status_id);
        $this->assertNotNull($message->started_at);

        $pause = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/pause');

        $pause->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status.key', 'paused');

        $message->refresh();
        $this->assertFalse((bool) $message->status_id);
    }

    public function test_start_clears_a_manual_pause(): void
    {
        Bus::fake([ResumeMessageCampaign::class]);
        [, $team, $token] = $this->adminWithToken(configureSender: true);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Paused Campaign',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'pause_reason' => Message::PAUSE_REASON_MANUAL,
            'mail_html' => '<p>Hi</p>',
        ]);

        $start = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/start');

        $start->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status.key', 'sending')
            ->assertJsonPath('data.pause_reason', null);

        $message->refresh();
        $this->assertTrue((bool) $message->status_id);
        $this->assertNull($message->pause_reason);
        Bus::assertDispatched(ResumeMessageCampaign::class);
        Bus::assertNotDispatchedAfterResponse(ResumeMessageCampaign::class);
    }

    public function test_start_stays_paused_when_the_subscriber_cap_is_exceeded(): void
    {
        Bus::fake([ResumeMessageCampaign::class]);
        [$user, $team, $token] = $this->adminWithToken(configureSender: true);
        $team->setSetting('contact_limit', 0, ['type' => 'integer', 'group' => 'email']);
        Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Over Cap',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'pause_reason' => Message::PAUSE_REASON_MANUAL,
            'mail_html' => '<p>Hi</p>',
        ]);

        $start = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/start');

        $start->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Alcanzaste el límite de suscriptores del plan. Actualizá el plan para enviar a más contactos.');

        $message->refresh();
        $this->assertFalse((bool) $message->status_id);
        $this->assertSame(Message::PAUSE_REASON_MANUAL, $message->pause_reason);
        Bus::assertNotDispatched(ResumeMessageCampaign::class);
    }

    public function test_complimentary_team_can_resume_when_over_the_subscriber_cap(): void
    {
        Bus::fake([ResumeMessageCampaign::class]);
        [$user, $team, $token] = $this->adminWithToken(configureSender: true);
        config(['humano_pricing.plan_access_team_ids' => [(int) $team->id]]);
        $team->setSetting('contact_limit', 0, ['type' => 'integer', 'group' => 'email']);
        Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Complimentary Resume',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'pause_reason' => Message::PAUSE_REASON_MANUAL,
            'mail_html' => '<p>Hi</p>',
        ]);

        $start = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/start');

        $start->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status.key', 'sending')
            ->assertJsonPath('data.pause_reason', null);

        $message->refresh();
        $this->assertTrue((bool) $message->status_id);
        $this->assertNull($message->pause_reason);
        Bus::assertDispatched(ResumeMessageCampaign::class);
        Bus::assertNotDispatchedAfterResponse(ResumeMessageCampaign::class);
    }

    public function test_test_send_requires_email_and_sends_mail(): void
    {
        Mail::fake();

        [, $team, $token] = $this->adminWithToken(configureSender: true);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Test Campaign',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hello</p>',
        ]);

        $missing = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/test', []);

        $missing->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $ok = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/test', [
                'email' => 'qa@example.test',
            ]);

        $ok->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('email', 'qa@example.test');

        Mail::assertSent(TestMessageMail::class, function (TestMessageMail $mail) use ($message)
        {
            return $mail->hasTo('qa@example.test')
                && (int) $mail->message->id === (int) $message->id;
        });
    }

    public function test_mailer_lookups_return_categories_statuses_and_templates(): void
    {
        [, , $token] = $this->adminWithToken();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/mailer/lookups');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'categories',
                    'contact_statuses',
                    'countries',
                    'templates',
                    'merge_fields',
                    'merge_sample',
                    'sender' => ['from_name', 'from_address', 'configured', 'can_update'],
                    'usage',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.contact_statuses'));
        $this->assertFalse($response->json('data.sender.configured'));
    }

    public function test_can_read_and_update_mailer_sender(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/mailer/sender')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.required_include', 'include:spf.revisionalpha.com')
            ->assertJsonPath('data.example_txt', 'v=spf1 include:spf.revisionalpha.com -all')
            ->assertJsonPath('data.spf', null);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/mailer/sender', [
                'mail_from_name' => 'Campaña Idoneo',
                'mail_from_address' => 'news@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.from_name', 'Campaña Idoneo')
            ->assertJsonPath('data.from_address', 'news@example.test')
            ->assertJsonPath('data.spf.domain', 'example.test');

        $this->assertSame('Campaña Idoneo', $team->fresh()->getSetting('mailer_from_name'));
        $this->assertSame('news@example.test', $team->fresh()->getSetting('mailer_from_address'));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/mailer/sender')
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.spf.domain', 'example.test');
    }

    public function test_sender_dns_check_reports_the_domain_before_saving(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/mailer/sender/dns?email=hola@example.test')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.domain', 'example.test')
            ->assertJsonPath('data.mb.host', '_mb.example.test')
            ->assertJsonPath('data.mb.ok', false)
            ->assertJsonPath('data.required_include', 'include:spf.revisionalpha.com');
    }

    public function test_save_send_fails_without_sender_and_succeeds_when_configured(): void
    {
        [, , $token] = $this->adminWithToken();

        $blocked = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'News campaign',
                'text' => 'Preview text here',
                'mail_html' => '<p>Hello</p>',
                'save_intent' => 'save_send',
            ]);

        $blocked->assertStatus(400)
            ->assertJsonPath('success', false);
        $this->assertNotNull($blocked->json('data.id'));
        $this->assertFalse((bool) Message::withoutGlobalScopes()->find($blocked->json('data.id'))?->status_id);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/mailer/sender', [
                'mail_from_name' => 'Campaña Idoneo',
                'mail_from_address' => 'news@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('data.configured', true);

        $ok = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Ready news campaign',
                'text' => 'Preview text here',
                'mail_html' => '<p>Hello</p>',
                'save_intent' => 'save_send',
            ]);

        $ok->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status.key', 'sending');
    }

    public function test_save_schedule_requires_datetime_and_stores_it(): void
    {
        [, , $token] = $this->adminWithToken();

        $missing = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Scheduled news',
                'text' => 'Preview text here',
                'save_intent' => 'save_schedule',
            ]);

        $missing->assertStatus(422)
            ->assertJsonValidationErrors(['scheduled_send_at']);

        $when = now()->addDay()->startOfMinute()->format('Y-m-d H:i');

        $ok = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Scheduled news',
                'text' => 'Preview text here',
                'save_intent' => 'save_schedule',
                'schedule_send_at' => $when,
            ]);

        $ok->assertCreated()
            ->assertJsonPath('success', true);
        $this->assertNotNull($ok->json('data.scheduled_send_at'));
    }

    public function test_can_list_message_deliveries(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'With deliveries',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);

        $empty = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries');

        $empty->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pagination.total', 0);

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'espera@example.test',
        ]);
        $when = now()->addDay()->startOfMinute();
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 1,
            'scheduled_for' => $when,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries')
            ->assertOk()
            ->assertJsonPath('data.0.status_text', 'Pendiente')
            ->assertJsonPath('data.0.scheduled_for', $when->toIso8601String());
    }

    public function test_delivery_search_matches_partial_surname_name_and_email_with_status_filter(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Delivery search',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        foreach ([
            ['Laura', 'García', 'recipient@example.test', now()->subHour()],
            ['Ana', 'García', 'pending@example.test', null],
            ['Luis', 'Santos', 'other@example.test', now()->subHour()],
        ] as [$name, $surname, $email, $sentAt])
        {
            $contact = Contact::factory()->create([
                'team_id' => $team->id,
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
                'name' => $name,
                'surname' => $surname,
                'email' => $email,
            ]);
            MessageDelivery::query()->create([
                'team_id' => $team->id,
                'message_id' => $message->id,
                'contact_id' => $contact->id,
                'status_id' => 1,
                'sent_at' => $sentAt,
            ]);
        }

        foreach (['aRCi', 'Laur', 'recipient@'] as $search)
        {
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/message/'.$message->id.'/deliveries?status=sent&search='.$search)
                ->assertOk()
                ->assertJsonPath('pagination.total', 1)
                ->assertJsonPath('data.0.contact_email', 'recipient@example.test');
        }
    }

    public function test_delivery_order_prioritizes_scheduled_pending_sends_before_pagination(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        $this->freezeTime();
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Delivery order',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $due = now()->subMinute();
        $later = now()->addHour();
        $past = now()->subDay();
        $ids = [];
        foreach ([
            'later' => ['scheduled_for' => $later],
            'due' => ['scheduled_for' => $due],
            'tied' => ['scheduled_for' => $later],
            'unscheduled' => ['scheduled_for' => null],
            'sent' => ['scheduled_for' => $past, 'sent_at' => $past],
            'delivered' => ['scheduled_for' => $past, 'delivered_at' => $past],
            'processing' => ['scheduled_for' => $past, 'status_id' => 2],
            'sending' => ['scheduled_for' => $past, 'status_id' => 3],
            'failed' => ['scheduled_for' => $past, 'status_id' => 4, 'bounce_type' => 'soft'],
            'missing' => ['scheduled_for' => $past],
        ] as $key => $attributes)
        {
            $contact = Contact::factory()->create([
                'team_id' => $team->id,
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
                'email' => $key === 'missing' ? null : $key.'@example.test',
            ]);
            $ids[$key] = MessageDelivery::query()->create($attributes + [
                'team_id' => $team->id,
                'message_id' => $message->id,
                'contact_id' => $contact->id,
                'status_id' => 1,
            ])->id;
        }

        $url = '/api/message/'.$message->id.'/deliveries?per_page=2';
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('pagination.total', count($ids))
            ->assertJsonPath('data.0.id', $ids['due'])
            ->assertJsonPath('data.1.id', $ids['later']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson($url.'&page=2')
            ->assertOk()
            ->assertJsonPath('data.0.id', $ids['tied'])
            ->assertJsonPath('data.1.id', $ids['unscheduled']);
    }

    public function test_delivery_log_reads_mailbaby_by_id_or_recipient(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        config([
            'services.mailbaby.api_key' => 'test-key',
            'services.mailbaby.api_url' => 'https://api.mailbaby.net',
            'services.mailbaby.order_id' => 80474,
        ]);

        Http::fake(function ($request)
        {
            if (str_contains($request->url(), 'mailid='))
            {
                return Http::response([
                    'total' => 1,
                    'emails' => [[
                        'id' => '1a11ae9be07000e6f4',
                        'delivered' => 0,
                        'code' => 550,
                        'response' => '550 5.1.1 User unknown',
                        'created' => '2026-10-08 05:48:08',
                        'user' => 'mb80474',
                        'subject' => 'With a log',
                        'from' => 'news@idoneo.dev',
                        'to' => 'logged@example.test',
                    ]],
                ]);
            }

            return Http::response([
                'total' => 1,
                'emails' => [[
                    'id' => '1a11ae9be07000e6f5',
                    'delivered' => 1,
                    'code' => 250,
                    'response' => '250 2.0.0 Ok',
                    'user' => 'mb80474',
                    'subject' => 'With a log',
                    'to' => 'smtp@example.test',
                ]],
            ]);
        });

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'With a log',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);

        $logged = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'logged@example.test',
        ]);
        $byId = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $logged->id,
            'status_id' => 4,
            'email_provider' => 'mailbaby',
            'provider_message_id' => '1a11ae9be07000e6f4',
            'sent_at' => now(),
        ]);

        $smtpContact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'smtp@example.test',
        ]);
        $byRecipient = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $smtpContact->id,
            'status_id' => 3,
            'email_provider' => 'smtp',
            'sent_at' => now(),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries/'.$byId->id.'/log')
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.code', 550)
            ->assertJsonPath('data.user', 'mb80474')
            ->assertJsonPath('data.email_provider', 'mailbaby');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries/'.$byRecipient->id.'/log')
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.code', 250)
            ->assertJsonPath('data.email_provider', 'smtp');

        Http::assertSent(function ($request): bool
        {
            return str_contains($request->url(), 'id=80474');
        });
    }

    public function test_delivery_status_filter_finds_failed_rows_outside_the_first_page(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'With a failure',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);

        $failedContact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => 'Fallido Unico',
            'email' => 'fallido@example.test',
        ]);

        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $failedContact->id,
            'status_id' => 4,
            'sent_at' => now()->subHour(),
        ])->forceFill([
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ])->save();

        $resentContact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'reenviado@example.test',
        ]);

        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $resentContact->id,
            'status_id' => 4,
            'sent_at' => now()->subHours(2),
        ])->forceFill([
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subHours(2),
        ])->save();

        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $resentContact->id,
            'status_id' => 1,
            'sent_at' => now(),
            'delivered_at' => now(),
        ])->forceFill([
            'created_at' => now()->subMinutes(30),
            'updated_at' => now()->subMinutes(30),
        ])->save();

        foreach (range(1, 11) as $index)
        {
            $contact = Contact::factory()->create([
                'team_id' => $team->id,
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
                'email' => "ok{$index}@example.test",
            ]);

            MessageDelivery::query()->create([
                'team_id' => $team->id,
                'message_id' => $message->id,
                'contact_id' => $contact->id,
                'status_id' => 2,
                'sent_at' => now(),
                'delivered_at' => now(),
            ]);
        }

        $page = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries');

        $page->assertOk()
            ->assertJsonPath('pagination.total', 14)
            ->assertJsonPath('pagination.current_page', 1);
        $this->assertNotContains(
            'fallido@example.test',
            collect($page->json('data'))->pluck('contact_email')->all(),
        );

        $failed = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries?status=failed');

        $failed->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.last_page', 1)
            ->assertJsonPath('data.0.contact_email', 'fallido@example.test')
            ->assertJsonPath('data.0.status_key', 'failed');
        $this->assertNotEmpty($failed->json('data.0.failed_at'));
    }

    public function test_temporary_failures_are_counted_apart_from_permanent_ones(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Con buzón lleno',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);

        $full = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'lleno@example.test',
        ]);
        $invalid = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'roto@example.test',
        ]);

        $fullDelivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $full->id,
            'status_id' => 1,
        ]);
        $fullDelivery->markAsError('452 4.2.2 Mailbox full');

        $invalidDelivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $invalid->id,
            'status_id' => 1,
        ]);
        $invalidDelivery->markAsError('550 5.1.1 User unknown');

        $this->assertSame('soft', $fullDelivery->fresh()->bounce_type);
        $this->assertSame('hard', $invalidDelivery->fresh()->bounce_type);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id)
            ->assertOk()
            ->assertJsonPath('data.stats.temporary', 1)
            ->assertJsonPath('data.stats.failed', 1)
            ->assertJsonPath('data.conversion_endpoint', EmailTrackingHelper::conversionEndpoint());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries?status=temporary')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.contact_email', 'lleno@example.test')
            ->assertJsonPath('data.0.status_key', 'temporary');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries?status=failed')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.contact_email', '');
    }

    public function test_an_api_send_counts_as_delivered_and_a_timeout_counts_as_an_error(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Envío por API',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);

        $opened = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'abrio@example.test',
        ]);
        $accepted = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'aceptado@example.test',
        ]);
        $timedOut = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'corte@example.test',
        ]);

        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $opened->id,
            'status_id' => 2,
            'email_provider' => 'mailbaby',
            'sent_at' => now()->subHour(),
            'opened_at' => now()->subMinutes(30),
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $accepted->id,
            'status_id' => 2,
            'email_provider' => 'mailbaby',
            'sent_at' => now()->subHour(),
        ]);
        $timeout = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $timedOut->id,
            'status_id' => 2,
            'email_provider' => 'mailbaby',
            'sent_at' => now()->subMinutes(20),
        ]);
        $timeout->markAsError('Connection to "relay.example.test:587" timed out.');

        $openedAfterError = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'abrio-igual@example.test',
        ]);
        $openedFailure = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $openedAfterError->id,
            'status_id' => 2,
            'email_provider' => 'mailbaby',
            'sent_at' => now()->subMinutes(25),
            'opened_at' => now()->subMinutes(10),
        ]);
        $openedFailure->markAsError('Connection to "relay.example.test:587" timed out.');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id)
            ->assertOk()
            ->assertJsonPath('data.stats.delivered', 3)
            ->assertJsonPath('data.stats.opened', 2)
            ->assertJsonPath('data.stats.temporary', 1)
            ->assertJsonPath('data.stats.failed', 0);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries?status=temporary')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.status_key', 'temporary');
    }

    public function test_show_keeps_open_rate_within_the_stats_column_when_opens_exceed_deliveries(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aperturas sin entrega',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);

        foreach ([
            ['delivered' => true, 'opened' => true],
            ['delivered' => false, 'opened' => true],
            ['delivered' => false, 'opened' => true],
            ['delivered' => false, 'opened' => false],
        ] as $flags)
        {
            $contact = Contact::factory()->create([
                'team_id' => $team->id,
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
            ]);

            MessageDelivery::query()->create([
                'team_id' => $team->id,
                'message_id' => $message->id,
                'contact_id' => $contact->id,
                'status_id' => 2,
                'sent_at' => now()->subHour(),
                'delivered_at' => $flags['delivered'] ? now()->subMinutes(30) : null,
                'opened_at' => $flags['opened'] ? now()->subMinutes(10) : null,
            ]);
        }

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id)
            ->assertOk()
            ->assertJsonPath('data.stats.open_rate', 75);

        $this->assertEquals(75, (float) MessageDeliveryStat::query()->where('message_id', $message->id)->value('ratio'));
    }

    public function test_unsubscribed_stat_counts_lost_contacts_and_filters_them(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        $lostStatusId = (int) ContactStatus::query()->where('name', 'Perdido')->value('id');

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Con baja',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);

        $lost = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'baja@example.test',
            'status_id' => $lostStatusId,
        ]);
        $kept = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'sigue@example.test',
        ]);

        foreach ([$lost, $kept] as $contact)
        {
            MessageDelivery::query()->create([
                'team_id' => $team->id,
                'message_id' => $message->id,
                'contact_id' => $contact->id,
                'status_id' => 3,
                'sent_at' => now(),
                'delivered_at' => now(),
            ]);
        }

        $waiting = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'pendiente@example.test',
            'status_id' => $lostStatusId,
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $waiting->id,
            'status_id' => 1,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id)
            ->assertOk()
            ->assertJsonPath('data.stats.unsubscribed', 1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries?status=unsubscribed')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.contact_email', 'baja@example.test');
        $this->assertNotEmpty(
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/message/'.$message->id.'/deliveries?status=unsubscribed')
                ->json('data.0.unsubscribed_at'),
        );
    }

    public function test_activity_dates_keep_the_last_failure_and_the_unsubscribe_moment(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        $lostStatusId = (int) ContactStatus::query()->where('name', 'Perdido')->value('id');
        $activeStatusId = (int) ContactStatus::query()->where('name', '!=', 'Perdido')->value('id');

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Fechas de actividad',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'actividad@example.test',
        ]);

        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 1,
            'sent_at' => now()->subDay(),
        ]);
        $delivery->markAsError('mailbox full');
        $bouncedAt = now()->addMinute()->startOfSecond();
        $delivery->forceFill([
            'bounced_at' => $bouncedAt,
            'bounce_type' => 'soft',
        ])->save();

        $contact->update(['status_id' => $lostStatusId]);
        $contact->refresh();
        $unsubscribedAt = $contact->unsubscribedAt()?->toIso8601String();
        $this->assertNotEmpty($unsubscribedAt);

        $contact->update(['name' => 'Actividad estable']);
        $contact->refresh();
        $this->assertSame($unsubscribedAt, $contact->unsubscribedAt()?->toIso8601String());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries?search=actividad@example.test')
            ->assertOk()
            ->assertJsonPath('data.0.failed_at', $bouncedAt->toIso8601String())
            ->assertJsonPath('data.0.unsubscribed_at', $unsubscribedAt)
            ->assertJsonPath('data.0.status_key', 'temporary');

        $contact->update(['status_id' => $activeStatusId]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries?search=actividad@example.test')
            ->assertOk()
            ->assertJsonPath('data.0.unsubscribed_at', null);
    }

    public function test_can_update_target_when_message_has_deliveries(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        $contactsModule = Module::query()->where('key', 'contacts')->firstOrFail();
        $category = Category::query()->create([
            'name' => 'Mayoristas',
            'module_id' => $contactsModule->id,
            'team_id' => $team->id,
            'status' => 1,
        ]);

        $followStatusId = (int) ContactStatus::query()->where('name', 'En seguimiento')->value('id');

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Sent Campaign',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Original</p>',
        ]);

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'campaign_id' => null,
            'status_id' => 1,
            'sent_at' => now(),
        ]);

        $update = $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/message/'.$message->id, [
                'name' => 'Sent Campaign',
                'text' => 'Subject line here',
                'mail_html' => '<p>Tampered</p>',
                'message_category_ids' => [$category->id],
                'contact_status_id' => $followStatusId,
            ]);

        $update->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.contact_status.id', $followStatusId)
            ->assertJsonPath('data.contact_categories.0.id', $category->id)
            ->assertJsonPath('data.mail_html', '<p>Tampered</p>');

        $message->refresh();
        $this->assertSame('<p>Tampered</p>', $message->mail_html);
        $this->assertSame($followStatusId, (int) $message->contact_status_id);
        $this->assertEquals([$category->id], $message->contactCategories()->pluck('categories.id')->all());
    }

    public function test_custom_sender_is_limited_to_foundation_and_scale(): void
    {
        [, $team, $token] = $this->adminWithToken(configureSender: true);
        $team->assignEmailPlan(EmailPlan::BASIC);

        $denied = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Basic Campaign',
                'text' => 'Newsletter subject line',
                'from_name' => 'Otra marca',
                'from_address' => 'otra@example.test',
            ]);

        $denied->assertStatus(422)
            ->assertJsonValidationErrors(['from_address']);

        $team->assignEmailPlan(EmailPlan::FOUNDATION);

        $create = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Foundation Campaign',
                'text' => 'Newsletter subject line',
                'from_name' => 'Otra marca',
                'from_address' => 'otra@example.test',
            ]);

        $create->assertCreated()
            ->assertJsonPath('data.from_name', 'Otra marca')
            ->assertJsonPath('data.from_address', 'otra@example.test')
            ->assertJsonPath('data.custom_sender_allowed', true)
            ->assertJsonPath('data.sender.from_name', 'Otra marca')
            ->assertJsonPath('data.sender.from_address', 'otra@example.test');

        $messageId = $create->json('data.id');

        $cleared = $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/message/'.$messageId, [
                'from_name' => '',
                'from_address' => '',
            ]);

        $cleared->assertOk()
            ->assertJsonPath('data.from_name', null)
            ->assertJsonPath('data.sender.from_name', 'Mailer Team')
            ->assertJsonPath('data.sender.from_address', 'mailer@example.test');

        $team->assignEmailPlan(EmailPlan::SCALE);

        $scale = $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/message/'.$messageId, [
                'from_name' => 'Scale marca',
                'from_address' => 'scale@example.test',
            ]);

        $scale->assertOk()
            ->assertJsonPath('data.sender.from_address', 'scale@example.test');

        $team->unsetRelation('settings');
        $team->assignEmailPlan(EmailPlan::BASIC);
        // The test client can reuse the authenticated user with settings already loaded.
        $this->app['auth']->forgetGuards();

        $ignored = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$messageId);

        $ignored->assertOk()
            ->assertJsonPath('data.custom_sender_allowed', false)
            ->assertJsonPath('data.from_address', 'scale@example.test')
            ->assertJsonPath('data.sender.from_address', 'mailer@example.test');
    }

    public function test_whitelisted_team_can_set_a_custom_sender_on_any_plan(): void
    {
        [, $team, $token] = $this->adminWithToken(configureSender: true);
        $team->assignEmailPlan(EmailPlan::FREE);

        $denied = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Free Campaign',
                'text' => 'Newsletter subject line',
                'from_name' => 'Otra marca',
                'from_address' => 'otra@example.test',
            ]);

        $denied->assertStatus(422)
            ->assertJsonValidationErrors(['from_address']);

        config(['humano_pricing.plan_access_team_ids' => [(int) $team->id]]);

        $create = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'Whitelisted Campaign',
                'text' => 'Newsletter subject line',
                'from_name' => 'Otra marca',
                'from_address' => 'otra@example.test',
            ]);

        $create->assertCreated()
            ->assertJsonPath('data.custom_sender_allowed', true)
            ->assertJsonPath('data.from_name', 'Otra marca')
            ->assertJsonPath('data.from_address', 'otra@example.test')
            ->assertJsonPath('data.sender.from_name', 'Otra marca')
            ->assertJsonPath('data.sender.from_address', 'otra@example.test');
    }

    public function test_unauthenticated_cannot_write_messages(): void
    {
        $this->postJson('/api/message', [])->assertUnauthorized();
        $this->putJson('/api/message/1', [])->assertUnauthorized();
        $this->deleteJson('/api/message/1')->assertUnauthorized();
    }

    public function test_permanent_email_failure_is_stored_on_the_contact_and_left_out_of_later_sends(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        $this->assertFalse(Schema::hasColumn('contacts', 'engagment'));

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'roto@example.test',
            'data' => ['notes' => 'Nota previa'],
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aviso',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);
        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 2,
        ]);

        $delivery->markAsError('Mailbox full, try again');
        $contact->refresh();
        $this->assertNull($contact->storedChannelValid('email'));
        $this->assertSame('Nota previa', data_get($contact->data, 'notes'));

        $delivery->markAsError('Invalid email address');
        $contact->refresh();
        $this->assertNull($contact->email);
        $this->assertSame('roto@example.test', data_get($contact->data, 'removed_email'));
        $this->assertSame('failed', $contact->lastOutboundMessage()['status'] ?? null);
        $this->assertSame('Invalid email address', $contact->lastOutboundMessage()['summary'] ?? null);

        $contact->recordOutboundChannel('email', 'roto@example.test', null, 'sent', 'Aviso');
        $contact->refresh();
        $this->assertNull($contact->email);
        $this->assertSame('roto@example.test', data_get($contact->data, 'removed_email'));

        $spam = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'spam-retry@example.test',
        ]);
        $spam->recordOutboundChannel(
            'email',
            'spam-retry@example.test',
            null,
            'failed',
            '550 This message was classified as rSPAM and may not be delivered',
        );
        $this->assertNotNull($spam->fresh()->storedChannelLastError('email'));
        $this->assertSame('spam-retry@example.test', $spam->fresh()->email);
        $spam->recordOutboundChannel('email', 'spam-retry@example.test', null, 'sent', 'Aviso');
        $this->assertNull($spam->fresh()->storedChannelLastError('email'));

        $sent = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $spam->id,
            'status_id' => 1,
            'sent_at' => now(),
        ]);
        $spam->recordOutboundChannel(
            'email',
            'spam-retry@example.test',
            null,
            'failed',
            '550 This message was classified as rSPAM and may not be delivered',
        );
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries?search=spam-retry@example.test')
            ->assertOk()
            ->assertJsonPath('data.0.id', $sent->id)
            ->assertJsonPath('data.0.status_key', 'sent')
            ->assertJsonPath('data.0.email_last_error', null);
        $this->assertFalse(
            $message->audienceContactsQuery()->whereKey($contact->id)->exists(),
        );

        $contact->email = 'nuevo@example.test';
        $contact->save();
        $contact->refresh();
        $this->assertNull($contact->storedChannelValid('email'));
        $this->assertTrue(
            $message->audienceContactsQuery()->whereKey($contact->id)->exists(),
        );

        $contact->recordOutboundChannel('whatsapp', (string) $contact->phone, false, 'failed', 'Cannot resolve WhatsApp JID', 'Cannot resolve WhatsApp JID');
        $contact->refresh();
        $this->assertFalse($contact->storedChannelValid('whatsapp'));
        $this->assertSame('whatsapp', $contact->lastOutboundMessage()['channel'] ?? null);
        $this->assertSame('Nota previa', data_get($contact->data, 'notes'));
    }

    public function test_a_missing_mailbox_bounce_clears_the_email_and_keeps_the_old_address(): void
    {
        [$user, $team] = $this->adminWithToken();
        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'gone@example.test',
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Rebote',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);
        $bounced = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 2,
            'email_provider' => 'mailbaby',
            'provider_message_id' => 'mb-missing-user',
            'sent_at' => now(),
        ]);
        $pending = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 1,
            'scheduled_for' => now()->addHour(),
        ]);

        $this->postJson('/webhooks/mailbaby', [
            'event' => 'bounced',
            'id' => 'mb-missing-user',
            'reason' => '550 No Such User Here',
        ])->assertOk();

        $contact->refresh();
        $this->assertNull($contact->email);
        $this->assertSame('gone@example.test', data_get($contact->data, 'removed_email'));
        $this->assertStringContainsString('Rebote duro: la casilla gone@example.test no existe.', (string) data_get($contact->data, 'notes'));
        $this->assertNull(MessageDelivery::query()->find($pending->id));
        $this->assertNotNull(MessageDelivery::query()->find($bounced->id));

        $kept = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'full@example.test',
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $kept->id,
            'status_id' => 2,
            'email_provider' => 'mailbaby',
            'provider_message_id' => 'mb-full',
            'sent_at' => now(),
        ]);

        $this->postJson('/webhooks/mailbaby', [
            'event' => 'bounced',
            'id' => 'mb-full',
            'reason' => '452 4.2.2 Mailbox full',
        ])->assertOk();

        $kept->refresh();
        $this->assertSame('full@example.test', $kept->email);
        $this->assertNull(data_get($kept->data, 'notes'));
    }

    public function test_resend_clears_the_failure_and_queues_a_manual_send(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        Bus::fake();

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'ivan@example.test',
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aviso',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);
        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 4,
            'sent_at' => now(),
            'error_message' => 'Call to undefined method App\\Models\\Team::allowsCustomMessageSender()',
            'email_provider' => 'smtp',
            'provider_message_id' => 'old-id',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/deliveries/'.$delivery->id.'/resend')
            ->assertOk()
            ->assertJsonPath('success', true);

        $delivery->refresh();
        $this->assertSame(1, (int) $delivery->status_id);
        $this->assertNull($delivery->error_message);
        $this->assertNull($delivery->provider_message_id);
        $this->assertNull($delivery->email_provider);

        Bus::assertDispatched(SendMessageCampaignJob::class, function (SendMessageCampaignJob $job) use ($delivery): bool
        {
            return (int) $job->messageDelivery->id === (int) $delivery->id
                && $job->manualResend === true;
        });
    }

    public function test_mailer_preferences_are_saved_and_used_on_a_new_message(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/mailer/preferences')
            ->assertOk()
            ->assertJsonPath('data.gap_by_sender', true);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/mailer/preferences', [
                'min_hours_between_emails' => 72,
                'enable_open_tracking' => false,
                'enable_click_tracking' => true,
                'show_unsubscribe' => false,
                'skip_weekends' => true,
                'use_contact_business_hours' => true,
                'gap_by_sender' => false,
                'business_hours_start' => '09:00',
                'business_hours_end' => '16:00',
            ])
            ->assertOk()
            ->assertJsonPath('data.min_hours_between_emails', 72)
            ->assertJsonPath('data.gap_by_sender', false)
            ->assertJsonPath('data.enable_open_tracking', false)
            ->assertJsonPath('data.enable_click_tracking', true)
            ->assertJsonPath('data.show_unsubscribe', false)
            ->assertJsonPath('data.skip_weekends', true)
            ->assertJsonPath('data.use_contact_business_hours', true)
            ->assertJsonPath('data.business_hours_start', '09:00')
            ->assertJsonPath('data.business_hours_end', '16:00');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/mailer/preferences', [
                'min_hours_between_emails' => 72,
                'enable_open_tracking' => false,
                'enable_click_tracking' => true,
                'show_unsubscribe' => false,
                'skip_weekends' => true,
                'use_contact_business_hours' => true,
                'business_hours_start' => '09:00',
                'business_hours_end' => '16:00',
            ])
            ->assertOk()
            ->assertJsonPath('data.gap_by_sender', false);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/mailer/preferences')
            ->assertOk()
            ->assertJsonPath('data.min_hours_between_emails', 72)
            ->assertJsonPath('data.enable_open_tracking', false);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message', [
                'name' => 'From settings',
                'text' => 'Newsletter subject line',
                'mail_html' => '<p>Hello</p>',
            ])
            ->assertCreated()
            ->assertJsonPath('data.min_hours_between_emails', 72)
            ->assertJsonPath('data.enable_open_tracking', false)
            ->assertJsonPath('data.enable_click_tracking', true)
            ->assertJsonPath('data.show_unsubscribe', false);
    }

    public function test_send_queues_a_pending_delivery_now(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        Bus::fake();
        $team->assignEmailPlan(EmailPlan::BASIC);

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'pending@example.test',
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aviso',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);
        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 1,
            'scheduled_for' => now()->addDays(2),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/deliveries/'.$delivery->id.'/send')
            ->assertOk()
            ->assertJsonPath('success', true);

        $delivery->refresh();
        $this->assertNull($delivery->sent_at);
        $this->assertSame(3, (int) $delivery->status_id);
        $this->assertTrue($delivery->scheduled_for->lessThanOrEqualTo(now()));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/deliveries/'.$delivery->id.'/send')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ese correo ya se está enviando.');

        Bus::assertDispatched(SendMessageCampaignJob::class, function (SendMessageCampaignJob $job) use ($delivery): bool
        {
            return (int) $job->messageDelivery->id === (int) $delivery->id
                && $job->manualResend === true;
        });
    }

    public function test_send_refuses_a_delivery_that_already_went_out_or_has_a_bad_address(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        Bus::fake();
        $team->assignEmailPlan(EmailPlan::BASIC);

        $sentContact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'sent@example.test',
        ]);
        $invalidContact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'bad@example.test',
            'data' => [
                'channels' => [
                    'email' => [
                        'valid' => false,
                        'address' => 'bad@example.test',
                    ],
                ],
            ],
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aviso',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);
        $sent = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $sentContact->id,
            'status_id' => 1,
            'sent_at' => now()->subHour(),
        ]);
        $invalid = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $invalidContact->id,
            'status_id' => 1,
            'scheduled_for' => now()->addDay(),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/deliveries/'.$sent->id.'/send')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ese correo ya se envió.');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/deliveries/'.$invalid->id.'/send')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Esa dirección no se puede enviar.');

        $invalid->refresh();
        $this->assertTrue($invalid->scheduled_for->isFuture());
        Bus::assertNothingDispatched();
    }

    public function test_a_click_is_not_reported_as_still_sending(): void
    {
        [$user, $team, $token] = $this->adminWithToken();

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'clicked@example.test',
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aviso',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 3,
            'sent_at' => now()->subHour(),
            'clicked_at' => now(),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/'.$message->id.'/deliveries')
            ->assertOk()
            ->assertJsonPath('data.0.status_key', 'sent')
            ->assertJsonPath('data.0.has_clicked', true);
    }

    public function test_resend_refuses_a_delivery_whose_contact_has_no_email(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        Bus::fake();

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => null,
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aviso',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);
        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 4,
            'sent_at' => now()->subHour(),
            'error_message' => 'No contact or email address available',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/deliveries/'.$delivery->id.'/resend')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Esa dirección no se puede enviar.');

        $this->assertNotNull($delivery->fresh()->error_message);
        Bus::assertNothingDispatched();
    }

    public function test_send_refuses_a_delivery_whose_contact_has_no_email(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        Bus::fake();

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => null,
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aviso',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);
        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinute(),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/message/'.$message->id.'/deliveries/'.$delivery->id.'/send')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Esa dirección no se puede enviar.');

        $this->assertNull($delivery->fresh()->sent_at);
        Bus::assertNothingDispatched();
    }

    public function test_dashboard_counts_recent_activity_and_current_campaigns(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        $lostStatusId = (int) ContactStatus::query()->where('name', 'Perdido')->value('id');

        $active = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Menú de octubre',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
        ]);
        $opened = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'abrio@example.test',
        ]);
        $bounced = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'reboto@example.test',
        ]);
        $lost = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'baja-panel@example.test',
            'status_id' => $lostStatusId,
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $active->id,
            'contact_id' => $opened->id,
            'status_id' => 2,
            'sent_at' => now(),
            'delivered_at' => now(),
            'opened_at' => now(),
            'clicked_at' => now(),
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $active->id,
            'contact_id' => $bounced->id,
            'status_id' => 4,
            'sent_at' => now(),
            'error_message' => '550 user unknown',
            'bounce_type' => 'hard',
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $active->id,
            'contact_id' => $lost->id,
            'status_id' => 2,
            'sent_at' => now(),
            'delivered_at' => now(),
        ]);

        $older = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Archivo',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);
        $oldContact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => 'viejo@example.test',
        ]);
        $oldContact->forceFill(['country' => 32])->save();
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $older->id,
            'contact_id' => $oldContact->id,
            'status_id' => 2,
            'sent_at' => now()->subDays(40),
            'delivered_at' => now()->subDays(40),
            'opened_at' => now()->subDays(40),
        ]);

        Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Promo fin de semana',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'pause_reason' => Message::PAUSE_REASON_SPAM,
            'mail_html' => '<p>Hi</p>',
        ]);
        Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Newsletter de noviembre',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'scheduled_send_at' => now()->addDay(),
            'mail_html' => '<p>Hi</p>',
        ]);
        Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Aviso de stock',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'pause_reason' => Message::PAUSE_REASON_ERRORS,
            'mail_html' => '<p>Hi</p>',
        ]);
        Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Borrador manual',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'pause_reason' => Message::PAUSE_REASON_MANUAL,
            'mail_html' => '<p>Hi</p>',
        ]);

        $week = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/dashboard?period=7')
            ->assertOk()
            ->assertJsonPath('data.totals.sent', 3)
            ->assertJsonPath('data.totals.delivered', 2)
            ->assertJsonPath('data.totals.opened', 1)
            ->assertJsonPath('data.totals.clicks', 1)
            ->assertJsonPath('data.totals.failed', 1)
            ->assertJsonPath('data.totals.unsubscribed', 1)
            ->assertJsonPath('data.totals.campaigns', 1)
            ->assertJsonPath('data.totals.sending', 1)
            ->assertJsonPath('data.totals.paused', 3)
            ->assertJsonPath('data.totals.scheduled', 1)
            ->assertJsonPath('data.live.0.name', 'Menú de octubre')
            ->assertJsonPath('data.attention.0.kind', 'spam')
            ->assertJsonPath('data.attention.0.title', 'Pausada por spam')
            ->assertJsonPath('data.attention.0.detail', 'Promo fin de semana')
            ->assertJsonPath('data.attention.1.kind', 'errors')
            ->assertJsonPath('data.attention.1.title', 'Pausada por errores')
            ->assertJsonPath('data.attention.1.detail', 'Aviso de stock')
            ->assertJsonCount(2, 'data.attention')
            ->assertJsonCount(1, 'data.opens_by_country')
            ->assertJsonPath('data.opens_by_country.0.name', 'España')
            ->assertJsonPath('data.opens_by_country.0.code', 'es')
            ->assertJsonPath('data.opens_by_country.0.opened', 1);

        $today = now()->toDateString();
        $todayRow = collect($week->json('data.activity'))->firstWhere('date', $today);
        $this->assertNotNull($todayRow);
        $this->assertSame(3, (int) $todayRow['sent']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/message/dashboard?period=90')
            ->assertOk()
            ->assertJsonPath('data.totals.sent', 4)
            ->assertJsonPath('data.totals.campaigns', 2)
            ->assertJsonPath('data.opens_by_country.0.name', 'Argentina')
            ->assertJsonPath('data.opens_by_country.1.name', 'España')
            ->assertJsonCount(2, 'data.opens_by_country');
    }
}
