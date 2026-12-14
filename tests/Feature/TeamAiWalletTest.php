<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use App\Services\Billing\AiWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeamAiWalletTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $role): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->switchTeam($user->ownedTeams()->firstOrFail());
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    public function test_root_can_view_another_teams_balance_and_grant_demo_credits(): void
    {
        $root = $this->owner('root');
        $team = $this->owner('admin')->currentTeam;
        $wallet = $this->mock(AiWallet::class);
        $wallet->shouldReceive('summary')->twice()->with($team->id)->andReturn([
            'teamId' => $team->id, 'mode' => 'postpaid', 'balance' => 125, 'paid' => 100, 'bonus' => 25, 'monthly_free' => 500, 'monthly_free_override' => 500,
        ]);
        $this->actingAs($root);
        $url = route('account.ai-wallet.edit', $team);
        $this->view('account.name-cell', ['account' => Account::findOrFail($team->id)])->assertSee($url);
        $response = $this->get($url)->assertOk()->assertSeeText(['125,00', '100,00', '25,00', '500', '100 créditos = 1 USD', 'Mínimo gratuito mensual']);
        $reference = $response->viewData('reference');
        $this->assertTrue(Str::isUuid($reference));
        $response->assertSee($reference);
        $wallet->shouldReceive('configure')->once()->with($team->id, 'prepaid', 200, $root->id, $reference, 500);
        $this->put($url, [
            'mode' => 'prepaid', 'bonus' => '200', 'monthly_free' => '500', 'reference' => $reference,
            'team_id' => $root->current_team_id, 'actor_id' => $team->user_id,
        ])->assertRedirect($url);
        $this->get($url)->assertOk()->assertDontSee($reference);
    }

    public function test_root_can_change_mode_without_granting_credits(): void
    {
        $root = $this->owner('root');
        $reference = (string) Str::uuid();
        $this->mock(AiWallet::class)->shouldReceive('configure')->once()
            ->with($root->current_team_id, 'postpaid', 0, $root->id, $reference, 0);
        $this->actingAs($root)->put(route('account.ai-wallet.update', $root->currentTeam), [
            'mode' => 'postpaid', 'bonus' => '', 'monthly_free' => '0', 'reference' => $reference,
        ])->assertSessionHas('success');
    }

    public function test_invalid_grants_modes_and_references_are_rejected(): void
    {
        $root = $this->owner('root');
        $this->mock(AiWallet::class)->shouldNotReceive('configure');
        $this->actingAs($root);
        $url = route('account.ai-wallet.update', $root->currentTeam);
        foreach ([-1, 0, 1.5, 2147483648] as $bonus)
        {
            $this->putJson($url, ['mode' => 'prepaid', 'bonus' => $bonus, 'monthly_free' => 0, 'reference' => (string) Str::uuid()])
                ->assertJsonValidationErrors('bonus');
        }
        $this->putJson($url, ['mode' => 'free', 'monthly_free' => -1, 'reference' => 'bad'])->assertJsonValidationErrors(['mode', 'monthly_free', 'reference']);
    }

    public function test_owners_managers_and_root_in_client_context_cannot_access_wallet(): void
    {
        $owner = $this->owner('admin');
        $team = $owner->currentTeam;
        $manager = $this->owner('admin');
        $root = $this->owner('root');
        $team->users()->attach($manager, ['role' => 'admin']);
        $team->users()->attach($root, ['role' => 'client']);
        $this->mock(AiWallet::class)->shouldNotReceive('summary', 'configure');
        $url = route('account.ai-wallet.edit', $team);

        foreach ([$owner, $manager, $root] as $user)
        {
            $this->assertTrue($user->switchTeam($team));
            $this->actingAs($user);
            $this->view('account.name-cell', ['account' => Account::findOrFail($team->id)])->assertDontSee($url);
            $this->getJson($url)->assertForbidden();
            $this->putJson($url, ['mode' => 'postpaid', 'bonus' => 100, 'monthly_free' => 0, 'reference' => (string) Str::uuid()])
                ->assertForbidden();
        }
    }
}
