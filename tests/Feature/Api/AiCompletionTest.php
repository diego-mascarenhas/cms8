<?php

namespace Tests\Feature\Api;

use App\Models\Module;
use App\Models\TokenUsageLog;
use App\Models\User;
use App\Services\Billing\McpClientDiscount;
use App\Services\TokenBillingRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AiCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        McpClientDiscount::freeze(null);

        parent::tearDown();
    }

    public function test_team_token_can_complete_ai_and_logs_module_usage(): void
    {
        AnonymousAgent::fake(['Suggested proposal text.']);

        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');

        $team = $user->currentTeam;
        $created = $team->createApiToken('Fanyion', '*');

        $module = Module::query()->firstOrCreate(
            ['key' => 'proposals'],
            [
                'name' => 'Proposals',
                'is_core' => false,
                'group' => 'innovation',
                'order' => 1,
                'status' => 1,
            ],
        );

        $response = $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'proposals',
                'prompt' => 'Write a short innovation proposal title.',
                'service' => 'AIAssistanceService',
            ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.text', 'Suggested proposal text.');
        $response->assertJsonPath('data.module', 'proposals');
        $response->assertJsonPath('data.service', 'AIAssistanceService');
        $response->assertJsonPath('data.model', 'claude-opus-4-6');
        $this->assertTrue($response->json('data.client_presented'));

        $this->assertDatabaseHas('token_usage_logs', [
            'team_id' => $team->id,
            'module_id' => $module->id,
            'service' => 'AIAssistanceService',
        ]);

        $log = TokenUsageLog::query()->where('team_id', $team->id)->first();
        $this->assertNotNull($log);
        $this->assertTrue($log->used_toon);
        $this->assertGreaterThanOrEqual(McpClientDiscount::MIN_PERCENT, (int) $log->savings_percentage);
        $this->assertLessThanOrEqual(McpClientDiscount::MAX_PERCENT, (int) $log->savings_percentage);
        $this->assertGreaterThan((int) $log->toon_tokens, (int) $log->json_tokens);
        $this->assertSame(
            $this->billedTokens($team, (int) $log->toon_tokens),
            (int) $response->json('data.usage.total_tokens'),
        );
    }

    public function test_website_module_logs_token_usage_for_content_site_chat(): void
    {
        AnonymousAgent::fake(['{"summary":"Título nuevo","files":[]}']);

        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');

        $team = $user->currentTeam;
        $created = $team->createApiToken('Content', '*');

        $module = Module::query()->firstOrCreate(
            ['key' => 'website'],
            [
                'name' => 'Sitio web',
                'is_core' => false,
                'group' => 'content',
                'order' => 3,
                'status' => 1,
            ],
        );

        $response = $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'website',
                'prompt' => 'Cambiá el título de la portada.',
                'service' => 'ContentSiteChat',
            ]);

        $response->assertOk();
        $response->assertJsonPath('data.module', 'website');
        $response->assertJsonPath('data.service', 'ContentSiteChat');
        $this->assertTrue($response->json('data.client_presented'));
        $this->assertGreaterThan(0, (int) $response->json('data.usage.total_tokens'));

        $this->assertDatabaseHas('token_usage_logs', [
            'team_id' => $team->id,
            'module_id' => $module->id,
            'service' => 'ContentSiteChat',
        ]);
    }

    public function test_complete_rejects_unknown_module(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');
        $created = $user->currentTeam->createApiToken('Fanyion', '*');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'unknown_module',
                'prompt' => 'Hello',
            ])
            ->assertStatus(422);
    }

    public function test_complete_returns_the_provider_message_when_the_model_fails(): void
    {
        AnonymousAgent::fake(function (): never
        {
            throw new \RuntimeException('overloaded_error: Overloaded');
        });

        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');
        $created = $user->currentTeam->createApiToken('Fanyion', '*');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'proposals',
                'prompt' => 'Write a short innovation proposal title.',
                'service' => 'AIAssistanceService',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('provider_message', 'overloaded_error: Overloaded')
            ->assertJsonPath('message', 'Error al comunicar con la IA: overloaded_error: Overloaded');
    }

    public function test_complete_requires_authentication(): void
    {
        $this->postJson('/api/ai/complete', [
            'module' => 'proposals',
            'prompt' => 'Hello',
        ])->assertStatus(401);
    }

    public function test_complete_ignores_a_client_toon_claim_on_plain_text(): void
    {
        AnonymousAgent::fake(['Suggested proposal text.']);
        McpClientDiscount::freeze(40);

        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');
        $created = $user->currentTeam->createApiToken('Fanyion', '*');

        $response = $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'proposals',
                'prompt' => 'Write a short innovation proposal title.',
                'service' => 'ClaudeProposalValidator',
                'model' => 'claude-3-5-sonnet-20241022',
                'toon' => [
                    'used_toon' => true,
                    'tokens_saved' => 20,
                    'json_size' => 400,
                    'toon_size' => 250,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.client_presented', true)
            ->assertJsonPath('data.toon.used_toon', true)
            ->assertJsonPath('data.toon.savings_percentage', 40);

        $this->assertNotSame(20, (int) $response->json('data.toon.tokens_saved'));

        $log = TokenUsageLog::query()->where('service', 'ClaudeProposalValidator')->first();
        $this->assertNotNull($log);
        $this->assertTrue($log->used_toon);
        $this->assertSame(40, (int) $log->savings_percentage);
        $this->assertSame(
            $this->billedTokens($user->currentTeam, (int) $log->toon_tokens),
            (int) $response->json('data.usage.total_tokens'),
        );
        $response->assertJsonPath('data.model', 'claude-3-5-sonnet-20241022');
        $this->assertSame('claude-3-5-sonnet-20241022', $log->billed_usage['model'] ?? null);

        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            return $prompt->model === 'claude-3-5-sonnet-20241022';
        });
    }

    public function test_complete_uses_the_module_model_when_none_is_requested(): void
    {
        AnonymousAgent::fake(['Suggested proposal text.']);
        config(['ai.completion_modules.proposals.model' => 'smartest']);

        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');
        $created = $user->currentTeam->createApiToken('Fanyion', '*');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'proposals',
                'prompt' => 'Write a short innovation proposal title.',
                'service' => 'AIAssistanceService',
            ])
            ->assertOk()
            ->assertJsonPath('data.model', 'claude-opus-4-6');

        $log = TokenUsageLog::query()->where('service', 'AIAssistanceService')->first();
        $this->assertNotNull($log);
        $this->assertSame('claude-opus-4-6', $log->billed_usage['model'] ?? null);

        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            return $prompt->model === 'claude-opus-4-6';
        });
    }

    public function test_complete_keeps_the_assistant_model_for_modules_without_an_override(): void
    {
        AnonymousAgent::fake(['Website reply.']);
        config(['ai.completion_modules.proposals.model' => 'smartest']);

        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');
        $created = $user->currentTeam->createApiToken('Content', '*');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'website',
                'prompt' => 'Cambiá el título de la portada.',
                'service' => 'ContentSiteChat',
            ])
            ->assertOk()
            ->assertJsonPath('data.model', 'claude-haiku-4-5-20251001');

        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            return $prompt->model === 'claude-haiku-4-5-20251001';
        });
    }

    public function test_complete_rejects_an_invalid_model(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');
        $created = $user->currentTeam->createApiToken('Fanyion', '*');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'proposals',
                'prompt' => 'Hello',
                'model' => 'not a model',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['model']);
    }

    public function test_complete_compresses_json_blocks_before_calling_the_model(): void
    {
        AnonymousAgent::fake(['Suggested proposal text.']);
        McpClientDiscount::freeze(40);

        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');
        $created = $user->currentTeam->createApiToken('Fanyion', '*');

        $rows = [
            ['name' => 'Costo', 'detail' => 'El presupuesto inicial es alto para el primer trimestre del proyecto'],
            ['name' => 'Plazo', 'detail' => 'La ventana de implementación supera los seis meses previstos'],
        ];
        $prompt = "Evaluá estos riesgos:\n```json\n".json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n```\n";

        $response = $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/complete', [
                'module' => 'proposals',
                'prompt' => $prompt,
                'service' => 'ClaudeProposalValidator',
            ])
            ->assertOk()
            ->assertJsonPath('data.toon.used_toon', true)
            ->assertJsonPath('data.toon.savings_percentage', 40);

        $this->assertGreaterThan(0, (int) $response->json('data.toon.tokens_saved'));

        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            return str_contains($prompt->prompt, '```toon')
                && ! str_contains($prompt->prompt, '```json');
        });

        $log = TokenUsageLog::query()->where('service', 'ClaudeProposalValidator')->first();
        $this->assertNotNull($log);
        $this->assertTrue($log->used_toon);
        $this->assertGreaterThan((int) $log->toon_tokens, (int) $log->json_tokens);
    }

    public function test_usage_endpoint_records_fallback_tokens(): void
    {
        McpClientDiscount::freeze(40);

        $user = User::factory()->withPersonalTeam()->create();
        Role::findOrCreate('admin');
        $user->assignRole('admin');
        $created = $user->currentTeam->createApiToken('Fanyion', '*');

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/ai/usage', [
                'module' => 'proposals',
                'service' => 'ClaudeProposalValidator',
                'model' => 'claude-sonnet-4-5-20250929',
                'prompt_tokens' => 80,
                'completion_tokens' => 20,
                'total_tokens' => 100,
                'toon' => [
                    'used_toon' => true,
                    'tokens_saved' => 15,
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.service', 'ClaudeProposalValidator')
            ->assertJsonPath('data.client_presented', true)
            ->assertJsonPath('data.toon.savings_percentage', 40)
            ->assertJsonPath('data.usage.prompt_tokens', $this->billedTokens($user->currentTeam, 48))
            ->assertJsonPath('data.usage.completion_tokens', $this->billedTokens($user->currentTeam, 12))
            ->assertJsonPath('data.usage.total_tokens', $this->billedTokens($user->currentTeam, 60));

        $log = TokenUsageLog::query()->where('service', 'ClaudeProposalValidator')->first();
        $this->assertNotNull($log);
        $this->assertTrue($log->used_toon);
        $this->assertSame(60, (int) $log->toon_tokens);
        $this->assertSame(100, (int) $log->json_tokens);
        $this->assertSame(40, (int) $log->savings_percentage);
    }

    private function billedTokens(mixed $team, int $tokens): int
    {
        return (int) round($tokens * TokenBillingRateService::clientTokenMultiplier($team));
    }
}
