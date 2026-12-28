<?php

namespace Tests\Feature;

use App\Jobs\SendMessageCampaignJob;
use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageDelivery;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\MessageTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CampaignMissingEmailTest extends TestCase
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
    }

    public function test_an_active_campaign_does_not_queue_a_contact_without_email(): void
    {
        [$user, $message] = $this->activeCampaign();
        $this->contact($user, 'kept@example.test');
        $this->contact($user, null);

        $this->artisan('campaigns:process-active', ['--message' => $message->id])->assertSuccessful();

        $this->assertSame(1, MessageDelivery::query()->where('message_id', $message->id)->count());
        $this->assertSame(
            'kept@example.test',
            MessageDelivery::query()->where('message_id', $message->id)->first()?->contact?->email,
        );
    }

    public function test_the_send_job_discards_a_pending_delivery_without_email_and_does_not_attempt_it(): void
    {
        Mail::fake();
        [$user, $message] = $this->activeCampaign();
        $contact = $this->contact($user, null);
        $delivery = MessageDelivery::query()->create([
            'team_id' => $message->team_id,
            'message_id' => $message->id,
            'contact_id' => $contact->id,
            'status_id' => 1,
            'scheduled_for' => now()->subMinute(),
        ]);

        (new SendMessageCampaignJob($delivery))->handle();

        Mail::assertNothingSent();
        $this->assertNull(MessageDelivery::query()->find($delivery->id));
    }

    /**
     * @return array{0: User, 1: Message}
     */
    private function activeCampaign(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Sin correo',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
            'min_hours_between_emails' => 0,
            'started_at' => now(),
        ]);

        return [$user, $message];
    }

    private function contact(User $user, ?string $email): Contact
    {
        return Contact::factory()->create([
            'team_id' => $user->ownedTeams()->first()->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => $email,
        ]);
    }
}
