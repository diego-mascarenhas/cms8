<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\Conversation;
use App\Models\User;
use App\Services\AssistantToolsService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantContactLastTouchToolsTest extends TestCase
{
    use RefreshDatabase;

    private const TEAM_NUMBER = '34600000000';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_last_touch_and_stale_lists(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $team->setSetting('whatsapp_from', self::TEAM_NUMBER);

        $active = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'surname' => 'Activa',
            'email' => 'ana@example.test',
            'phone' => '34611111111',
            'status_id' => 1,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
        $stale = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Bruno',
            'surname' => 'Silencioso',
            'email' => 'bruno@example.test',
            'phone' => '34622222222',
            'status_id' => 1,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        Conversation::query()->create([
            'channel' => 'whatsapp',
            'direction' => 'inbound',
            'from' => '34611111111',
            'to' => self::TEAM_NUMBER,
            'body' => 'Hola',
            'status' => 'received',
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        ContactInteraction::query()->create([
            'contact_id' => $active->id,
            'user_id' => $user->id,
            'type' => 'note',
            'subject' => 'Seguimiento',
            'body' => 'Llamamos',
            'occurred_at' => now()->subDays(1),
        ]);

        $this->actingAs($user);
        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $touch = $tools->execute('get_contact_last_touch', ['query' => 'Ana Activa']);
        $this->assertStringContainsString('Ana Activa', $touch);
        $this->assertStringContainsString('inbound', mb_strtolower($touch));
        $this->assertStringContainsString('outbound', mb_strtolower($touch));

        $staleOutbound = $tools->execute('list_contacts_by_last_touch', [
            'direction' => 'outbound',
            'days' => 7,
            'mode' => 'stale',
        ]);
        $this->assertStringContainsString('Bruno Silencioso', $staleOutbound);
        $this->assertStringNotContainsString('Ana Activa', $staleOutbound);

        $recentInbound = $tools->execute('list_contacts_by_last_touch', [
            'direction' => 'inbound',
            'days' => 7,
            'mode' => 'recent',
        ]);
        $this->assertStringContainsString('Ana Activa', $recentInbound);
        $this->assertStringNotContainsString('Bruno Silencioso', $recentInbound);

        $staleInbound = $tools->execute('list_contacts_by_last_touch', [
            'direction' => 'inbound',
            'days' => 7,
            'mode' => 'stale',
        ]);
        $this->assertStringContainsString('Bruno Silencioso', $staleInbound);
    }

    public function test_last_touch_tools_are_registered(): void
    {
        $names = array_map(
            fn (array $def) => (string) $def['name'],
            app(AssistantToolsService::class)->getDefinitions(),
        );

        $this->assertContains('get_contact_last_touch', $names);
        $this->assertContains('list_contacts_by_last_touch', $names);
    }
}
