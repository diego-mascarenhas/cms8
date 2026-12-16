<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MeetingReport;
use App\Models\Team;
use App\Services\WhatsApp\WhatsAppMeetingContributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\AnonymousAgent;
use Tests\TestCase;

class WhatsAppMeetingContributionTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '34600000000';

    private const TO = '34600000001';

    private MeetingReport $report;

    private string $link;

    protected function migrateDatabases(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        AnonymousAgent::fake();
        config(['whatsapp.local.webhook_secret' => 'test-only', 'ai.providers.openai.key' => null]);
        $this->withHeader('X-Webhook-Secret', 'test-only');
        $this->report = MeetingReport::factory()->create(['allow_comments' => true, 'public_token' => Str::random(64)]);
        $this->enableTeamModules($this->report->team, ['meetings']);
        $this->report->team->setSetting('whatsapp_from', '+'.self::TO);
        $this->link = route('meeting-report.public', ['token' => $this->report->public_token]);
    }

    private function send(string $body, array $changes = []): void
    {
        $this->postJson(route('webhook.whatsapp-local'), $changes + [
            'id' => Str::random(25), 'from' => self::FROM, 'to' => self::TO,
            'is_direct_chat' => true,
            'team_id' => (string) $this->report->team_id, 'body' => $body, 'push_name' => 'Private name',
        ])->assertOk()->assertExactJson(['status' => 'success']);
    }

    private function voice(array $changes = []): void
    {
        $this->send('[Audio]: Publicar en reunión, Naranja. Entrego el viernes.', $changes + ['transcribed_audio' => true]);
    }

    public function test_only_explicit_text_is_published_once_without_disclosing_the_sender_or_link(): void
    {
        $this->send("#reunion {$this->link} Entrego mañana.", ['id' => 'original']);
        $this->send("#reunion {$this->link} Otro texto.", ['id' => 'original']);
        $this->assertDatabaseCount('meeting_contributions', 1);
        $this->assertDatabaseHas('meeting_contributions', [
            'meeting_report_id' => $this->report->id, 'team_id' => $this->report->team_id,
            'channel' => 'whatsapp', 'text' => 'Entrego mañana.', 'user_id' => null, 'author' => 'Participante externo',
        ]);
        $this->assertStringNotContainsString($this->report->public_token, Conversation::query()->sole()->toJson());
        $this->assertSame($this->report->journal, $this->report->fresh()->journal);
        AnonymousAgent::assertNeverPrompted();
        Http::assertNothingSent();
    }

    public function test_voice_requires_a_one_time_scoped_opt_in_and_uses_only_the_existing_transcript(): void
    {
        $this->voice();
        $this->send("#reunión {$this->link} /audio naranja", ['id' => 'voice-activation']);
        $this->voice(['from' => '34600000099']);
        $this->assertDatabaseCount('meeting_contributions', 0);
        $this->voice(['id' => 'note']);
        $this->voice(['id' => 'note']);
        $this->send("#reunión {$this->link} /audio naranja", ['id' => 'voice-activation']);
        $this->voice();
        $this->assertSame('[Audio]: Entrego el viernes.', $this->report->contributions()->sole()->text);
        $this->assertTrue(Conversation::query()->where('message_sid', 'note')->sole()->isTranscribedAudio());
        $this->assertStringNotContainsString($this->report->public_token, Conversation::all()->toJson());
        AnonymousAgent::assertNeverPrompted();
        Http::assertNothingSent();
        $this->assertDatabaseCount('token_wallet_entries', 0);
    }

    public function test_group_and_unconfirmed_chats_cannot_publish_text_or_voice(): void
    {
        $this->postJson(route('webhook.whatsapp-local'), [
            'id' => 'legacy', 'from' => self::FROM, 'to' => self::TO,
            'team_id' => $this->report->team_id, 'body' => "#reunion {$this->link} Legacy",
        ])->assertOk();
        foreach ([['is_direct_chat' => false], ['is_direct_chat' => 'true'], ['is_group' => true]] as $index => $flags)
        {
            $sender = ['from' => '3460000001'.$index];
            $this->send("#reunion {$this->link} Private", $sender + $flags);
            $this->send("#reunion {$this->link} /audio naranja", $sender + $flags);
            $this->voice($sender);
            $this->send("#reunion {$this->link} /audio naranja", $sender);
            $this->voice($sender + $flags);
        }
        $this->assertDatabaseCount('meeting_contributions', 0);
    }

    public function test_voice_rechecks_keyword_freshness_and_current_share_token(): void
    {
        $this->send("#reunion {$this->link} /audio manzana");
        $this->voice();
        $this->send("#reunion {$this->link} /audio naranja");
        $this->travel(5)->minutes();
        $this->voice();
        $this->send("#reunion {$this->link} /audio naranja");
        $this->report->update(['public_token' => Str::random(64)]);
        $this->voice();
        $this->assertDatabaseCount('meeting_contributions', 0);
    }

    public function test_an_intervening_message_cannot_reuse_the_opt_in_and_closed_comments_cancel_it(): void
    {
        $this->send("#reunion {$this->link} /audio naranja");
        $activation = Conversation::query()->sole();
        $this->assertStringNotContainsString($this->report->public_token, $activation->toJson());
        $intervening = Conversation::query()->create([
            'channel' => 'whatsapp', 'direction' => 'inbound', 'message_sid' => 'different-note',
            'from' => self::FROM, 'to' => self::TO, 'body' => 'Private', 'metadata' => $activation->metadata,
        ]);
        $this->voice();
        $this->assertSame($activation->metadata, $intervening->fresh()->metadata);
        $this->send("#reunion {$this->link} /audio naranja");
        $this->report->update(['allow_comments' => false]);
        $this->voice();
        $this->assertDatabaseCount('meeting_contributions', 0);
    }

    public function test_disabled_expired_protected_revoked_and_foreign_links_are_ignored(): void
    {
        $foreign = MeetingReport::factory()->create(['public_token' => Str::random(64), 'allow_comments' => true]);
        $this->send('#reunion '.route('meeting-report.public', $foreign->public_token).' Test');
        $this->send("#reunion {$this->report->id} Test");
        $this->send("#reunion {$this->link} ".str_repeat('x', 2001));
        $this->send("#reunion {$this->link} {$this->link}");
        foreach ([['allow_comments' => false], ['expires_at' => now()], ['password_hash' => 'locked'], ['public_token' => null]] as $change)
        {
            $this->report->update($change + ['allow_comments' => true, 'expires_at' => null, 'password_hash' => null]);
            $this->send("#reunion {$this->link} Test");
        }
        $this->assertDatabaseCount('meeting_contributions', 0);
        Http::assertNothingSent();
    }

    public function test_requires_authenticated_inbound_unique_team_line_and_enabled_module(): void
    {
        $body = "#reunion {$this->link} Test";
        $this->postJson(route('webhook.whatsapp-local'), ['body' => $body], ['X-Webhook-Secret' => 'wrong'])->assertUnauthorized();
        config(['whatsapp.local.webhook_secret' => null]);
        $this->send($body);
        config(['whatsapp.local.webhook_secret' => 'test-only']);
        $other = Team::factory()->create();
        foreach ([['team_id' => $other->id], ['team_id' => null], ['to' => '34600000008'], ['from_me' => true], ['id' => null]] as $change)
        {
            $this->send($body, $change);
        }
        $this->report->team->setSetting('assistant_whatsapp_blacklist_numbers', self::FROM);
        $this->send($body);
        $this->report->team->setSetting('assistant_whatsapp_blacklist_numbers', '');
        $other->setSetting('whatsapp_from', self::TO);
        $this->send($body);
        $other->setSetting('whatsapp_from', '34600000008');
        $this->report->team->modules()->detach();
        $this->send($body);
        $this->assertDatabaseCount('meeting_contributions', 0);
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_unrelated_messages_and_audio_stay_in_the_normal_pipeline(): void
    {
        $service = app(WhatsAppMeetingContributionService::class);
        $request = Request::create('/', 'POST');
        foreach ([
            ['body' => $this->link], ['body' => 'A private message'], ['audio_base64' => 'audio'],
            ['body' => '[Audio]: Private voice', 'transcribed_audio' => true],
            ['body' => 'Publicar en reunión naranja Test'],
        ] as $payload)
        {
            $this->assertFalse($service->consume($request, $payload));
        }

        $this->assertDatabaseCount('meeting_contributions', 0);
    }
}
