<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitVisionSessionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/growhit-game/agents/vision-session';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.growhit_credits.monthly_free' => 0]);
    }

    private function manager(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return $user;
    }

    /** @return array{teamId: int, userId: int} */
    private function scope(User $user): array
    {
        return ['teamId' => $user->current_team_id, 'userId' => $user->id];
    }

    public function test_guests_cannot_open_a_vision_session(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();
    }

    public function test_client_membership_cannot_open_a_vision_session(): void
    {
        $owner = $this->manager();
        $client = User::factory()->create(['current_team_id' => $owner->current_team_id]);
        $client->assignRole('admin');
        $owner->currentTeam->users()->attach($client->id, ['role' => 'client']);
        auth()->forgetGuards();
        $this->withToken($client->createToken('client')->plainTextToken);

        $this->postJson(self::URL, $this->scope($client))->assertForbidden();
    }

    public function test_scope_and_wallet_are_checked_before_opening_a_session(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        app(AiWallet::class)->configure($user->current_team_id, 'prepaid', 0, $user->id, 'empty');

        $this->postJson(self::URL, [])->assertUnprocessable()->assertJsonValidationErrors(['teamId', 'userId']);
        $this->postJson(self::URL, ['teamId' => $scope['teamId'] + 1] + $scope)->assertConflict();
        $this->postJson(self::URL, ['userId' => $user->id + 1] + $scope)->assertConflict();
        $this->postJson(self::URL, $scope)->assertStatus(402);
    }

    public function test_a_player_can_open_a_live_vision_session(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        app(AiWallet::class)->configure($scope['teamId'], 'prepaid', 500, $user->id, 'grant');

        $response = $this->postJson(self::URL, $scope)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $sessionId = $response->json('sessionId');
        $this->assertIsString($sessionId);
        $this->assertNotSame('', $sessionId);
        $this->assertSame([
            'team_id' => $scope['teamId'],
            'user_id' => $scope['userId'],
            'demo' => false,
        ], app(GrowhitVisionSessionService::class)->find($sessionId));
        $this->assertSame(['sessionId'], array_keys($response->json()));
    }
}
