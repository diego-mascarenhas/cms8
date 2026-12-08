<?php

namespace Tests\Feature\Api;

use App\Mail\PasswordResetMail;
use App\Models\Time;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'collaborator', 'editor', 'client', 'developer', 'technical', 'employee'] as $role)
        {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: string}
     */
    private function adminWithToken(): array
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $admin = User::factory()->withPersonalTeam()->create();
        $team = $admin->ownedTeams()->first();
        $admin->forceFill(['current_team_id' => $team->id])->save();
        $admin->assignRole('admin');

        $token = $admin->createToken('users-test')->plainTextToken;

        return [$admin, $team, $token];
    }

    public function test_assignable_users_exclude_clients(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $collaborator = User::factory()->create();
        $team->users()->attach($collaborator, ['role' => 'editor']);
        $collaborator->forceFill(['current_team_id' => $team->id])->save();
        $collaborator->assignRole('collaborator');

        $editor = User::factory()->create();
        $team->users()->attach($editor, ['role' => 'editor']);
        $editor->forceFill(['current_team_id' => $team->id])->save();
        $editor->assignRole('editor');

        $client = User::factory()->create(['name' => 'Cliente Excluido']);
        $team->users()->attach($client, ['role' => 'client']);
        $client->forceFill(['current_team_id' => $team->id])->save();
        $client->assignRole('client');

        $all = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users');

        $all->assertOk();
        $allIds = collect($all->json('users'))->pluck('id');
        $this->assertTrue($allIds->contains($client->id));

        $assignable = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?assignable=1');

        $assignable->assertOk()
            ->assertJsonPath('success', true);

        $assignableIds = collect($assignable->json('users'))->pluck('id');

        $this->assertTrue($assignableIds->contains($admin->id));
        $this->assertTrue($assignableIds->contains($collaborator->id));
        $this->assertTrue($assignableIds->contains($editor->id));
        $this->assertFalse($assignableIds->contains($client->id));
    }

    public function test_assignable_users_exclude_clients_even_with_spatie_admin_role(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $foreignStaffClient = User::factory()->create(['name' => 'AF Construcciones S.R.L.']);
        $team->users()->attach($foreignStaffClient, ['role' => 'client']);
        $foreignStaffClient->forceFill(['current_team_id' => $team->id])->save();
        // Global Spatie staff role from another workspace must not make them assignable here.
        $foreignStaffClient->assignRole('admin');

        $assignable = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?assignable=1');

        $assignable->assertOk();
        $assignableIds = collect($assignable->json('users'))->pluck('id');

        $this->assertTrue($assignableIds->contains($admin->id));
        $this->assertFalse($assignableIds->contains($foreignStaffClient->id));
        $this->assertFalse(
            collect($assignable->json('users'))->pluck('name')->contains('AF Construcciones S.R.L.'),
        );
    }

    public function test_user_list_reports_the_team_role_when_the_client_is_admin_elsewhere(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $client = User::factory()->create(['name' => 'Beachwear S.A.']);
        $team->users()->attach($client, ['role' => 'client']);
        $client->assignRole('admin');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users');

        $response->assertOk();
        $row = collect($response->json('users'))->firstWhere('id', $client->id);

        $this->assertNotNull($row);
        $this->assertSame('client', $row['role']);
        $this->assertSame(['client'], $row['roles']);
        $this->assertNotSame($admin->id, $client->id);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/users/'.$client->id, [
                'name' => 'Beachwear S.A.',
                'email' => $client->email,
                'role' => 'admin',
            ])
            ->assertStatus(422);

        $client->refresh();
        $this->assertTrue($client->hasRole('admin'));
        $this->assertSame(
            'client',
            $client->teams()->where('teams.id', $team->id)->first()?->pivot?->role,
        );

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/users/'.$client->id)
            ->assertStatus(422);

        $this->assertTrue($client->fresh()->teams->contains('id', $team->id));
    }

    public function test_admins_filter_excludes_clients_with_stale_spatie_admin(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $client = User::factory()->create(['name' => 'Altromondo S.A.']);
        $team->users()->attach($client, ['role' => 'client']);
        $client->assignRole('admin');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?admins=1');

        $response->assertOk();
        $ids = collect($response->json('users'))->pluck('id');
        $this->assertTrue($ids->contains($admin->id));
        $this->assertFalse($ids->contains($client->id));
    }

    public function test_admins_filter_excludes_non_admin_members(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $editor = User::factory()->create();
        $team->users()->attach($editor, ['role' => 'editor']);
        $editor->assignRole('editor');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?admins=1');

        $response->assertOk();
        $ids = collect($response->json('users'))->pluck('id');
        $this->assertTrue($ids->contains($admin->id));
        $this->assertFalse($ids->contains($editor->id));
    }

    public function test_assignees_filter_keeps_admins_collaborators_and_employees(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $collaborator = User::factory()->create(['name' => 'Colaborador Visible']);
        $team->users()->attach($collaborator, ['role' => 'collaborator']);
        $collaborator->assignRole('collaborator');

        $employee = User::factory()->create(['name' => 'Empleado Visible']);
        $team->users()->attach($employee, ['role' => 'employee']);
        $employee->assignRole('employee');

        $editor = User::factory()->create(['name' => 'Editor Oculto']);
        $team->users()->attach($editor, ['role' => 'editor']);
        $editor->assignRole('admin');

        $client = User::factory()->create(['name' => 'AF Construcciones S.R.L.']);
        $team->users()->attach($client, ['role' => 'client']);
        $client->assignRole('admin');
        $client->assignRole('client');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?assignees=1');

        $response->assertOk();
        $ids = collect($response->json('users'))->pluck('id');
        $this->assertTrue($ids->contains($admin->id));
        $this->assertTrue($ids->contains($collaborator->id));
        $this->assertTrue($ids->contains($employee->id));
        $this->assertFalse($ids->contains($editor->id));
        $this->assertFalse($ids->contains($client->id));
    }

    public function test_assignees_mark_who_has_a_running_timer(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $collaborator = User::factory()->create(['name' => 'Colaborador Trabajando']);
        $team->users()->attach($collaborator, ['role' => 'collaborator']);
        $collaborator->assignRole('collaborator');

        Time::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $collaborator->id,
            'start_time' => now()->subMinutes(10),
            'end_time' => null,
        ]);

        Time::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $admin->id,
            'start_time' => now()->subHour(),
            'end_time' => now()->subMinutes(30),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?assignees=1');

        $response->assertOk();
        $users = collect($response->json('users'));
        $this->assertTrue($users->firstWhere('id', $collaborator->id)['working']);
        $this->assertFalse($users->firstWhere('id', $admin->id)['working']);
    }

    public function test_assistant_filter_includes_collaborators_and_excludes_clients(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $collaborator = User::factory()->create();
        $team->users()->attach($collaborator, ['role' => 'editor']);
        $collaborator->assignRole('collaborator');

        $client = User::factory()->create(['name' => 'Agrosem S.R.L.']);
        $team->users()->attach($client, ['role' => 'client']);
        // Stale Spatie staff role from another workspace must not leak into assistant lists.
        $client->assignRole('admin');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?assistant=1');

        $response->assertOk();
        $ids = collect($response->json('users'))->pluck('id');
        $this->assertTrue($ids->contains($admin->id));
        $this->assertTrue($ids->contains($collaborator->id));
        $this->assertFalse($ids->contains($client->id));
    }

    public function test_assistant_list_reports_the_team_role_when_the_member_is_admin_elsewhere(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $member = User::factory()->create([
            'name' => 'Dragos Mitru',
            'email' => 'dmitru@example.com',
        ]);
        $team->users()->attach($member, ['role' => 'editor']);
        $member->assignRole('admin');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?assistant=1');

        $response->assertOk();
        $row = collect($response->json('users'))->firstWhere('id', $member->id);

        $this->assertNotNull($row);
        $this->assertSame('editor', $row['role']);
        $this->assertSame(['editor'], $row['roles']);
        $this->assertFalse($row['is_owner']);
        $this->assertFalse($member->fresh()->canManageTeam($team));
        $this->assertTrue($admin->fresh()->canManageTeam($team));
    }

    public function test_basic_filter_includes_collaborators_and_excludes_clients(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $collaborator = User::factory()->create();
        $team->users()->attach($collaborator, ['role' => 'collaborator']);
        $collaborator->assignRole('collaborator');

        $client = User::factory()->create();
        $team->users()->attach($client, ['role' => 'client']);
        $client->assignRole('client');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/users?basic=1');

        $response->assertOk();
        $ids = collect($response->json('users'))->pluck('id');
        $this->assertTrue($ids->contains($admin->id));
        $this->assertTrue($ids->contains($collaborator->id));
        $this->assertFalse($ids->contains($client->id));
    }

    public function test_store_creates_admin_on_current_team(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/users', [
                'name' => 'Ana Admin',
                'email' => 'ana.admin@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]);

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('user.email', 'ana.admin@example.com');
        $response->assertJsonPath('user.role', 'admin');

        $created = User::query()->where('email', 'ana.admin@example.com')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->hasRole('admin'));
        $this->assertTrue($created->teams->contains('id', $team->id));
        $this->assertSame($team->id, (int) $created->current_team_id);
    }

    public function test_store_creates_collaborator_when_role_is_sent(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/users', [
                'name' => 'Carla Colab',
                'email' => 'carla.colab@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'collaborator',
            ]);

        $response->assertCreated();
        $response->assertJsonPath('user.role', 'collaborator');

        $created = User::query()->where('email', 'carla.colab@example.com')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->hasRole('collaborator'));
        $this->assertFalse($created->hasRole('admin'));
        $this->assertTrue($created->teams->contains('id', $team->id));
        $this->assertSame('collaborator', $created->teams->first()?->pivot?->role);
    }

    public function test_store_requires_unique_email_and_password_confirmation(): void
    {
        [$admin, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/users', [
                'name' => 'Ana',
                'email' => $admin->email,
                'password' => 'password123',
                'password_confirmation' => 'other',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_destroy_removes_member_but_not_self(): void
    {
        [$admin, $team, $token] = $this->adminWithToken();

        $member = User::factory()->create();
        $team->users()->attach($member, ['role' => 'admin']);
        $member->forceFill(['current_team_id' => $team->id])->save();
        $member->assignRole('admin');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/users/'.$admin->id)
            ->assertStatus(422);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/users/'.$member->id)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFalse($member->fresh()->teams->contains('id', $team->id));
    }

    public function test_update_changes_team_member_profile_and_role(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $member = User::factory()->create([
            'name' => 'Viejo Nombre',
            'email' => 'viejo@example.com',
        ]);
        $team->users()->attach($member, ['role' => 'collaborator']);
        $member->assignRole('collaborator');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/users/'.$member->id, [
                'name' => 'Nuevo Nombre',
                'email' => 'nuevo@example.com',
                'role' => 'admin',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.name', 'Nuevo Nombre')
            ->assertJsonPath('user.email', 'nuevo@example.com')
            ->assertJsonPath('user.role', 'admin')
            ->assertJsonPath('user.is_owner', false);

        $member->refresh();
        $this->assertSame('Nuevo Nombre', $member->name);
        $this->assertSame('nuevo@example.com', $member->email);
        $this->assertTrue($member->hasRole('admin'));
        $this->assertFalse($member->hasRole('collaborator'));
        $this->assertSame('admin', $member->teams()->first()?->pivot?->role);
    }

    public function test_update_password_changes_team_member_password(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $member = User::factory()->create(['password' => Hash::make('old-secret')]);
        $team->users()->attach($member, ['role' => 'collaborator']);
        $member->assignRole('collaborator');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/users/'.$member->id.'/password', [
                'password' => 'new-secret12',
                'password_confirmation' => 'new-secret12',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('new-secret12', $member->fresh()->password));
    }

    public function test_update_password_rejects_user_outside_team(): void
    {
        [, , $token] = $this->adminWithToken();
        $outsider = User::factory()->create();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/users/'.$outsider->id.'/password', [
                'password' => 'new-secret12',
                'password_confirmation' => 'new-secret12',
            ])
            ->assertNotFound();
    }

    public function test_send_password_reset_notifies_team_member(): void
    {
        Notification::fake();
        config(['services.assistant.url' => 'https://idoneo-assistant.test']);

        [, $team, $token] = $this->adminWithToken();
        $member = User::factory()->create(['email' => 'colab.reset@example.com']);
        $team->users()->attach($member, ['role' => 'collaborator']);
        $member->assignRole('collaborator');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/users/'.$member->id.'/password-reset', [
                'frontend_url' => 'https://idoneo-assistant.test',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertSentTo($member, ResetPassword::class, function (ResetPassword $notification) use ($member)
        {
            $mail = $notification->toMail($member);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);

            return str_contains($mail->resetUrl, 'https://idoneo-assistant.test/reset-password?')
                && str_contains($mail->resetUrl, 'email='.urlencode($member->email));
        });
    }
}
