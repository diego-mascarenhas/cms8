<?php

namespace Tests\Feature;

use App\Enums\EmailPlan;
use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\Message;
use App\Models\MessageDelivery;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\MessageTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MailerServiceRankTest extends TestCase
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
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);
    }

    public function test_active_services_go_before_former_services_and_contacts_without_services(): void
    {
        $this->travelTo(now()->startOfSecond());
        [$message, $contacts] = $this->campaignWithContacts();
        $this->attachService($contacts[2], 4);
        $this->attachService($contacts[1], 1);
        $this->markReceived($message, $contacts[0]);

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $this->assertSame(
            [$contacts[2]->id, $contacts[1]->id, $contacts[0]->id],
            MessageDelivery::query()->where('message_id', $message->id)->orderBy('scheduled_for')->pluck('contact_id')->all(),
        );
    }

    public function test_inside_the_same_service_group_confirmed_receipt_still_goes_first(): void
    {
        $this->travelTo(now()->startOfSecond());
        [$message, $contacts] = $this->campaignWithContacts();
        $this->attachService($contacts[0], 4);
        $this->attachService($contacts[1], 4);
        $this->markReceived($message, $contacts[1]);

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $this->assertSame(
            [$contacts[1]->id, $contacts[0]->id, $contacts[2]->id],
            MessageDelivery::query()->where('message_id', $message->id)->orderBy('scheduled_for')->pluck('contact_id')->all(),
        );
    }

    public function test_a_deleted_past_service_still_ranks_ahead_of_contacts_without_services(): void
    {
        $this->travelTo(now()->startOfSecond());
        [$message, $contacts] = $this->campaignWithContacts();
        $service = $this->attachService($contacts[1], 1);
        $service->delete();

        Artisan::call('campaigns:process-active', ['--message' => $message->id]);

        $this->assertSame(
            [$contacts[1]->id, $contacts[0]->id, $contacts[2]->id],
            MessageDelivery::query()->where('message_id', $message->id)->orderBy('scheduled_for')->pluck('contact_id')->all(),
        );
    }

    /**
     * @return array{0: Message, 1: \Illuminate\Support\Collection<int, Contact>}
     */
    private function campaignWithContacts(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->assignEmailPlan(EmailPlan::SCALE);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'service rank',
            'text' => 'Subject line here',
            'type_id' => 1,
            'status_id' => 1,
            'mail_html' => '<p>Hi</p>',
            'min_hours_between_emails' => 0,
            'started_at' => now(),
        ]);

        $contacts = collect(['none', 'former', 'active'])->map(fn (string $label): Contact => Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'email' => $label.'@example.test',
        ]));

        return [$message, $contacts];
    }

    private function attachService(Contact $contact, int $status): Service
    {
        $enterprise = Enterprise::withoutEvents(fn () => Enterprise::factory()->create([
            'team_id' => $contact->team_id,
            'type_id' => 1,
            'status_id' => 1,
            'payment_type_id' => null,
            'invoice_type_id' => null,
            'creator_id' => $contact->creator_id,
            'responsible_id' => $contact->responsible_id,
        ]));
        $contact->enterprises()->attach($enterprise->id);

        return Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'operation' => 'sell',
            'description' => 'Hosting',
            'status' => $status,
            'price' => 10,
            'frequency' => 12,
        ]);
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
}
