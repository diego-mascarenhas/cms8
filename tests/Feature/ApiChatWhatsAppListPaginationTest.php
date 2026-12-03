<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Team;
use App\Models\User;
use App\Models\WhatsAppChatArchive;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApiChatWhatsAppListPaginationTest extends TestCase
{
    use RefreshDatabase;

    private const TEAM_NUMBER = '34999000111';

    public function test_limit_returns_the_newest_conversations_first(): void
    {
        [$token] = $this->inboxWithConversations(5);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2');

        $response->assertOk();
        $this->assertSame(['34600000005', '34600000004'], $this->phonesIn($response->json('contacts')));
    }

    public function test_offset_continues_where_the_previous_page_stopped(): void
    {
        [$token] = $this->inboxWithConversations(5);

        $first = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2');
        $second = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2&offset='.$first->json('next_offset'));

        $second->assertOk();
        $this->assertSame(['34600000003', '34600000002'], $this->phonesIn($second->json('contacts')));
        $this->assertEmpty(array_intersect($this->phonesIn($first->json('contacts')), $this->phonesIn($second->json('contacts'))));
    }

    public function test_last_page_reports_no_more_conversations(): void
    {
        [$token] = $this->inboxWithConversations(5);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2&offset=4');

        $response->assertOk();
        $response->assertJsonPath('has_more', false);
        $response->assertJsonPath('next_offset', 5);
        $this->assertSame(['34600000001'], $this->phonesIn($response->json('contacts')));
    }

    /**
     * The inbox header counts every thread, so a page must not shrink the totals it reports.
     */
    public function test_totals_cover_every_conversation_not_only_the_page(): void
    {
        [$token] = $this->inboxWithConversations(5);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2');

        $response->assertOk();
        $response->assertJsonPath('total', 5);
        $response->assertJsonPath('unread_total', 5);
        $response->assertJsonPath('has_more', true);
        $this->assertCount(2, $response->json('contacts'));
    }

    public function test_list_without_a_limit_still_returns_every_conversation(): void
    {
        [$token] = $this->inboxWithConversations(5);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list');

        $response->assertOk();
        $response->assertJsonPath('has_more', false);
        $this->assertCount(5, $response->json('contacts'));
    }

    public function test_list_preview_is_the_newest_message_for_each_chat(): void
    {
        [$token] = $this->inboxWithConversations(2);

        Conversation::create([
            'message_sid' => 'SM_older_same_chat',
            'channel' => 'whatsapp',
            'from' => '34600000002',
            'to' => self::TEAM_NUMBER,
            'body' => 'Viejo',
            'status' => 'received',
            'direction' => 'inbound',
        ])->forceFill(['created_at' => now()->subDay()])->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2');

        $response->assertOk();
        $preview = collect($response->json('contacts'))->firstWhere('from', '34600000002');
        $this->assertSame('Mensaje 2', $preview['last_message'] ?? null);
    }

    public function test_limit_is_bounded(): void
    {
        [$token] = $this->inboxWithConversations(1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=500')
            ->assertStatus(422);
    }

    public function test_phone_query_finds_a_chat_past_the_first_page(): void
    {
        [$token] = $this->inboxWithConversations(5);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2&q='.urlencode('+34 600 000 001'));

        $response->assertOk();
        $response->assertJsonPath('total', 1);
        $this->assertSame(['34600000001'], $this->phonesIn($response->json('contacts')));
    }

    public function test_three_digit_phone_fragment_finds_a_chat_past_the_first_page(): void
    {
        [$token] = $this->inboxWithConversations(5);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2&q=001');

        $response->assertOk();
        $response->assertJsonPath('total', 1);
        $this->assertSame(['34600000001'], $this->phonesIn($response->json('contacts')));
    }

    public function test_two_digit_query_does_not_filter_the_list_by_phone(): void
    {
        [$token] = $this->inboxWithConversations(5);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2&q=00');

        $response->assertOk();
        $response->assertJsonPath('total', 5);
        $this->assertSame(['34600000005', '34600000004'], $this->phonesIn($response->json('contacts')));
    }

    public function test_archived_phone_fragment_stays_in_the_archived_list(): void
    {
        [$token, $user] = $this->inboxWithConversations(5);

        WhatsAppChatArchive::factory()->create([
            'team_id' => $user->currentTeam->id,
            'phone' => '34600000001',
        ]);

        $archived = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?archived=1&limit=2&q=001');

        $archived->assertOk();
        $archived->assertJsonPath('total', 1);
        $this->assertSame(['34600000001'], $this->phonesIn($archived->json('contacts')));

        $inbox = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2&q=001');

        $inbox->assertOk();
        $inbox->assertJsonPath('total', 0);
        $this->assertSame([], $this->phonesIn($inbox->json('contacts')));
    }

    public function test_list_keeps_the_later_activity_across_both_directions(): void
    {
        [$token] = $this->inboxWithConversations(0);

        Conversation::create([
            'message_sid' => 'SM_in_old',
            'channel' => 'whatsapp',
            'from' => '34600000031',
            'to' => self::TEAM_NUMBER,
            'body' => 'Entrada',
            'status' => 'read',
            'direction' => 'inbound',
        ])->forceFill(['created_at' => now()->subHours(2)])->save();

        Conversation::create([
            'message_sid' => 'SM_out_new',
            'channel' => 'whatsapp',
            'from' => self::TEAM_NUMBER,
            'to' => '34600000031',
            'body' => 'Salida',
            'status' => 'sent',
            'direction' => 'outbound',
        ])->forceFill(['created_at' => now()->subHour()])->save();

        Conversation::create([
            'message_sid' => 'SM_other_team',
            'channel' => 'whatsapp',
            'from' => '34600000099',
            'to' => '34999000999',
            'body' => 'Ajeno',
            'status' => 'received',
            'direction' => 'inbound',
        ])->forceFill(['created_at' => now()])->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list');

        $response->assertOk();
        $response->assertJsonPath('total', 1);
        $this->assertSame(['34600000031'], $this->phonesIn($response->json('contacts')));
        $this->assertSame('Salida', $response->json('contacts.0.last_message'));
        $this->assertSame(0, (int) $response->json('contacts.0.unread_count'));
    }

    public function test_unread_conversations_are_listed_before_read_ones(): void
    {
        [$token] = $this->inboxWithConversations(0);

        Conversation::create([
            'message_sid' => 'SM_unread_old',
            'channel' => 'whatsapp',
            'from' => '34600000011',
            'to' => self::TEAM_NUMBER,
            'body' => 'Unread older',
            'status' => 'received',
            'direction' => 'inbound',
        ])->forceFill(['created_at' => now()->subHour()])->save();

        Conversation::create([
            'message_sid' => 'SM_read_new',
            'channel' => 'whatsapp',
            'from' => '34600000022',
            'to' => self::TEAM_NUMBER,
            'body' => 'Read newer',
            'status' => 'read',
            'direction' => 'inbound',
        ])->forceFill(['created_at' => now()])->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/chat/whatsapp-list?limit=2');

        $response->assertOk();
        $this->assertSame(['34600000011', '34600000022'], $this->phonesIn($response->json('contacts')));
        $this->assertSame(1, (int) $response->json('contacts.0.unread_count'));
        $this->assertSame(0, (int) $response->json('contacts.1.unread_count'));
    }

    /**
     * @return array{0: string, 1: User, 2: Team}
     */
    private function inboxWithConversations(int $count): array
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        Http::fake(['*' => Http::response(['pictures' => []], 200)]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CountrySeeder::class, LanguageSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('whatsapp_from', self::TEAM_NUMBER);

        for ($i = 1; $i <= $count; $i++)
        {
            Conversation::create([
                'message_sid' => 'SM_list_page_'.$i,
                'channel' => 'whatsapp',
                'from' => '346000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'to' => self::TEAM_NUMBER,
                'body' => 'Mensaje '.$i,
                'status' => 'received',
                'direction' => 'inbound',
            ])->forceFill(['created_at' => now()->subMinutes($count - $i)])->save();
        }

        return [$user->createToken('pagination')->plainTextToken, $user, $team];
    }

    /**
     * @param  array<int, array<string, mixed>>  $contacts
     * @return list<string>
     */
    private function phonesIn(array $contacts): array
    {
        return array_map(static fn (array $contact): string => (string) $contact['from'], $contacts);
    }
}
