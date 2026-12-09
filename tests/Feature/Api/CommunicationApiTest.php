<?php

namespace Tests\Feature\Api;

use App\Enums\CommunicationChannel;
use App\Enums\CommunicationStatus;
use App\Jobs\SendCommunicationJob;
use App\Models\Communication;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\User;
use App\Services\MailBabyService;
use App\Support\MediaFetchSignature;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CommunicationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: string}
     */
    private function adminWithToken(): array
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $this->enableTeamModules($team, ['communications']);

        $token = $user->createToken('idoneo-communications-test')->plainTextToken;

        return [$user, $team, $token];
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson('/api/communications', [
            'channel' => 'email',
            'recipient_email' => 'ada@example.test',
            'subject' => 'Hello',
            'message' => 'Body',
        ])->assertUnauthorized();
    }

    public function test_can_queue_email_communication(): void
    {
        Queue::fake();
        [, $team, $token] = $this->adminWithToken();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications', [
                'channel' => 'email',
                'recipient_email' => 'ada@example.test',
                'recipient_name' => 'Ada',
                'subject' => 'Invoice',
                'message' => 'Your invoice is ready.',
                'metadata' => ['source' => 'erp', 'external_id' => 'INV-1'],
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.channel', 'email')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.recipient_email', 'ada@example.test')
            ->assertJsonPath('data.metadata.source', 'erp')
            ->assertJsonPath('data.events.0.type', 'queued');

        $this->assertDatabaseHas('communications', [
            'team_id' => $team->id,
            'recipient_email' => 'ada@example.test',
            'status' => CommunicationStatus::Pending->value,
        ]);

        Queue::assertPushedOn('communications', SendCommunicationJob::class);
    }

    public function test_queue_stores_the_team_sender_for_history(): void
    {
        Queue::fake();
        [, $team, $token] = $this->adminWithToken();
        $team->setSetting('mail_from_address', 'info@diazwilliams.com.ar');
        $team->setSetting('mail_from_name', 'Diaz Williams S.R.L.');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications', [
                'channel' => 'email',
                'recipient_email' => 'jukigraf@gmail.com',
                'recipient_name' => 'Comprobante',
                'subject' => 'Informe Tecnico',
                'message' => 'Se adjunta el informe.',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.from_address', 'info@diazwilliams.com.ar')
            ->assertJsonPath('data.from_name', 'Diaz Williams S.R.L.');

        $team->setSetting('mail_from_address', 'info@invigilando.com');
        $team->setSetting('mail_from_name', 'Invigilando');

        $this->assertDatabaseHas('communications', [
            'id' => $response->json('data.id'),
            'team_id' => $team->id,
            'from_address' => 'info@diazwilliams.com.ar',
            'from_name' => 'Diaz Williams S.R.L.',
        ]);
    }

    public function test_email_requires_recipient_and_subject(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications', [
                'channel' => 'email',
                'message' => 'Missing destination',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['recipient_email', 'subject']);
    }

    public function test_whatsapp_and_sms_require_phone(): void
    {
        Queue::fake();
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications', [
                'channel' => 'whatsapp',
                'message' => 'Hola',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['recipient_phone']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications', [
                'channel' => 'sms',
                'recipient_phone' => '123',
                'message' => 'Hola',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['recipient_phone']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications', [
                'channel' => 'whatsapp',
                'recipient_phone' => '+34 600 111 222',
                'message' => 'Hola',
            ])
            ->assertCreated()
            ->assertJsonPath('data.channel', 'whatsapp')
            ->assertJsonPath('data.recipient_phone', '34600111222');
    }

    public function test_index_is_scoped_to_current_team(): void
    {
        Queue::fake();
        [$user, $team, $token] = $this->adminWithToken();

        Communication::factory()->forTeamAndUser($team, $user)->email()->create([
            'subject' => 'Mine',
        ]);

        $other = User::factory()->withPersonalTeam()->create();
        $otherTeam = $other->ownedTeams()->first();
        Communication::factory()->forTeamAndUser($otherTeam, $other)->email()->create([
            'subject' => 'Other team',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.subject', 'Mine');
    }

    public function test_index_includes_open_tracking_on_sent_communications(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        $sent = Communication::factory()->forTeamAndUser($team, $user)->email()->sent()->create([
            'subject' => 'Test 5',
        ]);
        $sent->markOpened();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications')
            ->assertOk()
            ->assertJsonPath('data.0.tracking.opened', true)
            ->assertJsonPath('data.0.events.0.type', 'queued')
            ->assertJsonPath('data.0.events.1.type', 'opened');
    }

    public function test_stats_and_retry(): void
    {
        Queue::fake();
        [$user, $team, $token] = $this->adminWithToken();

        Communication::factory()->forTeamAndUser($team, $user)->email()->sent()->create();
        $failed = Communication::factory()->forTeamAndUser($team, $user)->email()->failed()->create([
            'subject' => 'Retry me',
            'metadata' => [
                'email_provider' => 'mailbaby',
                'provider_message_id' => '1a22d1eeeeb00082b8',
            ],
        ]);
        Communication::factory()->forTeamAndUser($team, $user)->email()->create();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/stats')
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.failed', 1)
            ->assertJsonPath('data.pending', 1)
            ->assertJsonPath('data.sent', 1)
            ->assertJsonPath('data.sent_today', 1)
            ->assertJsonCount(14, 'data.daily')
            ->assertJsonPath('data.daily.13.sent', 1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications?sent_today=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'sent');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications/'.$failed->id.'/retry')
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.tracking.mail_id', null)
            ->assertJsonPath('data.events.0.type', 'queued')
            ->assertJsonPath('data.events.1.type', 'retried');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications/'.$failed->id.'/retry')
            ->assertStatus(422);
    }

    public function test_show_synthesizes_timeline_when_events_are_missing(): void
    {
        [$user, $team, $token] = $this->adminWithToken();
        $sent = Communication::factory()->forTeamAndUser($team, $user)->email()->sent()->create([
            'subject' => 'Tu factura',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/'.$sent->id)
            ->assertOk()
            ->assertJsonPath('data.events.0.type', 'queued')
            ->assertJsonPath('data.events.1.type', 'sent');
    }

    public function test_can_resend_sent_communication(): void
    {
        Queue::fake();
        [$user, $team, $token] = $this->adminWithToken();
        $sent = Communication::factory()->forTeamAndUser($team, $user)->email()->sent()->create();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications/'.$sent->id.'/retry')
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.events.1.type', 'retried');

        Queue::assertPushed(SendCommunicationJob::class);
    }

    public function test_cannot_retry_pending_communication(): void
    {
        Queue::fake();
        [$user, $team, $token] = $this->adminWithToken();
        $pending = Communication::factory()->forTeamAndUser($team, $user)->email()->create();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications/'.$pending->id.'/retry')
            ->assertStatus(422);
    }

    public function test_team_token_can_store_and_show(): void
    {
        Queue::fake();
        [, $team] = $this->adminWithToken();
        $created = $team->createApiToken('ERP', '*');

        $store = $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/team/communications', [
                'channel' => 'email',
                'recipient_email' => 'erp@example.test',
                'subject' => 'From ERP',
                'message' => 'Queued by machine token',
            ]);

        $store->assertCreated()
            ->assertJsonPath('data.subject', 'From ERP');

        $id = $store->json('data.id');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->getJson('/api/team/communications/'.$id)
            ->assertOk()
            ->assertJsonPath('data.id', $id);
    }

    public function test_team_token_lists_communications_with_search_and_filters(): void
    {
        [$user, $team] = $this->adminWithToken();
        Communication::factory()->forTeamAndUser($team, $user)->email()->sent()->create([
            'subject' => 'Invoice 1042',
            'recipient_email' => 'ada@example.test',
        ]);
        Communication::factory()->forTeamAndUser($team, $user)->email()->create([
            'subject' => 'Draft note',
            'recipient_email' => 'other@example.test',
        ]);
        $created = $team->createApiToken('ERP', '*');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->getJson('/api/team/communications?search=Invoice&channel=email&status=sent&per_page=10&page=1')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.per_page', 10)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.last_page', 1)
            ->assertJsonPath('data.0.subject', 'Invoice 1042')
            ->assertJsonPath('data.0.status', 'sent');
    }

    public function test_team_token_sorts_communications_by_field_and_direction(): void
    {
        [$user, $team] = $this->adminWithToken();
        Communication::factory()->forTeamAndUser($team, $user)->email()->create([
            'subject' => 'Zulu',
        ]);
        Communication::factory()->forTeamAndUser($team, $user)->email()->create([
            'subject' => 'Alpha',
        ]);
        $created = $team->createApiToken('ERP', '*');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->getJson('/api/team/communications?sort=subject&order=asc')
            ->assertOk()
            ->assertJsonPath('data.0.subject', 'Alpha')
            ->assertJsonPath('data.1.subject', 'Zulu');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->getJson('/api/team/communications?sort=unknown&order=sideways')
            ->assertStatus(422);
    }

    public function test_links_existing_contact_by_email(): void
    {
        Queue::fake();
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        [$user, $team, $token] = $this->adminWithToken();
        $statusId = ContactStatus::query()->value('id');

        $contact = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Ada',
            'email' => 'ada@example.test',
            'creator_id' => $user->id,
            'status_id' => $statusId,
            'country' => 724,
            'language' => 'es',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/communications', [
                'channel' => 'email',
                'recipient_email' => 'ada@example.test',
                'subject' => 'Linked',
                'message' => 'Hello Ada',
            ])
            ->assertCreated()
            ->assertJsonPath('data.contact.id', $contact->id);
    }

    public function test_email_attachments_are_stored(): void
    {
        Queue::fake();
        Storage::fake('public');
        [, , $token] = $this->adminWithToken();

        $file = UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/communications', [
                'channel' => CommunicationChannel::Email->value,
                'recipient_email' => 'ada@example.test',
                'subject' => 'With file',
                'message' => 'See attachment',
                'attachments' => [$file],
            ], [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
            ])
            ->assertCreated()
            ->assertJsonPath('data.attachments.0.file_name', 'invoice.pdf');

        $communication = Communication::query()->first();
        $this->assertNotNull($communication);
        $this->assertSame(1, $communication->getMedia('attachments')->count());
    }

    public function test_attachment_downloads_through_the_api(): void
    {
        Queue::fake();
        Storage::fake('public');
        [, , $token] = $this->adminWithToken();

        $file = UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/communications', [
                'channel' => CommunicationChannel::Email->value,
                'recipient_email' => 'ada@example.test',
                'subject' => 'With file',
                'message' => 'See attachment',
                'attachments' => [$file],
            ], [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
            ])
            ->assertCreated();

        $communication = Communication::query()->first();
        $media = $communication?->getMedia('attachments')->first();
        $this->assertNotNull($communication);
        $this->assertNotNull($media);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->get('/api/communications/'.$communication->id.'/attachments/'.$media->id)
            ->assertOk()
            ->assertDownload('invoice.pdf');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/'.$communication->id.'/attachments/999999')
            ->assertNotFound();
    }

    public function test_attachment_downloads_with_a_worker_signature(): void
    {
        Queue::fake();
        Storage::fake('public');
        [, , $token] = $this->adminWithToken();

        $file = UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/communications', [
                'channel' => CommunicationChannel::Email->value,
                'recipient_email' => 'ada@example.test',
                'subject' => 'With file',
                'message' => 'See attachment',
                'attachments' => [$file],
            ], [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
            ])
            ->assertCreated();

        $communication = Communication::query()->first();
        $media = $communication?->getMedia('attachments')->first();
        $this->assertNotNull($communication);
        $this->assertNotNull($media);

        $path = '/api/communications/'.$communication->id.'/attachments/'.$media->id;
        $this->flushHeaders();
        Auth::logout();
        Auth::forgetGuards();

        $this->getJson($path)->assertUnauthorized();

        $this->get($path.'?expires='.now()->addMinute()->getTimestamp().'&signature=not-valid')
            ->assertUnauthorized();

        $expired = now()->subMinute()->getTimestamp();
        $this->get($path.'?expires='.$expired.'&signature='.MediaFetchSignature::sign($communication->id, $media->id, $expired))
            ->assertUnauthorized();

        $signed = MediaFetchSignature::url('https://media.test', $communication->id, $media->id);
        $query = parse_url($signed, PHP_URL_QUERY);

        $this->get($path.'?'.$query)
            ->assertOk()
            ->assertDownload('invoice.pdf');
    }

    public function test_whatsapp_attachments_are_stored(): void
    {
        Queue::fake();
        Storage::fake('public');
        [, , $token] = $this->adminWithToken();

        $file = UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/communications', [
                'channel' => CommunicationChannel::WhatsApp->value,
                'recipient_phone' => '+34 600 111 222',
                'message' => 'See attachment',
                'attachments' => [$file],
            ], [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
            ])
            ->assertCreated()
            ->assertJsonPath('data.channel', 'whatsapp')
            ->assertJsonPath('data.attachments.0.file_name', 'invoice.pdf');

        $communication = Communication::query()->first();
        $this->assertNotNull($communication);
        $this->assertSame(1, $communication->getMedia('attachments')->count());
    }

    public function test_sms_rejects_attachments(): void
    {
        Queue::fake();
        Storage::fake('public');
        [, , $token] = $this->adminWithToken();

        $file = UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/communications', [
                'channel' => CommunicationChannel::Sms->value,
                'recipient_phone' => '34600111222',
                'message' => 'See attachment',
                'attachments' => [$file],
            ], [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attachments']);
    }

    public function test_rejects_more_than_fifty_attachments(): void
    {
        Queue::fake();
        Storage::fake('public');
        [, , $token] = $this->adminWithToken();

        $files = [];
        for ($i = 0; $i < 51; $i++)
        {
            $files[] = UploadedFile::fake()->create("file-{$i}.pdf", 10, 'application/pdf');
        }

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/communications', [
                'channel' => CommunicationChannel::Email->value,
                'recipient_email' => 'ada@example.test',
                'subject' => 'Too many files',
                'message' => 'See attachments',
                'attachments' => $files,
            ], [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attachments']);
    }

    public function test_docs_token_requires_authentication(): void
    {
        $this->getJson('/api/communications/docs-token')->assertUnauthorized();
    }

    public function test_docs_token_returns_team_api_token_when_present(): void
    {
        [, $team, $token] = $this->adminWithToken();
        $created = $team->createApiToken('Docs', '*');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/docs-token')
            ->assertOk()
            ->assertJsonPath('data.api_token', $created['plain']);
    }

    public function test_docs_token_is_null_when_team_has_no_api_token(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/docs-token')
            ->assertOk()
            ->assertJsonPath('data.api_token', null);
    }

    public function test_can_read_and_update_communication_sender(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/sender')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.can_update', true)
            ->assertJsonPath('data.required_include', 'include:spf.revisionalpha.com')
            ->assertJsonPath('data.example_txt', 'v=spf1 include:spf.revisionalpha.com -all')
            ->assertJsonPath('data.spf', null);

        $team->setSetting('mailer_from_name', 'Campañas');
        $team->setSetting('mailer_from_address', 'news@example.test');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/sender')
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.from_name', 'Campañas')
            ->assertJsonPath('data.from_address', 'news@example.test')
            ->assertJsonPath('data.spf.domain', 'example.test');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/communications/sender', [
                'mail_from_name' => 'Avisos Idoneo',
                'mail_from_address' => 'avisos@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.from_name', 'Avisos Idoneo')
            ->assertJsonPath('data.from_address', 'avisos@example.test')
            ->assertJsonPath('data.spf.domain', 'example.test');

        $fresh = $team->fresh();
        $this->assertSame('Avisos Idoneo', $fresh->getSetting('mail_from_name'));
        $this->assertSame('avisos@example.test', $fresh->getSetting('mail_from_address'));
        $this->assertSame('Avisos Idoneo', $fresh->getCommunicationEmailSender()['from_name']);
        $this->assertSame('avisos@example.test', $fresh->getCommunicationEmailSender()['from_address']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/communications/sender', [
                'mail_from_name' => '',
                'mail_from_address' => 'no-es-un-email',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mail_from_name', 'mail_from_address']);
    }

    public function test_sender_dns_check_reports_spf_and_mailbaby_record(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/sender/dns?email=hola@example.test')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.domain', 'example.test')
            ->assertJsonPath('data.mb.host', '_mb.example.test')
            ->assertJsonPath('data.mb.ok', false)
            ->assertJsonPath('data.required_include', 'include:spf.revisionalpha.com')
            ->assertJsonPath('data.example_txt', 'v=spf1 include:spf.revisionalpha.com -all');
    }

    public function test_email_log_returns_the_provider_delivery_record(): void
    {
        [, $team, $token] = $this->adminWithToken();
        config(['services.mailbaby.api_key' => 'test-key']);
        $communication = Communication::factory()->forTeamAndUser($team)->email()->create([
            'recipient_email' => 'ada@example.test',
            'subject' => 'Invoice',
            'status' => CommunicationStatus::Sent,
            'sent_at' => now(),
            'metadata' => [
                'email_provider' => 'mailbaby',
                'provider_message_id' => '1a0b9f105f6000dfc3',
            ],
        ]);

        $this->mock(MailBabyService::class, function ($mock): void
        {
            $mock->shouldReceive('findDeliveryRecord')
                ->once()
                ->andReturn([
                    'found' => true,
                    'id' => '1a0b9f105f6000dfc3',
                    'delivered' => true,
                    'code' => 250,
                    'response' => '250 OK',
                    'created' => now()->toIso8601String(),
                    'from' => 'Avisos <avisos@example.test>',
                    'to' => 'ada@example.test',
                ]);
        });

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/'.$communication->id.'/log')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.delivered', true)
            ->assertJsonPath('data.code', 250)
            ->assertJsonPath('data.response', '250 OK')
            ->assertJsonPath('data.email_provider', 'mailbaby')
            ->assertJsonPath('data.from', 'Avisos <avisos@example.test>')
            ->assertJsonPath('data.to', 'ada@example.test');
    }

    public function test_email_log_without_a_send_id_does_not_borrow_another_delivery(): void
    {
        [, $team, $token] = $this->adminWithToken();
        config(['services.mailbaby.api_key' => 'test-key']);
        $communication = Communication::factory()->forTeamAndUser($team)->email()->create([
            'recipient_email' => 'diego@revisionalpha.com',
            'subject' => 'Tu factura',
            'status' => CommunicationStatus::Pending,
            'from_name' => 'Diaz Williams S.R.L.',
            'from_address' => 'info@diazwilliams.com.ar',
        ]);

        $this->mock(MailBabyService::class, function ($mock): void
        {
            $mock->shouldNotReceive('findDeliveryRecord');
        });

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/'.$communication->id.'/log')
            ->assertOk()
            ->assertJsonPath('data.found', false)
            ->assertJsonPath('data.delivered', null)
            ->assertJsonPath('data.from', null)
            ->assertJsonPath('data.to', null)
            ->assertJsonPath('data.id', null);
    }

    public function test_communication_sender_requires_authentication(): void
    {
        $this->getJson('/api/communications/1/log')->assertUnauthorized();
        $this->getJson('/api/communications/sender')->assertUnauthorized();
        $this->getJson('/api/communications/sender/dns?email=hola@example.test')->assertUnauthorized();
        $this->putJson('/api/communications/sender', [
            'mail_from_name' => 'Avisos',
            'mail_from_address' => 'avisos@example.test',
        ])->assertUnauthorized();
    }

    public function test_channels_endpoint_returns_configuration_flags(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/communications/channels')
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'data' => [
                    'email' => ['configured', 'from_name', 'from_address'],
                    'whatsapp' => ['configured'],
                    'sms' => ['configured'],
                ],
            ]);
    }
}
