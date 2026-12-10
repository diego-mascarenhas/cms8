<?php

namespace Tests\Feature\Api;

use App\Jobs\SendNewUserWelcomeEmail;
use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EnterpriseContactAccessApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_sets_password_and_can_send_access_for_a_client_contact(): void
    {
        Bus::fake();

        [$user, $team] = $this->adminTeam();
        $enterprise = $this->enterprise($team);
        $contact = $this->contact($team, $user, $enterprise, [
            'email' => 'cliente@example.com',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('access')->plainTextToken)
            ->postJson('/api/enterprises/'.$enterprise->id.'/contacts/'.$contact->id.'/access', [
                'password' => 'clave-segura',
                'send_access' => true,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('access.created', true)
            ->assertJsonPath('access.sent', true)
            ->assertJsonPath('access.user.email', 'cliente@example.com')
            ->assertJsonPath('access.user.staff', false);

        $contact->refresh();
        $this->assertNotNull($contact->user_id);
        $linked = User::query()->find($contact->user_id);
        $this->assertNotNull($linked);
        $this->assertTrue(Hash::check('clave-segura', $linked->password));
        $this->assertTrue($linked->hasRole('client'));
        Bus::assertDispatched(SendNewUserWelcomeEmail::class);
    }

    public function test_changes_password_for_an_existing_client_login(): void
    {
        [$user, $team] = $this->adminTeam();
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
        $clientUser = User::factory()->create([
            'email' => 'pepe@example.com',
            'password' => Hash::make('vieja-clave'),
        ]);
        $clientUser->assignRole('client');
        $enterprise = $this->enterprise($team);
        $contact = $this->contact($team, $user, $enterprise, [
            'email' => 'pepe@example.com',
            'user_id' => $clientUser->id,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('access')->plainTextToken)
            ->postJson('/api/enterprises/'.$enterprise->id.'/contacts/'.$contact->id.'/access', [
                'password' => 'nueva-clave',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('access.created', false);

        $this->assertTrue(Hash::check('nueva-clave', $clientUser->fresh()->password));
    }

    public function test_workspace_admin_who_is_a_client_on_this_team_can_change_password(): void
    {
        [$user, $team] = $this->adminTeam();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);

        $clientUser = User::factory()->create([
            'email' => 'gonzalo@trescientosuno.com',
            'password' => Hash::make('vieja-clave'),
        ]);
        $clientUser->assignRole('admin');
        $personal = Team::factory()->create(['user_id' => $clientUser->id]);
        $clientUser->teams()->attach($personal->id, ['role' => 'admin']);
        $clientUser->teams()->attach($team->id, ['role' => 'client']);
        $clientUser->forceFill(['current_team_id' => $personal->id])->save();

        $enterprise = $this->enterprise($team);
        $contact = $this->contact($team, $user, $enterprise, [
            'name' => 'Gonzalo',
            'email' => 'gonzalo@trescientosuno.com',
            'user_id' => $clientUser->id,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('access')->plainTextToken)
            ->postJson('/api/enterprises/'.$enterprise->id.'/contacts/'.$contact->id.'/access', [
                'password' => 'nueva-clave',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('access.user.staff', false);

        $this->assertTrue(Hash::check('nueva-clave', $clientUser->fresh()->password));
    }

    public function test_refuses_password_change_on_team_staff(): void
    {
        [$user, $team] = $this->adminTeam();
        $enterprise = $this->enterprise($team);
        $contact = $this->contact($team, $user, $enterprise, [
            'email' => $user->email,
            'user_id' => $user->id,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('access')->plainTextToken)
            ->postJson('/api/enterprises/'.$enterprise->id.'/contacts/'.$contact->id.'/access', [
                'password' => 'no-se-puede',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_profile_includes_contact_access(): void
    {
        [$user, $team] = $this->adminTeam();
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
        $clientUser = User::factory()->create(['email' => 'con-acceso@example.com']);
        $clientUser->assignRole('client');
        $enterprise = $this->enterprise($team);
        $this->contact($team, $user, $enterprise, [
            'name' => 'Con Acceso',
            'email' => 'con-acceso@example.com',
            'user_id' => $clientUser->id,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('profile')->plainTextToken)
            ->getJson('/api/enterprises/'.$enterprise->id.'/profile')
            ->assertOk()
            ->assertJsonPath('data.contacts.0.access.email', 'con-acceso@example.com')
            ->assertJsonPath('data.contacts.0.access.staff', false);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function contact(Team $team, User $creator, Enterprise $enterprise, array $extra = []): Contact
    {
        $this->seed([
            ContactStatusSeeder::class,
            LanguageSeeder::class,
        ]);

        $contact = Contact::query()->create(array_merge([
            'team_id' => $team->id,
            'name' => 'Cliente',
            'email' => 'cliente@example.com',
            'language' => 'es',
            'creator_id' => $creator->id,
            'status_id' => 1,
        ], $extra));
        $contact->enterprises()->attach($enterprise->id);
        $contact->forceFill(['current_enterprise_id' => $enterprise->id])->save();

        return $contact;
    }

    private function enterprise(Team $team): Enterprise
    {
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);

        return Enterprise::withoutEvents(fn () => Enterprise::factory()->forTeam($team->id)->create([
            'type_id' => 1,
            'status_id' => 1,
            'payment_type_id' => null,
            'invoice_type_id' => null,
        ]));
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function adminTeam(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return [$user, $team];
    }
}
