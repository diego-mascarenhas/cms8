<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\ContactStatus;
use App\Models\Team;
use App\Models\User;
use App\Models\UserProductPresence;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardOnlineUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_crm_dashboard_lists_online_users_for_the_current_team(): void
    {
        [$admin, $team] = $this->makeStaff('admin');
        $client = User::factory()->create(['name' => 'Cliente Norte']);
        $client->teams()->attach($team->id, ['role' => 'client']);
        $client->forceFill(['current_team_id' => $team->id])->save();

        UserProductPresence::query()->create([
            'user_id' => $client->id,
            'team_id' => $team->id,
            'product' => 'shop',
            'role' => 'client',
            'last_seen_at' => now()->subMinute(),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$admin->createToken('dashboard')->plainTextToken)
            ->withHeader('X-Idoneo-App', 'growhit')
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('online_users.scope', 'team')
            ->assertJsonPath('online_users.totals.clients', 1);

        $people = collect($response->json('online_users.people'));
        $this->assertTrue($people->contains(fn (array $person): bool => $person['name'] === 'Cliente Norte' && $person['product'] === 'shop' && $person['role'] === 'client'));
        $this->assertTrue($people->contains(fn (array $person): bool => (int) $person['id'] === (int) $admin->id && $person['product'] === 'growhit'));
    }

    public function test_crm_dashboard_hides_other_teams_from_regular_admins(): void
    {
        [$admin, $team] = $this->makeStaff('admin');
        $otherOwner = User::factory()->create(['name' => 'Otra Empresa']);
        $otherTeam = Team::factory()->create(['user_id' => $otherOwner->id, 'name' => 'Otro Team']);
        $otherOwner->forceFill(['current_team_id' => $otherTeam->id])->save();

        UserProductPresence::query()->create([
            'user_id' => $otherOwner->id,
            'team_id' => $otherTeam->id,
            'product' => 'assistant',
            'role' => 'admin',
            'last_seen_at' => now(),
        ]);

        $people = collect(
            $this->withHeader('Authorization', 'Bearer '.$admin->createToken('dashboard')->plainTextToken)
                ->getJson('/api/dashboard?scope=crm')
                ->assertOk()
                ->assertJsonPath('online_users.scope', 'team')
                ->json('online_users.people'),
        );

        $this->assertFalse($people->contains(fn (array $person): bool => $person['name'] === 'Otra Empresa'));
        $this->assertSame($team->id, $admin->current_team_id);
    }

    public function test_root_dashboard_lists_admins_and_clients_across_teams(): void
    {
        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);
        [$root, $team] = $this->makeStaff('root');

        $clientOwner = User::factory()->create();
        $client = User::factory()->create(['name' => 'Cliente Remoto']);
        $clientTeam = Team::factory()->create(['user_id' => $clientOwner->id, 'name' => 'Team Cliente']);
        $client->teams()->attach($clientTeam->id, ['role' => 'client']);
        $client->forceFill(['current_team_id' => $clientTeam->id])->save();

        UserProductPresence::query()->create([
            'user_id' => $client->id,
            'team_id' => $clientTeam->id,
            'product' => 'mailer',
            'role' => 'client',
            'last_seen_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$root->createToken('dashboard')->plainTextToken)
            ->withHeader('X-Idoneo-App', 'growhit')
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('online_users.scope', 'platform');

        $people = collect($response->json('online_users.people'));
        $this->assertTrue($people->contains(fn (array $person): bool => $person['name'] === 'Cliente Remoto' && $person['team'] === 'Team Cliente' && $person['role_label'] === 'Cliente'));
        $this->assertGreaterThanOrEqual(1, $response->json('online_users.totals.clients'));
        $this->assertSame($team->id, $root->current_team_id);
    }

    public function test_stale_presence_is_not_listed_as_online(): void
    {
        [$admin, $team] = $this->makeStaff('admin');
        $idle = User::factory()->create(['name' => 'Usuario Idle']);
        $idle->teams()->attach($team->id, ['role' => 'admin']);

        UserProductPresence::query()->create([
            'user_id' => $idle->id,
            'team_id' => $team->id,
            'product' => 'ads',
            'role' => 'admin',
            'last_seen_at' => now()->subMinutes(20),
        ]);

        $people = collect(
            $this->withHeader('Authorization', 'Bearer '.$admin->createToken('dashboard')->plainTextToken)
                ->getJson('/api/dashboard?scope=crm')
                ->assertOk()
                ->json('online_users.people'),
        );

        $this->assertFalse($people->contains(fn (array $person): bool => $person['name'] === 'Usuario Idle'));
    }

    public function test_online_people_include_contact_avatar_and_last_interaction(): void
    {
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        [$admin, $team] = $this->makeStaff('admin');
        $client = User::factory()->create(['name' => 'Diego Mascarenhas']);
        $client->teams()->attach($team->id, ['role' => 'client']);
        $client->forceFill(['current_team_id' => $team->id])->save();

        $status = ContactStatus::query()->where('name', 'Lead')->firstOrFail();
        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'user_id' => $client->id,
            'name' => 'Diego',
            'surname' => 'Mascarenhas',
            'responsible_id' => $admin->id,
            'creator_id' => $admin->id,
            'status_id' => $status->id,
        ]);

        $occurredAt = now()->subDay()->startOfHour();
        ContactInteraction::factory()->create([
            'contact_id' => $contact->id,
            'user_id' => $admin->id,
            'occurred_at' => $occurredAt,
        ]);

        UserProductPresence::query()->create([
            'user_id' => $client->id,
            'team_id' => $team->id,
            'product' => 'growhit',
            'role' => 'client',
            'last_seen_at' => now()->subMinute(),
        ]);

        $people = collect(
            $this->withHeader('Authorization', 'Bearer '.$admin->createToken('dashboard')->plainTextToken)
                ->getJson('/api/dashboard?scope=crm')
                ->assertOk()
                ->json('online_users.people'),
        );

        $person = $people->first(fn (array $row): bool => (int) $row['id'] === (int) $client->id);
        $this->assertIsArray($person);
        $this->assertSame($contact->id, $person['contact_id']);
        $this->assertNotEmpty($person['avatar_url']);
        $this->assertSame($occurredAt->toIso8601String(), $person['last_interaction_at']);
    }

    public function test_root_online_people_keep_the_contact_from_the_person_team(): void
    {
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);
        [$root, $team] = $this->makeStaff('root');

        $clientOwner = User::factory()->create();
        $client = User::factory()->create(['name' => 'Cliente Remoto']);
        $clientTeam = Team::factory()->create(['user_id' => $clientOwner->id, 'name' => 'Team Cliente']);
        $client->teams()->attach($clientTeam->id, ['role' => 'client']);
        $client->forceFill(['current_team_id' => $clientTeam->id])->save();

        $status = ContactStatus::query()->where('name', 'Lead')->firstOrFail();
        $contact = Contact::factory()->create([
            'team_id' => $clientTeam->id,
            'user_id' => $client->id,
            'name' => 'Cliente',
            'surname' => 'Remoto',
            'responsible_id' => $clientOwner->id,
            'creator_id' => $clientOwner->id,
            'status_id' => $status->id,
        ]);

        UserProductPresence::query()->create([
            'user_id' => $client->id,
            'team_id' => $clientTeam->id,
            'product' => 'mailer',
            'role' => 'client',
            'last_seen_at' => now(),
        ]);

        $people = collect(
            $this->withHeader('Authorization', 'Bearer '.$root->createToken('dashboard')->plainTextToken)
                ->withHeader('X-Idoneo-App', 'growhit')
                ->getJson('/api/dashboard?scope=crm')
                ->assertOk()
                ->json('online_users.people'),
        );

        $person = $people->first(fn (array $row): bool => (int) $row['id'] === (int) $client->id);
        $this->assertIsArray($person);
        $this->assertSame($contact->id, $person['contact_id']);
        $this->assertSame($team->id, $root->current_team_id);
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function makeStaff(string $role): array
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id, 'name' => 'Team Local']);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole($role);

        return [$user->fresh(), $team];
    }
}
