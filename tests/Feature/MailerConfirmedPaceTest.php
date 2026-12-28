<?php

namespace Tests\Feature;

use App\Enums\EmailPlan;
use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageDelivery;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\MessageTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MailerConfirmedPaceTest extends TestCase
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

        config([
            'services.email.delay.random_seconds' => 0,
            'services.email.delay.confirmed_spacing_seconds' => 12,
            'services.email.delay.confirmed_error_spacing_seconds' => 20,
            'services.email.delay.unconfirmed_spacing_seconds' => 20,
            'services.email.delay.error_spacing_seconds' => 60,
            'services.email.delay.adaptive_start_seconds' => 30,
            'services.email.delay.adaptive_min_seconds' => 12,
            'services.email.delay.adaptive_max_seconds' => 900,
        ]);
    }

    public function test_confirmed_recipients_are_scheduled_several_times_per_minute(): void
    {
        $this->travelTo(now()->startOfSecond());
        $message = $this->complimentaryMessageWithHistory('confirmed-fast');
        $contacts = Contact::query()->where('team_id', $message->team_id)->orderBy('id')->get();

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $times = MessageDelivery::query()
            ->where('message_id', $message->id)
            ->orderBy('scheduled_for')
            ->pluck('scheduled_for');

        $this->assertCount(2, $times);
        $this->assertSame(12, (int) $message->started_at->diffInSeconds($times[0]));
        $this->assertSame(12, (int) $times[0]->diffInSeconds($times[1]));
        $this->assertSame(5, $message->team->fresh()->mailerDispatchBatch());
        $this->assertSame('300 envíos por hora', $message->fresh()->currentSendPaceText());
        $this->assertSame(
            [$contacts[0]->id, $contacts[1]->id],
            MessageDelivery::query()->where('message_id', $message->id)->orderBy('scheduled_for')->pluck('contact_id')->all(),
        );
    }

    public function test_unconfirmed_recipients_use_their_own_faster_gap(): void
    {
        $this->travelTo(now()->startOfSecond());
        $message = $this->complimentaryMessage('cold-slow');
        $message->team->setSetting('mailer_adaptive_spacing_seconds', 720, [
            'type' => 'integer',
            'group' => 'mailer',
        ]);

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $times = MessageDelivery::query()
            ->where('message_id', $message->id)
            ->orderBy('scheduled_for')
            ->pluck('scheduled_for');

        $this->assertCount(2, $times);
        $this->assertSame(20, (int) $message->started_at->diffInSeconds($times[0]));
        $this->assertSame(20, (int) $times[0]->diffInSeconds($times[1]));
        $this->assertSame('180 envíos por hora', $message->fresh()->currentSendPaceText());
    }

    public function test_contacts_with_a_prior_error_use_a_separate_slower_gap(): void
    {
        $this->travelTo(now()->startOfSecond());
        $message = $this->complimentaryMessage('prior-error');
        foreach (Contact::query()->where('team_id', $message->team_id)->orderBy('id')->get() as $contact)
        {
            $this->markFailed($message, $contact);
        }

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $times = MessageDelivery::query()
            ->where('message_id', $message->id)
            ->orderBy('scheduled_for')
            ->pluck('scheduled_for');

        $this->assertCount(2, $times);
        $this->assertSame(60, (int) $message->started_at->diffInSeconds($times[0]));
        $this->assertSame(60, (int) $times[0]->diffInSeconds($times[1]));
        $this->assertSame('60 envíos por hora', $message->fresh()->currentSendPaceText());
    }

    public function test_received_contacts_with_an_earlier_error_stay_at_several_per_minute(): void
    {
        $this->travelTo(now()->startOfSecond());
        $message = $this->complimentaryMessage('received-error');
        foreach (Contact::query()->where('team_id', $message->team_id)->orderBy('id')->get() as $contact)
        {
            $this->markReceived($message, $contact);
            $this->markFailed($message, $contact);
        }

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $times = MessageDelivery::query()
            ->where('message_id', $message->id)
            ->orderBy('scheduled_for')
            ->pluck('scheduled_for');

        $this->assertSame(20, (int) $times[0]->diffInSeconds($times[1]));
        $this->assertSame('180 envíos por hora', $message->fresh()->currentSendPaceText());
    }

    public function test_confirmed_recipients_stay_fast_after_the_adaptive_gap_widens(): void
    {
        $this->travelTo(now()->startOfSecond());
        $message = $this->complimentaryMessageWithHistory('confirmed-after-bounce');
        $message->team->setSetting('mailer_adaptive_spacing_seconds', 720, [
            'type' => 'integer',
            'group' => 'mailer',
        ]);

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $times = MessageDelivery::query()
            ->where('message_id', $message->id)
            ->orderBy('scheduled_for')
            ->pluck('scheduled_for');

        $this->assertSame(12, (int) $times[0]->diffInSeconds($times[1]));
        $this->assertSame(5, $message->team->fresh()->mailerDispatchBatch());
        $this->assertSame('300 envíos por hora', $message->fresh()->currentSendPaceText());
    }

    public function test_a_mixed_queue_sends_confirmed_contacts_first_and_then_slows_down(): void
    {
        $this->travelTo(now()->startOfSecond());
        $message = $this->complimentaryMessage('mixed-pace');
        $contacts = Contact::query()->where('team_id', $message->team_id)->orderBy('id')->get();
        $this->markReceived($message, $contacts[0]);

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $pending = MessageDelivery::query()
            ->where('message_id', $message->id)
            ->orderBy('scheduled_for')
            ->get();

        $this->assertSame($contacts[0]->id, $pending[0]->contact_id);
        $this->assertSame($contacts[1]->id, $pending[1]->contact_id);
        $this->assertSame(12, (int) $message->started_at->diffInSeconds($pending[0]->scheduled_for));
        $this->assertSame(20, (int) $pending[0]->scheduled_for->diffInSeconds($pending[1]->scheduled_for));
    }

    public function test_a_full_queue_keeps_received_unconfirmed_and_error_paces_apart(): void
    {
        $this->travelTo(now()->startOfSecond());
        $message = $this->complimentaryMessage('four-paces');
        $received = Contact::query()->where('team_id', $message->team_id)->orderBy('id')->first();
        $unconfirmed = Contact::query()->where('team_id', $message->team_id)->orderBy('id')->skip(1)->first();
        $failed = $received->replicate()->fill(['email' => 'failed-pace@example.test']);
        $failed->save();
        $this->markReceived($message, $received);
        $this->markFailed($message, $failed);

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $pending = MessageDelivery::query()
            ->where('message_id', $message->id)
            ->orderBy('scheduled_for')
            ->get();

        $this->assertSame([$received->id, $unconfirmed->id, $failed->id], $pending->pluck('contact_id')->all());
        $this->assertSame(12, (int) $message->started_at->diffInSeconds($pending[0]->scheduled_for));
        $this->assertSame(20, (int) $pending[0]->scheduled_for->diffInSeconds($pending[1]->scheduled_for));
        $this->assertSame(60, (int) $pending[1]->scheduled_for->diffInSeconds($pending[2]->scheduled_for));
    }

    private function complimentaryMessage(string $prefix): Message
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->assignEmailPlan(EmailPlan::FREE);
        config(['humano_pricing.plan_access_team_ids' => [(int) $team->id]]);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => $prefix.' pace',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
            'min_hours_between_emails' => 0,
            'started_at' => now(),
        ]);

        foreach ([1, 2] as $index)
        {
            Contact::factory()->create([
                'team_id' => $team->id,
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
                'email' => $prefix.$index.'@example.test',
            ]);
        }

        return $message;
    }

    private function complimentaryMessageWithHistory(string $prefix): Message
    {
        $message = $this->complimentaryMessage($prefix);
        foreach (Contact::query()->where('team_id', $message->team_id)->orderBy('id')->get() as $contact)
        {
            $this->markReceived($message, $contact);
        }

        return $message;
    }

    private function markReceived(Message $message, Contact $contact): void
    {
        $prior = Message::withoutGlobalScopes()->create([
            'team_id' => $message->team_id,
            'name' => 'Prior '.$contact->id,
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);
        MessageDelivery::query()->create([
            'team_id' => $message->team_id,
            'message_id' => $prior->id,
            'contact_id' => $contact->id,
            'status_id' => 2,
            'sent_at' => now()->subDay(),
            'delivered_at' => now()->subDay(),
            'scheduled_for' => now()->subDay(),
        ]);
    }

    private function markFailed(Message $message, Contact $contact): void
    {
        $prior = Message::withoutGlobalScopes()->create([
            'team_id' => $message->team_id,
            'name' => 'Failed '.$contact->id,
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>Hi</p>',
        ]);
        MessageDelivery::query()->create([
            'team_id' => $message->team_id,
            'message_id' => $prior->id,
            'contact_id' => $contact->id,
            'status_id' => 4,
            'sent_at' => now()->subDays(2),
            'scheduled_for' => now()->subDays(2),
            'error_type' => 'bounce',
            'bounced_at' => now()->subDays(2),
        ]);
    }
}
