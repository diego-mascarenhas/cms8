<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientTeamSwitchVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_workspace_admin_who_is_a_client_of_another_team_does_not_see_that_teams_crm(): void
    {
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);

        $owner = User::factory()->withPersonalTeam()->create();
        $provider = $owner->currentTeam;
        $provider->forceFill(['name' => 'REVISION ALPHA'])->save();
        $owner->assignRole('admin');

        $customer = User::factory()->withPersonalTeam()->create();
        $customer->assignRole('admin');
        $customer->teams()->attach($provider->id, ['role' => 'client']);
        $customer->forceFill(['current_team_id' => $provider->id])->save();
        $customer->unsetRelation('currentTeam');

        Contact::factory()->count(4)->create([
            'team_id' => $provider->id,
            'name' => 'Agency Secret Lead',
            'creator_id' => $owner->id,
            'responsible_id' => $owner->id,
            'user_id' => null,
            'status_id' => 1,
            'created_at' => now(),
        ]);
        Contact::factory()->create([
            'team_id' => $provider->id,
            'name' => 'Own Client Contact',
            'creator_id' => $owner->id,
            'responsible_id' => $owner->id,
            'user_id' => $customer->id,
            'status_id' => 1,
            'created_at' => now(),
        ]);

        $this->actingAs($owner);
        $this->get(route('dashboard'))->assertOk();
        $this->assertTrue(Cache::has("dashboard.aggregates.{$provider->id}"));

        $customer = $customer->fresh();
        $this->actingAs($customer);
        $this->assertTrue($customer->actsAsClientOnTeam($provider));
        $this->assertFalse($customer->hasRole('admin'));
        $this->assertTrue($customer->hasRole('client'));
        $this->assertTrue($customer->hasGlobalRole('admin'));
        $this->assertSame(1, Contact::query()->count());

        $response = $this->get(route('dashboard'));
        $response->assertOk();
        $response->assertViewHas('totalContactsCount', 1);
        $response->assertDontSee('Agency Secret Lead');
        $response->assertSee('Own Client Contact');

        $personal = $customer->ownedTeams()->first();
        $customer->switchTeam($personal);
        $customer = $customer->fresh();
        $this->assertFalse($customer->actsAsClientOnTeam($personal));
        $this->assertTrue($customer->hasRole('admin'));
        $this->assertFalse($customer->hasRole('client'));
    }

    public function test_client_membership_still_can_switch_back_to_their_workspace(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);

        $owner = User::factory()->withPersonalTeam()->create();
        $provider = Team::factory()->create([
            'user_id' => $owner->id,
            'name' => 'REVISION ALPHA',
        ]);

        $customer = User::factory()->withPersonalTeam()->create();
        $customer->assignRole('admin');
        $customer->teams()->attach($provider->id, ['role' => 'client']);
        $customer->forceFill(['current_team_id' => $provider->id])->save();

        $this->actingAs($customer->fresh())
            ->get(route('profile.show'))
            ->assertOk()
            ->assertSee(__('app.profile.team.switch'))
            ->assertDontSee(__('app.profile.team.settings'));
    }
}
