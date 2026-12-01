<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Team;
use App\Models\User;
use App\Services\AssistantToolsService;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantSearchClientsToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_clients_finds_enterprise_by_name_and_stripe_code(): void
    {
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->create();
        $user->assignRole('admin');
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Toro Logística',
            'code' => 'cus_TTC3qSWyJcyyL0',
            'email' => 'admin@torologistica.test',
            'type_id' => 1,
            'status_id' => 2,
        ]);

        $this->actingAs($user);

        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $byName = $tools->execute('search_clients', ['query' => 'Toro Logística']);
        $this->assertStringContainsString('Found 1 client', $byName);
        $this->assertStringContainsString('Toro Logística', $byName);
        $this->assertStringContainsString('cus_TTC3qSWyJcyyL0', $byName);
        $this->assertStringContainsString('/client/'.$client->id, $byName);

        $byCode = $tools->execute('search_clients', ['query' => 'cus_TTC3qSWyJcyyL0']);
        $this->assertStringContainsString('Toro Logística', $byCode);

        $contactsOnly = $tools->execute('search_contacts', ['query' => 'Toro Logística']);
        $this->assertStringContainsString('No contacts found', $contactsOnly);
    }

    public function test_search_clients_is_in_tool_definitions(): void
    {
        $names = array_map(
            fn (array $def) => (string) $def['name'],
            app(AssistantToolsService::class)->getDefinitions(),
        );

        $this->assertContains('search_clients', $names);
    }
}
