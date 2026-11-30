<?php

namespace Tests\Feature\Api;

use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\Module;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientTeamDashboardApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_dashboard_hides_the_provider_team_from_a_client_member(): void
    {
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);

        $owner = User::factory()->withPersonalTeam()->create();
        $provider = Team::factory()->create([
            'user_id' => $owner->id,
            'name' => 'REVISION ALPHA',
        ]);
        $owner->assignRole('admin');

        $calendar = Module::query()->create([
            'name' => 'Calendar',
            'key' => 'calendar',
            'icon' => null,
            'description' => null,
            'is_core' => false,
            'group' => null,
            'order' => 0,
            'status' => 1,
        ]);
        $provider->modules()->attach($calendar->id, ['status' => 1, 'settings' => null]);

        $customer = User::factory()->withPersonalTeam()->create();
        $customer->assignRole('admin');
        $customer->teams()->attach($provider->id, ['role' => 'client']);
        $customer->forceFill(['current_team_id' => $provider->id])->save();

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

        CalendarEvent::query()->create([
            'team_id' => $provider->id,
            'title' => 'Agency Secret Meeting',
            'start' => now()->addHour(),
            'end' => now()->addHours(2),
            'all_day' => false,
        ]);

        Sanctum::actingAs($customer->fresh());

        $dashboard = $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('contact_stats.totalContacts', 1)
            ->assertJsonPath('widgets.income.total', 0)
            ->assertJsonPath('widgets.analytics', null)
            ->assertJsonPath('mail', null)
            ->assertJsonPath('chat', null);

        $this->assertSame(1, (int) collect($dashboard->json('widgets.audience'))->sum('count'));
        $dashboard->assertJsonMissing(['title' => 'Agency Secret Meeting']);

        $this->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.income.total', 0)
            ->assertJsonPath('widgets.analytics', null);

        $this->getJson('/api/today')
            ->assertOk()
            ->assertJsonMissing(['title' => 'Agency Secret Meeting']);

        $this->getJson('/api/calendar/events?start=2026-01-01 00:00:00&end=2026-12-31 00:00:00')
            ->assertForbidden();

        $this->getJson('/api/users')
            ->assertOk()
            ->assertJsonCount(1, 'users')
            ->assertJsonPath('users.0.id', $customer->id)
            ->assertJsonPath('users.0.role', 'client')
            ->assertJsonPath('users.0.roles', ['client']);

        $this->getJson('/api/assistant/commercial-stats')
            ->assertForbidden();

        $this->getJson('/api/contacts')
            ->assertOk()
            ->assertJsonPath('user.role', 'client')
            ->assertJsonMissing(['name' => 'Agency Secret Lead']);
    }
}
