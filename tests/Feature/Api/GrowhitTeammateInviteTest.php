<?php

namespace Tests\Feature\Api;

use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\Team;
use App\Models\User;
use App\Notifications\GrowhitGameAccess;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitTeammateInviteTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_invite_a_teammate_to_a_position_and_registration_joins_the_team(): void
    {
        Notification::fake();
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'web']);
        config([
            'growhit.lead_team_id' => Team::factory()->create()->id,
            'growhit.game_url' => 'https://game.example.test',
            'registration.demo_team_ids' => [Team::factory()->create(['name' => 'Demo'])->id],
        ]);

        $owner = User::factory()->withPersonalTeam()->create(['name' => 'Luis Gómez']);
        $owner->forceFill(['current_team_id' => $owner->ownedTeams()->firstOrFail()->id])->save();
        $owner->assignRole('admin');
        $owner->currentTeam->forceFill(['name' => 'Acme Studio'])->save();
        $department = EnterpriseDepartment::query()->create([
            'team_id' => $owner->current_team_id,
            'name' => 'Creativo',
            'color' => '#69bcff',
        ]);

        $this->withToken($owner->createToken('game')->plainTextToken)
            ->postJson('/api/growhit-game/invite-teammate', [
                'teamId' => $owner->current_team_id,
                'userId' => $owner->id,
                'confirmed' => true,
                'email' => 'nuevo@example.com',
                'departmentId' => $department->id,
                'title' => 'Diseño',
                'hours' => 20,
            ])
            ->assertStatus(202);

        $hash = '';
        Notification::assertSentOnDemand(GrowhitGameAccess::class, function (GrowhitGameAccess $notice) use (&$hash): bool
        {
            $this->assertSame('teammate', $notice->kind);
            $this->assertSame('Luis Gómez', $notice->inviterName);
            $this->assertSame('Acme Studio', $notice->teamName);
            $this->assertSame('Diseño', $notice->positionName);
            $this->assertSame('Creativo', $notice->areaName);
            $hash = explode('registro=', $notice->link)[1] ?? '';

            return $hash !== '';
        });

        $this->postJson('/api/auth/verify-game', ['hash' => $hash])->assertOk()
            ->assertJsonPath('teammate', true)
            ->assertJsonPath('teamName', 'Acme Studio')
            ->assertJsonPath('positionName', 'Diseño')
            ->assertJsonPath('existing', false);

        $this->postJson('/api/auth/register-game', [
            'firstName' => 'Nueva',
            'lastName' => 'Persona',
            'position' => 'Diseño',
            'password' => 'password123',
            'hash' => $hash,
            'avatar' => ['hair' => '#112233', 'shirt' => '#aabbcc', 'style' => 'short', 'accessory' => 'cap'],
        ])->assertOk();

        $invitee = User::query()->where('email', 'nuevo@example.com')->sole();
        $this->assertSame((int) $owner->current_team_id, (int) $invitee->current_team_id);
        $this->assertTrue($owner->currentTeam->fresh()->hasUserWithEmail('nuevo@example.com'));
        $this->assertDatabaseHas('enterprise_organizations', [
            'team_id' => $owner->current_team_id,
            'department_id' => $department->id,
            'name' => 'Diseño',
            'responsible_id' => $invitee->id,
        ]);
        $this->assertInstanceOf(EnterpriseOrganization::class, EnterpriseOrganization::query()
            ->where('responsible_id', $invitee->id)->where('name', 'Diseño')->first());
    }

    public function test_existing_user_joins_the_team_when_logging_in_with_teammate_hash(): void
    {
        Notification::fake();
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'web']);
        config([
            'growhit.lead_team_id' => Team::factory()->create()->id,
            'growhit.game_url' => 'https://game.example.test',
            'registration.demo_team_ids' => [Team::factory()->create(['name' => 'Demo'])->id],
        ]);

        $owner = User::factory()->withPersonalTeam()->create(['name' => 'Luis Gómez']);
        $owner->forceFill(['current_team_id' => $owner->ownedTeams()->firstOrFail()->id])->save();
        $owner->assignRole('admin');
        $department = EnterpriseDepartment::query()->create([
            'team_id' => $owner->current_team_id,
            'name' => 'Ventas',
            'color' => '#ff86ac',
        ]);
        $invitee = User::factory()->withPersonalTeam()->create([
            'email' => 'ya@example.com',
            'password' => bcrypt('secret123'),
        ]);
        $invitee->forceFill(['current_team_id' => $invitee->ownedTeams()->firstOrFail()->id])->save();

        $this->withToken($owner->createToken('game')->plainTextToken)
            ->postJson('/api/growhit-game/invite-teammate', [
                'teamId' => $owner->current_team_id,
                'userId' => $owner->id,
                'confirmed' => true,
                'email' => 'ya@example.com',
                'departmentId' => $department->id,
                'title' => 'Account',
                'hours' => 16,
            ])
            ->assertStatus(202);

        $hash = '';
        Notification::assertSentOnDemand(GrowhitGameAccess::class, function (GrowhitGameAccess $notice) use (&$hash): bool
        {
            $hash = explode('registro=', $notice->link)[1] ?? '';

            return $hash !== '';
        });

        $this->postJson('/api/auth/login', [
            'email' => 'ya@example.com',
            'password' => 'secret123',
            'hash' => $hash,
        ])->assertOk();

        $invitee->refresh();
        $this->assertSame((int) $owner->current_team_id, (int) $invitee->current_team_id);
        $this->assertDatabaseHas('enterprise_organizations', [
            'team_id' => $owner->current_team_id,
            'department_id' => $department->id,
            'name' => 'Account',
            'responsible_id' => $invitee->id,
        ]);
    }

    public function test_recommendation_mail_uses_referral_kind(): void
    {
        Notification::fake();
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        config([
            'growhit.lead_team_id' => Team::factory()->create()->id,
            'growhit.game_url' => 'https://game.example.test',
            'growhit.referral_credits' => 50,
        ]);
        $referrer = User::factory()->withPersonalTeam()->create(['name' => 'Ana Pérez']);
        $referrer->forceFill(['current_team_id' => $referrer->ownedTeams()->firstOrFail()->id])->save();

        $this->withToken($referrer->createToken('game')->plainTextToken)
            ->postJson('/api/auth/game-recommend', ['email' => 'amigo@example.com'])
            ->assertStatus(202);

        Notification::assertSentOnDemand(GrowhitGameAccess::class, function (GrowhitGameAccess $notice): bool
        {
            return $notice->kind === 'referral' && $notice->inviterName === 'Ana Pérez';
        });
    }
}
