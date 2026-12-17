<?php

namespace Tests\Feature\Api;

use App\Models\Team;
use App\Models\User;
use App\Notifications\GrowhitGameAccess;
use App\Services\Billing\AiWallet;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class GrowhitReferralTest extends TestCase
{
    use RefreshDatabase;

    public function test_recommendation_credits_both_players_when_the_invitee_registers(): void
    {
        Notification::fake();
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        config([
            'growhit.lead_team_id' => Team::factory()->create()->id,
            'growhit.game_url' => 'https://game.example.test',
            'growhit.referral_credits' => 50,
            'registration.demo_team_ids' => [Team::factory()->create(['name' => 'Demo'])->id],
            'services.stripe.growhit_credits.monthly_free' => 0,
        ]);
        $referrer = User::factory()->withPersonalTeam()->create();
        $referrer->forceFill(['current_team_id' => $referrer->ownedTeams()->firstOrFail()->id])->save();
        $wallet = app(AiWallet::class);
        $wallet->configure($referrer->current_team_id, 'prepaid', 0, $referrer->id, 'start');

        $this->withToken($referrer->createToken('game')->plainTextToken)
            ->postJson('/api/auth/game-recommend', ['email' => 'amigo@example.com'])
            ->assertStatus(202)
            ->assertJsonPath('credits', 50);

        $hash = $this->inviteHash();
        $this->postJson('/api/auth/verify-game', ['hash' => $hash])->assertOk()
            ->assertJsonPath('referral', true)->assertJsonPath('existing', false);

        $this->postJson('/api/auth/register-game', [
            'firstName' => 'Ami',
            'lastName' => 'Go',
            'position' => 'Ventas',
            'password' => 'password123',
            'hash' => $hash,
            'avatar' => ['hair' => '#112233', 'shirt' => '#aabbcc', 'style' => 'short', 'accessory' => 'cap'],
        ])->assertOk();

        $invitee = User::query()->where('email', 'amigo@example.com')->sole();
        $this->assertEquals(50, $wallet->summary($invitee->current_team_id)['bonus']);
        $this->assertEquals(50, $wallet->summary($referrer->current_team_id)['bonus']);
        $this->assertDatabaseHas('game_experiences', [
            'user_id' => $referrer->id,
            'action' => 'referral_joined',
        ]);
        $this->assertDatabaseHas('token_wallet_entries', [
            'team_id' => $invitee->current_team_id,
            'reference' => 'game-referral:invitee:referral:'.$referrer->id.':amigo@example.com',
        ]);
        $this->assertDatabaseHas('token_wallet_entries', [
            'team_id' => $referrer->current_team_id,
            'reference' => 'game-referral:referrer:referral:'.$referrer->id.':amigo@example.com',
        ]);
    }

    public function test_existing_invitee_earns_credits_on_login_with_hash(): void
    {
        Notification::fake();
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        config([
            'growhit.lead_team_id' => Team::factory()->create()->id,
            'growhit.game_url' => 'https://game.example.test',
            'growhit.referral_credits' => 25,
            'services.stripe.growhit_credits.monthly_free' => 0,
        ]);
        $referrer = User::factory()->withPersonalTeam()->create();
        $referrer->forceFill(['current_team_id' => $referrer->ownedTeams()->firstOrFail()->id])->save();
        $invitee = User::factory()->withPersonalTeam()->create([
            'email' => 'ya@example.com',
            'password' => bcrypt('secret123'),
        ]);
        $invitee->forceFill(['current_team_id' => $invitee->ownedTeams()->firstOrFail()->id])->save();
        $wallet = app(AiWallet::class);
        $wallet->configure($referrer->current_team_id, 'prepaid', 0, $referrer->id, 'start-r');
        $wallet->configure($invitee->current_team_id, 'prepaid', 0, $invitee->id, 'start-i');

        $this->withToken($referrer->createToken('game')->plainTextToken)
            ->postJson('/api/auth/game-recommend', ['email' => 'ya@example.com'])
            ->assertStatus(202);

        $hash = $this->inviteHash();
        $this->postJson('/api/auth/verify-game', ['hash' => $hash])->assertOk()
            ->assertJsonPath('existing', true)->assertJsonPath('referral', true);

        $this->postJson('/api/auth/login', [
            'email' => 'ya@example.com',
            'password' => 'secret123',
            'hash' => $hash,
        ])->assertOk();

        $this->assertEquals(25, $wallet->summary($invitee->current_team_id)['bonus']);
        $this->assertEquals(25, $wallet->summary($referrer->current_team_id)['bonus']);
    }

    private function inviteHash(): string
    {
        $hash = '';
        Notification::assertSentOnDemand(GrowhitGameAccess::class, function ($notice) use (&$hash): bool
        {
            $hash = explode('#registro=', $notice->link)[1] ?? '';

            return $hash !== '';
        });

        return $hash;
    }
}
