<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Team;
use App\Models\User;
use App\Services\UserResolverService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ChatListContactLookupNPlusOneTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_list_resolves_crm_contacts_without_one_query_per_conversation(): void
    {
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('whatsapp_from', '34999000111');

        $phones = ['34600111001', '34600111002', '34600111003', '34600111004', '34600111005'];
        foreach ($phones as $index => $phone)
        {
            Contact::factory()->create([
                'team_id' => $team->id,
                'phone' => $phone,
                'creator_id' => $user->id,
                'responsible_id' => $user->id,
                'data' => $index === 0
                    ? (object) ['chat_assistant_ai_enabled' => false]
                    : (object) ['chat_assistant_ai_enabled' => true],
            ]);
            Conversation::create([
                'message_sid' => 'SM_chat_list_n1_'.$index,
                'channel' => 'whatsapp',
                'from' => $phone,
                'to' => '34999000111',
                'body' => 'Hola '.$index,
                'status' => 'received',
                'direction' => 'inbound',
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($user)->getJson(route('chat.list', [
            'limit' => 20,
            'offset' => 0,
        ]));

        $response->assertOk();
        $this->assertCount(5, $response->json('contacts'));

        $contactLookups = collect(DB::getQueryLog())
            ->filter(function (array $query): bool
            {
                $sql = strtolower($query['query']);

                return str_contains($sql, 'from "contacts"')
                    && str_contains($sql, 'contact_sources')
                    && str_contains($sql, 'replace(');
            });

        $this->assertCount(
            1,
            $contactLookups,
            'Chat list should resolve WhatsApp CRM contacts in one lookup, not once per conversation.',
        );

        $optedOut = collect($response->json('contacts'))->firstWhere('from', '34600111001');
        $this->assertNotNull($optedOut);
        $this->assertFalse($optedOut['assistant_contact_enabled']);
        $this->assertFalse($optedOut['assistant_inbound_enabled']);
    }

    public function test_batch_phone_lookup_matches_single_phone_lookup(): void
    {
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id]);

        $spanish = Contact::factory()->create([
            'team_id' => $team->id,
            'phone' => '600222004',
            'creator_id' => $owner->id,
            'responsible_id' => $owner->id,
        ]);
        $other = Contact::factory()->create([
            'team_id' => $team->id,
            'phone' => '34600111009',
            'creator_id' => $owner->id,
            'responsible_id' => $owner->id,
        ]);

        $resolver = app(UserResolverService::class);
        $batch = $resolver->findContactsInTeamByPhones((int) $team->id, [
            '34600222004',
            '34600111009',
            '34999000000',
        ]);

        $this->assertSame(
            $resolver->findContactsInTeamByPhone((int) $team->id, '34600222004')->pluck('id')->all(),
            $batch['34600222004']->pluck('id')->all(),
        );
        $this->assertSame([$spanish->id], $batch['34600222004']->pluck('id')->all());
        $this->assertSame([$other->id], $batch['34600111009']->pluck('id')->all());
        $this->assertTrue($batch['34999000000']->isEmpty());
    }
}
