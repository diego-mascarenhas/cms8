<?php

namespace Tests\Feature\Api;

use App\Models\Module;
use App\Models\Prompt;
use App\Models\User;
use App\Services\AssistantChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StrategyApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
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

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return [$user, $team->fresh(), $user->createToken('idoneo-strategy')->plainTextToken];
    }

    public function test_guest_cannot_read_strategy(): void
    {
        $this->getJson('/api/strategy')->assertUnauthorized();
    }

    public function test_returns_twelve_strategy_steps(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/strategy')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.current_level', 1)
            ->assertJsonPath('data.can_edit', true)
            ->assertJsonCount(12, 'data.steps')
            ->assertJsonPath('data.steps.0.number', 1)
            ->assertJsonPath('data.steps.11.number', 12);
    }

    public function test_saves_strategy_fields_and_advances_level(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/strategy', [
                'strategy' => [
                    'ideal_client' => 'Dueños de pymes de servicios',
                    'offer' => 'Diagnóstico comercial',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.values.ideal_client', 'Dueños de pymes de servicios')
            ->assertJsonPath('data.values.offer', 'Diagnóstico comercial')
            ->assertJsonPath('data.steps.0.filled', 2);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/strategy/level/1')
            ->assertOk()
            ->assertJsonPath('data.fields.0.key', 'ideal_client')
            ->assertJsonPath('data.fields.0.value', 'Dueños de pymes de servicios');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/strategy/advance')
            ->assertOk()
            ->assertJsonPath('data.current_level', 2);

        $saved = $team->fresh()->getDecodedBusinessConfig();
        $this->assertSame('Dueños de pymes de servicios', $saved['strategy']['ideal_client']);
        $this->assertSame(2, $saved['strategy_level']);
    }

    public function test_rejects_unknown_strategy_level(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/strategy/level/13')
            ->assertNotFound();
    }

    public function test_strategy_analysis_requires_a_challenge(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/team/business-profile/strategy-analysis')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['business_challenge']);
    }

    public function test_strategy_analysis_uses_the_twelve_step_prompt(): void
    {
        [, $team, $token] = $this->adminWithToken();

        $module = Module::query()->firstOrCreate(
            ['key' => 'contacts'],
            ['name' => 'Contacts', 'icon' => 'ti-users', 'status' => 1],
        );

        Prompt::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'section_key' => 'landing',
            'section_label' => 'Estrategia (12 pasos)',
            'prompt_instruction' => 'Lista los 12 pasos.',
            'is_active' => true,
            'order' => 0,
        ]);

        $team->setSetting('business_config', [
            'business_name' => 'Norte SA',
            'business_challenge' => 'No llegan consultas calificadas.',
        ], [
            'type' => 'json',
            'group' => 'business-config',
        ]);

        $this->mock(AssistantChatService::class, function ($mock) use ($team): void
        {
            $mock->shouldReceive('run')
                ->once()
                ->withArgs(function (string $message, ?int $teamId, $image, $audio, bool $voice, ?string $promptKey) use ($team): bool
                {
                    return str_contains($message, 'No llegan consultas calificadas.')
                        && $teamId === (int) $team->id
                        && $image === null
                        && $audio === null
                        && $voice === false
                        && in_array($promptKey, ['landing', 'contacts:landing'], true);
                })
                ->andReturn([
                    'response' => "1. ✓ Tu dossier comercial\n¿Te gustaría profundizar en alguno de estos puntos?",
                ]);
        });

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/team/business-profile/strategy-analysis')
            ->assertOk()
            ->assertJsonPath('data.strategy_analysis', "1. ✓ Tu dossier comercial\n¿Te gustaría profundizar en alguno de estos puntos?");

        $saved = $team->fresh()->getDecodedBusinessConfig();
        $this->assertSame("1. ✓ Tu dossier comercial\n¿Te gustaría profundizar en alguno de estos puntos?", $saved['_strategy_analysis']);
        $this->assertArrayNotHasKey('_summary', $saved);
    }
}
