<?php

namespace Tests\Feature\Communications;

use App\Enums\CommunicationStatus;
use App\Jobs\SendCommunicationJob;
use App\Mail\CommunicationMail;
use App\Models\Communication;
use App\Models\Conversation;
use App\Models\MailerUsageLog;
use App\Models\Team;
use App\Models\User;
use App\Services\Communications\CommunicationSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Features;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SendCommunicationJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_job_sends_mail_and_marks_sent(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Mail::fake();

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->setSetting('mail_from_address', 'billing@example.test');
        $team->setSetting('mail_from_name', 'Billing');
        $communication = Communication::factory()->forTeamAndUser($team, $user)->email()->create([
            'recipient_email' => 'ada@example.test',
            'subject' => 'Invoice',
            'message' => 'Your invoice is ready.',
        ]);

        (new SendCommunicationJob($communication->id))->handle(app(CommunicationSender::class));

        Mail::assertSent(CommunicationMail::class, function (CommunicationMail $mail) use ($communication)
        {
            return $mail->hasTo('ada@example.test')
                && $mail->hasFrom('billing@example.test')
                && $mail->communication->is($communication);
        });

        $communication->refresh();
        $this->assertSame(CommunicationStatus::Sent, $communication->status);
        $this->assertNotNull($communication->sent_at);
        $this->assertNull($communication->error_message);
        $this->assertDatabaseHas('mailer_usage_logs', [
            'team_id' => $team->id,
            'source' => 'communications',
            'count' => 1,
        ]);
        $this->assertSame(1, MailerUsageLog::query()->where('team_id', $team->id)->sum('count'));
    }

    public function test_email_job_fails_without_sender(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Mail::fake();
        config([
            'mail.from.address' => 'info@invigilando.com',
            'mail.from.name' => 'Invigilando',
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $communication = Communication::factory()->forTeamAndUser($team, $user)->email()->create();

        try
        {
            app(CommunicationSender::class)->send($communication->fresh(['team']));
            $this->fail('Expected missing sender to throw.');
        } catch (RuntimeException $exception)
        {
            $this->assertStringContainsString('remitente', $exception->getMessage());
        }

        Mail::assertNothingSent();
    }

    public function test_email_uses_this_teams_sender_after_another_team_sent(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Mail::fake();
        config([
            'mail.from.address' => 'info@invigilando.com',
            'mail.from.name' => 'Invigilando',
        ]);

        $owner = User::factory()->withPersonalTeam()->create();
        $other = $owner->ownedTeams()->first();
        $other->setSetting('mail_from_address', 'info@invigilando.com');
        $other->setSetting('mail_from_name', 'Invigilando');

        $diaz = Team::factory()->create(['user_id' => $owner->id]);
        $diaz->setSetting('mail_from_address', 'info@diazwilliams.com.ar');
        $diaz->setSetting('mail_from_name', 'Diaz Williams S.R.L.');

        $otherCommunication = Communication::factory()->forTeamAndUser($other, $owner)->email()->create([
            'recipient_email' => 'other@example.test',
            'subject' => 'Other',
            'message' => 'Other team',
        ]);
        $diazCommunication = Communication::factory()->forTeamAndUser($diaz, $owner)->email()->create([
            'recipient_email' => 'gabriel_meoli@hotmail.com',
            'subject' => 'Aviso de nuevas facturas',
            'message' => 'Facturas',
        ]);

        $sender = app(CommunicationSender::class);
        (new SendCommunicationJob($otherCommunication->id))->handle($sender);
        (new SendCommunicationJob($diazCommunication->id))->handle($sender);

        Mail::assertSent(CommunicationMail::class, function (CommunicationMail $mail) use ($diazCommunication): bool
        {
            return $mail->communication->is($diazCommunication)
                && $mail->hasFrom('info@diazwilliams.com.ar', 'Diaz Williams S.R.L.');
        });

        $diazCommunication->refresh();
        $this->assertSame('info@diazwilliams.com.ar', $diazCommunication->from_address);
        $this->assertSame('Diaz Williams S.R.L.', $diazCommunication->from_name);
    }

    public function test_email_sends_the_from_stored_on_the_communication(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Mail::fake();
        config([
            'mail.from.address' => 'info@invigilando.com',
            'mail.from.name' => 'Invigilando',
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->setSetting('mail_from_address', 'info@invigilando.com');
        $team->setSetting('mail_from_name', 'Invigilando');

        $communication = Communication::factory()->forTeamAndUser($team, $user)->email()->create([
            'recipient_email' => 'jukigraf@gmail.com',
            'subject' => 'Informe Tecnico',
            'message' => 'Informe',
            'from_name' => 'Diaz Williams S.R.L.',
            'from_address' => 'info@diazwilliams.com.ar',
        ]);

        (new SendCommunicationJob($communication->id))->handle(app(CommunicationSender::class));

        Mail::assertSent(CommunicationMail::class, function (CommunicationMail $mail) use ($communication): bool
        {
            return $mail->communication->is($communication)
                && $mail->hasFrom('info@diazwilliams.com.ar', 'Diaz Williams S.R.L.');
        });

        $communication->refresh();
        $this->assertSame('info@diazwilliams.com.ar', $communication->from_address);
        $this->assertSame('Diaz Williams S.R.L.', $communication->from_name);
    }

    public function test_email_job_uses_mailbaby_when_enabled(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Mail::fake();
        Http::fake([
            'https://api.mailbaby.net/mail/advsend' => Http::response([
                'status' => 'ok',
                'text' => '1a0b9f105f6000dfc3',
            ], 200),
        ]);

        config([
            'services.mailbaby.enabled' => true,
            'services.mailbaby.api_key' => 'test-key',
            'services.mailbaby.api_url' => 'https://api.mailbaby.net',
            'services.mailbaby.order_id' => 80474,
            'services.go.url' => 'https://go.idoneo.dev',
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->setSetting('mail_from_address', 'billing@example.test');
        $team->setSetting('mail_from_name', 'Billing');
        $communication = Communication::factory()->forTeamAndUser($team, $user)->email()->create([
            'recipient_email' => 'ada@example.test',
            'subject' => 'Invoice',
            'message' => "Your invoice is ready.\nhttps://idoneo.dev",
        ]);

        (new SendCommunicationJob($communication->id))->handle(app(CommunicationSender::class));

        Mail::assertNothingSent();
        Http::assertSent(function ($request)
        {
            return $request->url() === 'https://api.mailbaby.net/mail/advsend'
                && (int) $request['id'] === 80474
                && $request['to'] === 'ada@example.test'
                && str_contains((string) $request['from'], 'billing@example.test')
                && str_contains((string) $request['body'], 'https://go.idoneo.dev/communications/track/')
                && str_contains((string) $request['body'], '/click');
        });

        $communication->refresh();
        $this->assertSame(CommunicationStatus::Sent, $communication->status);
        $this->assertSame('mailbaby', $communication->metadata['email_provider'] ?? null);
        $this->assertSame('1a0b9f105f6000dfc3', $communication->metadata['provider_message_id'] ?? null);
        $this->assertSame(
            'https://go.idoneo.dev/communications/track/'.$communication->trackingToken(),
            $communication->trackingUrl(),
        );
    }

    public function test_whatsapp_job_sends_media_like_assistant(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Storage::fake('public');
        config([
            'whatsapp.driver' => 'local',
            'whatsapp.local.base_url' => 'http://baileys.test',
            'whatsapp.local.webhook_secret' => '',
        ]);
        Http::fake([
            'http://baileys.test/*' => Http::response(['id' => 'wa-media-1', 'success' => true], 200),
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->setSetting('whatsapp_service_url', 'http://baileys.test');
        $communication = Communication::factory()->forTeamAndUser($team, $user)->whatsapp()->create([
            'recipient_phone' => '34600111222',
            'message' => 'Adjuntamos la factura',
        ]);
        $communication->addMedia(UploadedFile::fake()->create('factura.pdf', 80, 'application/pdf'))
            ->toMediaCollection('attachments');

        Conversation::create([
            'message_sid' => 'wa_in_'.uniqid(),
            'channel' => 'whatsapp',
            'from' => '34600111222',
            'to' => '34900000000',
            'body' => 'Hola',
            'status' => 'received',
            'direction' => 'inbound',
        ]);

        (new SendCommunicationJob($communication->id))->handle(app(CommunicationSender::class));

        Http::assertSent(function ($request): bool
        {
            if (! str_contains($request->url(), '/send-media'))
            {
                return false;
            }

            $data = $request->data();

            return ($data['to'] ?? '') === '34600111222'
                && ($data['caption'] ?? '') === 'Adjuntamos la factura'
                && ($data['media_file_name'] ?? '') === 'factura.pdf';
        });

        $communication->refresh();
        $this->assertSame(CommunicationStatus::Sent, $communication->status);
    }

    public function test_whatsapp_job_does_not_record_mailer_usage(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $communication = Communication::factory()->forTeamAndUser($team, $user)->whatsapp()->create();

        $communication->markSent();

        $this->assertSame(CommunicationStatus::Sent, $communication->fresh()->status);
        $this->assertSame(0, MailerUsageLog::query()->where('team_id', $team->id)->count());
    }

    public function test_job_failed_marks_communication_failed(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $communication = Communication::factory()->forTeamAndUser($team, $user)->email()->create();

        $job = new SendCommunicationJob($communication->id);
        $job->failed(new RuntimeException('SMTP down'));

        $communication->refresh();
        $this->assertSame(CommunicationStatus::Failed, $communication->status);
        $this->assertSame('SMTP down', $communication->error_message);
    }

    public function test_job_rethrows_sender_errors_for_retry(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $communication = Communication::factory()->forTeamAndUser($team, $user)->whatsapp()->create();

        $sender = Mockery::mock(CommunicationSender::class);
        $sender->shouldReceive('send')->once()->andThrow(new RuntimeException('Twilio timeout'));

        try
        {
            (new SendCommunicationJob($communication->id))->handle($sender);
            $this->fail('Expected the sender error to be rethrown.');
        } catch (RuntimeException $exception)
        {
            $this->assertSame('Twilio timeout', $exception->getMessage());
        }

        $communication->refresh();
        $this->assertSame(CommunicationStatus::Pending, $communication->status);
        $this->assertSame('Twilio timeout', $communication->error_message);
    }
}
