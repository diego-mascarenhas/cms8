<?php

namespace Tests\Feature;

use App\Jobs\SendMessageCampaignJob;
use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageDelivery;
use App\Models\User;
use App\Services\Mail\CampaignMessageApiService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\MessageTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CampaignSpamPauseTest extends TestCase
{
    use RefreshDatabase;

    private const SPAM_ERROR = 'Expected response code "250" but got code "550", with message "550 This message was classified as rSPAM and may not be delivered https://mail.outboundspamprotec"';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
            MessageTypeSeeder::class,
        ]);
    }

    public function test_provider_spam_rejection_matches_the_mailbaby_550(): void
    {
        $this->assertTrue(Message::isProviderSpamRejection(self::SPAM_ERROR));
        $this->assertFalse(Message::isProviderSpamRejection('550 5.1.1 The email account that you tried to reach does not exist.'));
        $this->assertFalse(Message::isCriticalError(self::SPAM_ERROR));
        $this->assertFalse(Message::isProviderSpamRejection('Connection to "relay.outboundspamprotection.com:587" timed out.'));
        $this->assertTrue(Message::isCriticalError('Connection to "relay.outboundspamprotection.com:587" timed out.'));
    }

    public function test_provider_blocks_are_not_recipient_errors_or_proof_of_receipt(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $current = $this->spamPausedMessage($team->id);
        $prior = $this->spamPausedMessage($team->id);
        $known = $this->contact($user, 'known@acme.test');
        $unknown = $this->contact($user, 'unknown@acme.test');
        $ids = [$known->id, $unknown->id];

        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $prior->id,
            'contact_id' => $known->id,
            'status_id' => 2,
            'delivered_at' => now()->subDay(),
        ]);

        $blocked = $this->spamPausedMessage($team->id);
        foreach ([$known, $unknown] as $contact)
        {
            MessageDelivery::query()->create([
                'team_id' => $team->id,
                'message_id' => $blocked->id,
                'contact_id' => $contact->id,
                'status_id' => 4,
                'sent_at' => now(),
                'error_type' => 'smtp_error',
                'error_message' => $contact->is($known) ? self::SPAM_ERROR : null,
                'bounce_reason' => $contact->is($unknown) ? '550 Classified as SPAM' : null,
            ]);
        }

        $this->assertSame([$known->id => 0, $unknown->id => 2], $current->deliveryPriorities($ids));

        $bounce = $this->spamPausedMessage($team->id);
        foreach ($ids as $id)
        {
            MessageDelivery::query()->create([
                'team_id' => $team->id,
                'message_id' => $bounce->id,
                'contact_id' => $id,
                'status_id' => 4,
                'bounced_at' => now(),
                'error_type' => 'bounce',
                'error_message' => '550 5.1.1 User unknown',
            ]);
        }

        $this->assertSame([$known->id => 1, $unknown->id => 3], $current->deliveryPriorities($ids));
    }

    public function test_a_relay_timeout_does_not_pause_the_campaign_as_spam(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $message = Message::withoutGlobalScopes()->create([
            'name' => 'Structured',
            'type_id' => 1,
            'text' => 'Hello',
            'team_id' => $team->id,
            'status_id' => 1,
            'started_at' => now()->subHour(),
        ]);
        $timeout = 'Connection to "relay.outboundspamprotection.com:587" timed out.';

        foreach (['one@acme.test', 'two@acme.test'] as $email)
        {
            $delivery = MessageDelivery::query()->create([
                'team_id' => $team->id,
                'message_id' => $message->id,
                'contact_id' => $this->contact($user, $email)->id,
                'status_id' => 2,
            ]);
            $delivery->markAsError($timeout);
        }

        $this->assertTrue((bool) $message->fresh()->status_id);
        $this->assertNull($message->fresh()->pause_reason);

        $third = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'three@acme.test')->id,
            'status_id' => 2,
        ]);
        $third->markAsError($timeout);

        $this->assertFalse((bool) $message->fresh()->status_id);
        $this->assertSame(Message::PAUSE_REASON_ERRORS, $message->fresh()->pause_reason);
    }

    public function test_the_first_spam_rejection_pauses_the_campaign_and_stops_new_deliveries(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $message = Message::withoutGlobalScopes()->create([
            'name' => 'Structured',
            'type_id' => 1,
            'text' => 'Hello',
            'team_id' => $team->id,
            'status_id' => 1,
            'started_at' => now()->subHour(),
        ]);
        $sent = $this->contact($user, 'sent-person@acme.test');
        $waiting = $this->contact($user, 'waiting-person@acme.test');
        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $sent->id,
            'status_id' => 2,
            'scheduled_for' => now()->subMinute(),
        ]);

        $delivery->markAsError(self::SPAM_ERROR);

        $this->assertFalse((bool) $message->fresh()->status_id);
        $this->assertSame(Message::PAUSE_REASON_SPAM, $message->fresh()->pause_reason);
        $this->assertSame(1, MessageDelivery::query()->where('message_id', $message->id)->count());

        $api = app(CampaignMessageApiService::class);
        $row = $api->paginateDeliveries($message, '', 1, 20, 'failed')->first();
        $this->assertSame('provider_blocked', $row['status_key']);
        $this->assertSame('Bloqueado por el proveedor', $row['status_text']);
        $this->assertSame(self::SPAM_ERROR, $row['email_last_error']);
        $this->assertNotNull($row['failed_at']);
        $this->assertNotFalse($row['email_valid']);
        $this->assertSame('delivered', $api->formatDelivery($delivery->forceFill(['opened_at' => now()]))['status_key']);

        $this->artisan('campaigns:process-active', ['--message' => $message->id])->assertSuccessful();

        $this->assertSame(1, MessageDelivery::query()->where('message_id', $message->id)->count());
        $this->assertNull(
            MessageDelivery::query()->where('message_id', $message->id)->where('contact_id', $waiting->id)->first(),
        );
    }

    public function test_a_recipient_reject_does_not_pause_the_campaign(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $message = Message::withoutGlobalScopes()->create([
            'name' => 'Structured',
            'type_id' => 1,
            'text' => 'Hello',
            'team_id' => $team->id,
            'status_id' => 1,
            'started_at' => now()->subHour(),
        ]);
        $contact = $this->contact($user, 'missing-person@acme.test');
        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 2,
        ]);

        $delivery->markAsError('550 5.1.1 The email account that you tried to reach does not exist.');

        $row = app(CampaignMessageApiService::class)->formatDelivery($delivery);
        $this->assertSame('failed', $row['status_key']);
        $this->assertSame('Fallido', $row['status_text']);
        $this->assertTrue((bool) $message->fresh()->status_id);
        $this->assertNull($message->fresh()->pause_reason);
    }

    public function test_scheduled_sender_skips_a_paused_campaign(): void
    {
        Bus::fake();
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $paused = Message::withoutGlobalScopes()->create([
            'name' => 'Paused',
            'type_id' => 1,
            'text' => 'Hello',
            'team_id' => $team->id,
            'status_id' => 0,
            'started_at' => now()->subHour(),
        ]);
        $active = Message::withoutGlobalScopes()->create([
            'name' => 'Active',
            'type_id' => 1,
            'text' => 'Hello',
            'team_id' => $team->id,
            'status_id' => 1,
            'started_at' => now()->subHour(),
        ]);
        $pausedContact = $this->contact($user, 'paused-person@acme.test');
        $activeContact = $this->contact($user, 'active-person@acme.test');
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $paused->id,
            'contact_id' => $pausedContact->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinute(),
        ]);
        $activeDelivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $active->id,
            'contact_id' => $activeContact->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinute(),
        ]);

        $this->artisan('campaigns:send-scheduled')->assertSuccessful();

        Bus::assertNotDispatched(
            SendMessageCampaignJob::class,
            fn (SendMessageCampaignJob $job): bool => (int) $job->messageDelivery->message_id === (int) $paused->id,
        );
        Bus::assertDispatched(
            SendMessageCampaignJob::class,
            fn (SendMessageCampaignJob $job): bool => (int) $job->messageDelivery->id === (int) $activeDelivery->id,
        );
    }

    public function test_a_spam_pause_probes_one_delivery_per_hour(): void
    {
        Bus::fake();
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $message = $this->spamPausedMessage($team->id);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'rejected-person@acme.test')->id,
            'status_id' => 4,
            'sent_at' => now()->subHours(2),
            'scheduled_for' => now()->subHours(2),
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'first-person@acme.test')->id,
            'status_id' => 1,
            'scheduled_for' => now()->subHour(),
        ]);
        $known = $this->contact($user, 'second-person@acme.test');
        $prior = $this->spamPausedMessage($team->id);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $prior->id,
            'contact_id' => $known->id,
            'status_id' => 2,
            'sent_at' => now()->subWeek(),
            'delivered_at' => now()->subWeek(),
            'scheduled_for' => now()->subWeek(),
        ]);
        $first = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $known->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinutes(30),
        ]);

        $this->artisan('campaigns:probe-spam-pause')->assertSuccessful();
        $this->artisan('campaigns:probe-spam-pause')->assertSuccessful();

        Bus::assertDispatchedTimes(SendMessageCampaignJob::class, 1);
        Bus::assertDispatched(SendMessageCampaignJob::class, function (SendMessageCampaignJob $job) use ($first): bool
        {
            return $job->spamProbe === true
                && $job->manualResend === false
                && (int) $job->messageDelivery->id === (int) $first->id
                && $job->queue === 'track';
        });
        $this->assertFalse((bool) $message->fresh()->status_id);
        $this->assertSame(Message::PAUSE_REASON_SPAM, $message->fresh()->pause_reason);
        $this->assertStringContainsString(
            'Se prueba un envío por hora',
            (string) $message->fresh()->pauseReasonText(),
        );
    }

    public function test_a_recent_spam_rejection_waits_an_hour_before_the_probe(): void
    {
        Bus::fake();
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $message = $this->spamPausedMessage($team->id);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'rejected-person@acme.test')->id,
            'status_id' => 4,
            'sent_at' => now()->subMinutes(20),
            'scheduled_for' => now()->subMinutes(20),
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'waiting-person@acme.test')->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinute(),
        ]);

        $this->artisan('campaigns:probe-spam-pause')->assertSuccessful();

        Bus::assertNotDispatched(SendMessageCampaignJob::class);
    }

    public function test_a_manual_pause_is_not_probed(): void
    {
        Bus::fake();
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $message = Message::withoutGlobalScopes()->create([
            'name' => 'Manual',
            'type_id' => 1,
            'text' => 'Hello',
            'mail_html' => '<p>Hi</p>',
            'team_id' => $team->id,
            'status_id' => 0,
            'pause_reason' => Message::PAUSE_REASON_MANUAL,
            'started_at' => now()->subHour(),
            'min_hours_between_emails' => 0,
        ]);
        MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'manual-person@acme.test')->id,
            'status_id' => 1,
            'scheduled_for' => now()->subHour(),
        ]);

        $this->artisan('campaigns:probe-spam-pause')->assertSuccessful();

        Bus::assertNotDispatched(SendMessageCampaignJob::class);
    }

    public function test_an_accepted_probe_resumes_the_campaign_and_reschedules_the_queue(): void
    {
        Mail::fake();
        config([
            'services.mailbaby.enabled' => false,
            'humano_pricing.plan_access_team_ids' => [],
        ]);
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        config(['humano_pricing.plan_access_team_ids' => [(int) $team->id]]);
        $message = $this->spamPausedMessage($team->id);
        $probe = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'probe-person@acme.test')->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinute(),
        ]);
        $waiting = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'queued-person@acme.test')->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinute(),
        ]);

        $job = new SendMessageCampaignJob($probe, false, true);
        $job->handle();

        $message->refresh();
        $waiting->refresh();
        $this->assertTrue((bool) $message->status_id);
        $this->assertNull($message->pause_reason);
        $this->assertNotNull($probe->fresh()->sent_at);
        $this->assertTrue($waiting->scheduled_for->greaterThan(now()->addSeconds(10)));
        $this->assertTrue($waiting->scheduled_for->lessThan(now()->addSeconds(30)));
    }

    public function test_a_paused_campaign_does_not_send_without_the_probe_flag(): void
    {
        Mail::fake();
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $message = $this->spamPausedMessage($team->id);
        $delivery = MessageDelivery::query()->create([
            'team_id' => $team->id,
            'message_id' => $message->id,
            'contact_id' => $this->contact($user, 'held-person@acme.test')->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinute(),
        ]);

        $job = new SendMessageCampaignJob($delivery);
        $job->handle();

        Mail::assertNothingSent();
        $this->assertFalse((bool) $message->fresh()->status_id);
        $this->assertNull($delivery->fresh()->sent_at);
    }

    private function spamPausedMessage(int $teamId): Message
    {
        return Message::withoutGlobalScopes()->create([
            'name' => 'Probe',
            'type_id' => 1,
            'text' => 'Hello',
            'mail_html' => '<p>Hi</p>',
            'team_id' => $teamId,
            'status_id' => 0,
            'pause_reason' => Message::PAUSE_REASON_SPAM,
            'started_at' => now()->subHour(),
            'min_hours_between_emails' => 0,
        ]);
    }

    private function contact(User $user, string $email): Contact
    {
        return Contact::factory()->create([
            'team_id' => $user->ownedTeams()->first()->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => $email,
        ]);
    }
}
