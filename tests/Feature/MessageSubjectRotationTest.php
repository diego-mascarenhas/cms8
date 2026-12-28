<?php

namespace Tests\Feature;

use App\Jobs\SendMessageCampaignJob;
use App\Mail\MessageDeliveryMail;
use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageDelivery;
use App\Models\Team;
use App\Models\Template;
use App\Models\User;
use App\Support\MessageSubjectRotation;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\MessageVersionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MessageSubjectRotationTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class]);
        $this->team = User::factory()->withPersonalTeam()->create()->ownedTeams()->firstOrFail();
        $this->team->setSetting('mailer_from_name', 'Sender');
        $this->team->setSetting('mailer_from_address', 'sender@acme.test');
        config([
            'humano_pricing.plan_access_team_ids' => [(int) $this->team->id],
            'services.mailbaby.enabled' => false,
        ]);
    }

    public function test_smtp_rotates_in_delivery_order_across_batches_and_manual_sends(): void
    {
        $message = $this->message();
        $first = $this->delivery($message, 'Ana');
        $second = $this->delivery($message, 'Luis');
        $this->assertSame(0, $message->versions()->count());

        (new SendMessageCampaignJob($second))->handle();
        (new SendMessageCampaignJob($first))->handle();
        $message->update(['status_id' => false]);
        $third = $this->delivery($message, 'Mia');
        (new SendMessageCampaignJob($third, manualResend: true))->handle();

        $version = $message->versions()->sole();
        $this->assertSame($message->metadata, $version->metadata);
        $this->assertSame($message->mail_html, $version->mail_html);
        Mail::assertSent(MessageDeliveryMail::class, 3);
        foreach ([[$first, 'A', 'Hola Ana'], [$second, 'B', 'Buenas Luis'], [$third, 'A', 'Hola Mia']] as [$row, $key, $subject])
        {
            $row->refresh();
            $this->assertSame($version->id, $row->message_version_id);
            $this->assertSame($key, $row->subject_variant);
            $this->assertSame($subject, $row->subject);
            $mail = Mail::sent(MessageDeliveryMail::class, fn ($mail): bool => $mail->hasTo($row->contact->email))->sole();
            $this->assertSame($subject, $mail->build()->subject);
            $mail->assertSeeInHtml('Contenido '.$row->contact->name);
        }
    }

    public function test_failed_api_attempt_and_retry_use_the_same_personalized_subject_and_resolved_template(): void
    {
        config([
            'services.mailbaby.enabled' => true,
            'services.mailbaby.api_key' => 'fake',
            'services.email.fallback_to_smtp' => false,
        ]);
        Http::fake(['*' => Http::sequence()->push('Try later', 503)->push(['text' => 'accepted'])]);
        $template = Template::query()->create([
            'team_id' => $this->team->id,
            'name' => 'Original',
            'status_id' => 1,
            'gjs_data' => ['html' => '<p>Original {{name}}</p>'],
        ]);
        $message = $this->message();
        $message->update(['mail_html' => null, 'template_id' => $template->id]);
        $this->seed(MessageVersionSeeder::class);
        $version = $message->versions()->sole();
        $this->delivery($message, 'Ana');
        $row = $this->delivery($message, 'Luis');

        try
        {
            (new SendMessageCampaignJob($row))->handle();
            $this->fail('The fake provider rejected the first attempt.');
        } catch (\Exception $exception)
        {
            $this->assertStringContainsString('Try later', $exception->getMessage());
        }

        $row->refresh();
        $this->assertSame($version->id, $row->message_version_id);
        $this->assertSame('B', $row->subject_variant);
        $this->assertSame('Buenas Luis', $row->subject);
        $template->update(['gjs_data' => ['html' => '<p>Edited</p>']]);
        $message->update(['name' => 'Edited', 'metadata' => null]);
        $row->contact->update(['name' => 'Lucas']);
        (new SendMessageCampaignJob($row->fresh()))->handle();

        $this->assertSame('mailbaby', $row->fresh()->email_provider);
        $this->assertSame(1, $message->versions()->count());
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request])
        {
            $this->assertSame('Buenas Luis', $request['subject']);
            $this->assertStringContainsString('Original ', $request['body']);
            $this->assertStringNotContainsString('Edited', $request['body']);
        }
        Mail::assertNothingSent();
    }

    public function test_changed_content_creates_a_new_version_and_manual_resend_keeps_the_original_text_fallback(): void
    {
        $message = $this->message();
        $message->update(['mail_html' => null, 'text' => 'Antes {{nombre}}']);
        $first = $this->delivery($message, 'Ana');
        (new SendMessageCampaignJob($first))->handle();
        $message->update(['text' => 'Después {{nombre}}']);
        $next = $this->delivery($message, 'Luis');
        (new SendMessageCampaignJob($next))->handle();
        $first->update(['delivered_at' => null, 'status_id' => 1]);
        (new SendMessageCampaignJob($first, manualResend: true))->handle();

        $this->assertSame([2, 1], $message->versions()->pluck('version')->all());
        $this->assertSame(1, $first->fresh()->messageVersion->version);
        $this->assertSame(2, $next->fresh()->messageVersion->version);
        Mail::sent(MessageDeliveryMail::class)->last()->assertSeeInHtml('Antes Ana');
    }

    public function test_a_stale_worker_cannot_overwrite_an_assignment_and_new_subjects_create_a_new_version(): void
    {
        $message = $this->message();
        $first = $this->delivery($message, 'Ana');
        $stale = $first->fresh(['message', 'contact']);
        $this->assertTrue($first->prepareForSending());
        $stale->contact->name = 'Different';
        $this->assertFalse($stale->prepareForSending());
        $this->assertSame('Hola Ana', $first->fresh()->subject);

        $metadata = $message->metadata;
        $metadata['subjects']['B'] = 'Nuevo {{name}}';
        $message->update(['metadata' => $metadata]);
        $second = $this->delivery($message, 'Luis');
        (new SendMessageCampaignJob($second))->handle();

        $this->assertSame('Buenas {{nombre}}', $first->fresh()->messageVersion->metadata['subjects']['B']);
        $this->assertSame(2, $second->fresh()->messageVersion->version);
        $this->assertSame('Nuevo Luis', $second->fresh()->subject);
    }

    public function test_all_five_subjects_reach_the_api_and_smtp_fallback_uses_the_same_selection(): void
    {
        config([
            'services.mailbaby.enabled' => true,
            'services.mailbaby.api_key' => 'fake',
            'services.email.fallback_to_smtp' => true,
        ]);
        Http::fake(['*' => Http::response('Temporary failure', 503)]);
        $message = $this->message();
        $metadata = $message->metadata;
        $metadata['subjects'] = ['E' => 'Cinco', 'D' => 'Cuatro', 'C' => 'Tres'] + $metadata['subjects'];
        $message->update(['metadata' => $metadata]);
        $expected = ['A' => 'Hola Ana', 'B' => 'Buenas Luis', 'C' => 'Tres', 'D' => 'Cuatro', 'E' => 'Cinco'];
        foreach (['Ana', 'Luis', 'Sofia', 'Alex', 'David'] as $index => $name)
        {
            $row = $this->delivery($message, $name);
            (new SendMessageCampaignJob($row))->handle();
            $variant = array_keys($expected)[$index];
            $this->assertSame($variant, $row->fresh()->subject_variant);
            $this->assertSame($expected[$variant], Http::recorded()->last()[0]['subject']);
            $this->assertSame($expected[$variant], Mail::sent(MessageDeliveryMail::class)->last()->build()->subject);
        }
        $this->assertSame(1, $message->versions()->count());
    }

    public function test_scheduler_balances_each_campaign_independently_and_rechecks_opt_in_before_sending(): void
    {
        $prior = $this->message();
        $this->delivery($prior, 'Ana');
        $message = $this->message();
        $message->update(['started_at' => now(), 'min_hours_between_emails' => 0]);
        $this->artisan('campaigns:process-active', ['--message' => $message->id])->assertSuccessful();
        $this->delivery($prior, 'Luis');
        $this->artisan('campaigns:process-active', ['--message' => $message->id])->assertSuccessful();
        $rows = $message->deliveries()->orderBy('id')->get();
        $this->assertSame(['A', 'B'], $rows->pluck('subject_variant')->all());
        $rows[0]->update(['scheduled_for' => null]);
        (new SendMessageCampaignJob($rows[0]))->handle();
        $this->assertSame('Hola Ana', $rows[0]->fresh()->subject);

        $message->update(['metadata' => null]);
        $rows[1]->update(['scheduled_for' => null]);
        (new SendMessageCampaignJob($rows[1]))->handle();
        $this->assertNull($rows[1]->fresh()->subject_variant);
        $this->assertSame('Hola Luis', $rows[1]->fresh()->subject);
    }

    public function test_invalid_or_disabled_rotation_preserves_legacy_personalization_without_versioning(): void
    {
        $message = $this->message();
        $map = $message->metadata['subjects'];
        $this->assertSame($map, MessageSubjectRotation::validatedMap(['subjects' => array_reverse($map)], $message->name));
        foreach ([
            null,
            ['subjects' => $map],
            ['subjects' => $map, 'subject_rotation' => false],
            ['subjects' => $map, 'subject_rotation' => 1],
            ['subjects' => ['A' => 'Stale', 'B' => 'Other'], 'subject_rotation' => true],
            ['subjects' => ['A' => $message->name, 'C' => 'Gap'], 'subject_rotation' => true],
            ['subjects' => ['A' => $message->name, 'B' => ['bad']], 'subject_rotation' => true],
            ['subjects' => ['A' => $message->name, 'B' => "Bad\nheader"], 'subject_rotation' => true],
            ['subjects' => ['A' => $message->name, 'B' => 'HOLA {{NAME}}'], 'subject_rotation' => true],
        ] as $index => $metadata)
        {
            $message->update(['metadata' => $metadata]);
            $row = $this->delivery($message, 'Ana'.$index);
            (new SendMessageCampaignJob($row))->handle();
            $row->refresh();
            $this->assertNull($row->message_version_id);
            $this->assertNull($row->subject_variant);
            $this->assertSame('Hola Ana'.$index, $row->subject);
            $this->assertSame('Hola Ana'.$index, Mail::sent(MessageDeliveryMail::class)->last()->build()->subject);
        }
        $this->assertSame(0, $message->versions()->count());
    }

    private function message(): Message
    {
        return Message::query()->create([
            'name' => 'Hola {{name}}',
            'team_id' => $this->team->id,
            'type_id' => 1,
            'text' => 'Preview',
            'mail_html' => '<p>Contenido {{nombre}}</p>',
            'status_id' => true,
            'metadata' => [
                'subject_rotation' => true,
                'subjects' => ['A' => 'Hola {{name}}', 'B' => 'Buenas {{nombre}}'],
            ],
        ]);
    }

    private function delivery(Message $message, string $name): MessageDelivery
    {
        $contact = Contact::factory()->create([
            'name' => $name,
            'team_id' => $this->team->id,
            'email' => $name.'@acme.test',
        ]);

        return $message->deliveries()->create([
            'team_id' => $this->team->id,
            'contact_id' => $contact->id,
            'status_id' => 1,
        ]);
    }
}
