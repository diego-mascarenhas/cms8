<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\OpenRouterModelCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitLiveMeetingTest extends TestCase
{
    use RefreshDatabase;

    private const TURN = '/api/growhit-game/meetings/live-turn';

    private const ANALYSIS = '/api/growhit-game/meetings/live-analysis';

    private const TOKEN_URL = 'https://api.elevenlabs.io/v1/single-use-token/realtime_scribe?max_session_duration_seconds=30';

    private const TURNS = [
        ['speaker' => 'Luis', 'start' => 0, 'end' => 2, 'text' => '¿Quién revisa el plan?'],
        ['speaker' => 'Ana', 'start' => 2.75, 'end' => 5, 'text' => 'Yo reviso el plan.'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.stripe.growhit_credits.monthly_free' => 0,
            'ai.providers.eleven.key' => 'test-key',
            'ai.providers.eleven.node_binary' => 'node',
        ]);
        Http::preventStrayRequests();
        Process::fake();
        AnonymousAgent::fake();
    }

    private function manager(bool $enabled = true): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        if ($enabled)
        {
            $this->enableTeamModules($user->currentTeam, ['meetings']);
        }
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return $user;
    }

    private function scope(User $user): array
    {
        return ['team_id' => $user->current_team_id, 'user_id' => $user->id];
    }

    private function audio(int $bytes = 16000): array
    {
        return ['language' => 'es', 'audio' => base64_encode(str_repeat("\x01", $bytes))];
    }

    public function test_only_sanctum_users_can_access_live_endpoints(): void
    {
        $this->postJson(self::TURN)->assertUnauthorized();
        $this->postJson(self::ANALYSIS)->assertUnauthorized();
        $user = $this->manager();
        $this->withToken($user->currentTeam->createApiToken('Meetings')['plain']);
        $this->postJson(self::TURN, $this->scope($user) + $this->audio())->assertUnauthorized();
        $this->postJson(self::ANALYSIS, $this->scope($user) + ['turns' => self::TURNS, 'final' => true])->assertUnauthorized();
    }

    public function test_disabled_module_and_non_manager_are_rejected(): void
    {
        $owner = $this->manager(false);
        $this->postJson(self::TURN, $this->scope($owner) + $this->audio())->assertForbidden();
        $this->enableTeamModules($owner->currentTeam, ['meetings']);
        $employee = User::factory()->create(['current_team_id' => $owner->current_team_id]);
        $employee->assignRole('admin');
        $owner->currentTeam->users()->attach($employee->id, ['role' => 'employee']);
        auth()->forgetGuards();
        $this->withToken($employee->createToken('employee')->plainTextToken);
        $this->postJson(self::ANALYSIS, $this->scope($employee) + ['turns' => self::TURNS, 'final' => false])->assertForbidden();
        AnonymousAgent::assertNeverPrompted();
        Http::assertNothingSent();
    }

    public function test_scope_and_wallet_are_checked_before_calling_providers(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        app(AiWallet::class)->configure($user->current_team_id, 'prepaid', 0, $user->id, 'empty');
        foreach ([self::TURN => $this->audio(), self::ANALYSIS => ['turns' => self::TURNS, 'final' => false]] as $url => $body)
        {
            $this->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors(['team_id', 'user_id']);
            $this->postJson($url, ['team_id' => $scope['team_id'] + 1] + $scope + $body)->assertConflict();
            $this->postJson($url, ['user_id' => $user->id + 1] + $scope + $body)->assertConflict();
            $this->postJson($url, $scope + $body)->assertStatus(402);
        }
        Http::assertNothingSent();
        Process::assertNothingRan();
        AnonymousAgent::assertNeverPrompted();
    }

    public function test_turn_only_accepts_complete_bounded_spanish_pcm(): void
    {
        $scope = $this->scope($this->manager());
        foreach ([['audio' => 'not base64!'], $this->audio(15998), $this->audio(16001), $this->audio(480002)] as $invalid)
        {
            $this->postJson(self::TURN, $scope + $invalid + $this->audio())->assertJsonValidationErrors('audio');
        }
        $this->postJson(self::TURN, $scope + ['language' => 'en'] + $this->audio())->assertJsonValidationErrors('language');
        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    public function test_scribe_only_receives_a_single_use_token_via_stdin_and_bills_pcm_duration(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        app(AiWallet::class)->configure($scope['team_id'], 'prepaid', 500, $user->id, 'grant');
        Http::fake([self::TOKEN_URL => Http::response(['token' => 'single-use'])]);
        Process::fake(['*' => Process::result(output: '{"text":" Hola equipo "}')]);

        foreach ([16000 => 1, 32002 => 2, 480000 => 15] as $bytes => $seconds)
        {
            $audio = $this->audio($bytes);
            $this->postJson(self::TURN, $scope + $audio)
                ->assertOk()->assertExactJson(['text' => 'Hola equipo'])->assertHeader('Cache-Control', 'no-store, private');
            Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['node', base_path('scripts/scribe-realtime.mjs')]
                && json_decode($process->input, true) === ['token' => 'single-use', 'audio' => $audio['audio']]
                && $process->environment['ELEVENLABS_API_KEY'] === false && $process->timeout === 14);
            $this->assertDatabaseHas('voice_recognition_usage_logs', $scope + ['seconds' => $seconds, 'source' => 'growhit-live']);
        }
        Http::assertSent(fn (Request $request): bool => $request->url() === self::TOKEN_URL
            && $request->hasHeader('xi-api-key', 'test-key') && ! isset($request['audio']));
        Http::assertSentCount(3);
        $this->assertDatabaseCount('voice_recognition_usage_logs', 3);
        $this->assertDatabaseHas('token_wallet_entries', ['team_id' => $scope['team_id'], 'kind' => 'recognition']);
        $this->assertDatabaseCount('meeting_transcripts', 0);
    }

    public function test_scribe_failures_are_private_and_not_billed(): void
    {
        $payload = $this->scope($this->manager()) + $this->audio();
        Http::fake([self::TOKEN_URL => Http::sequence()->push('test-key', 401)->push(['token' => 'single-use'])]);
        Process::fake(['*' => Process::result(errorOutput: 'single-use', exitCode: 1)]);
        $this->postJson(self::TURN, $payload)->assertStatus(502)->assertDontSee('test-key');
        Process::assertNothingRan();
        $this->postJson(self::TURN, $payload)->assertStatus(502)->assertDontSee('single-use');
        $this->assertDatabaseCount('voice_recognition_usage_logs', 0);
    }

    public function test_invalid_turns_do_not_reach_analysis(): void
    {
        $scope = $this->scope($this->manager());
        $this->postJson(self::ANALYSIS, $scope + ['turns' => [], 'final' => 'yes'])->assertJsonValidationErrors(['turns', 'final']);
        $this->postJson(self::ANALYSIS, $scope + ['turns' => array_fill(0, 241, self::TURNS[0]), 'final' => true])
            ->assertJsonValidationErrors('turns');
        $this->postJson(self::ANALYSIS, $scope + ['turns' => [
            ['speaker' => '', 'start' => -1, 'end' => 2, 'text' => ''],
            ['speaker' => 'Ana', 'start' => 2, 'end' => 1, 'text' => 'Test'],
        ], 'final' => true])->assertJsonValidationErrors(['turns.0.speaker', 'turns.0.start', 'turns.0.text', 'turns.1.end']);
        AnonymousAgent::assertNeverPrompted();
    }

    public function test_live_and_final_analysis_use_source_timestamps_and_only_record_usage(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        $this->mock(OpenRouterModelCatalog::class)->shouldReceive('find')->andReturn([
            'prompt_per_million' => 1.0, 'completion_per_million' => 5.0,
        ]);
        app(AiWallet::class)->configure($scope['team_id'], 'prepaid', 500, $user->id, 'grant');
        $result = ['summary' => 'Ana revisará el plan.', 'topic' => 'Plan'];
        $json = json_encode($result + ['items' => [
            ['kind' => 'question', 'text' => '¿Quién lo revisa?', 'source' => 0, 'owner' => 'Falso'],
            ['kind' => 'task', 'text' => 'Revisar el plan', 'source' => 1, 'owner' => 'Ana', 'at' => 999],
            ['kind' => 'task', 'text' => 'Sin fuente', 'source' => 8],
            ['kind' => 'invalid', 'text' => 'Inventado', 'source' => 1],
        ]], JSON_THROW_ON_ERROR);
        AnonymousAgent::fake([$json, $json]);
        foreach ([false, true] as $final)
        {
            $this->postJson(self::ANALYSIS, $scope + ['turns' => self::TURNS, 'final' => $final])
                ->assertOk()->assertExactJson($result + ['items' => [
                    ['kind' => 'question', 'text' => '¿Quién lo revisa?', 'at' => 0],
                    ['kind' => 'task', 'text' => 'Revisar el plan', 'owner' => 'Ana', 'at' => 2.75],
                ]]);
            AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt): bool => json_decode($prompt->prompt, true)['final'] === $final);
        }
        $this->assertDatabaseCount('token_usage_logs', 2);
        $this->assertDatabaseHas('token_usage_logs', ['team_id' => $scope['team_id'], 'service' => 'GrowhitMeetingAnalysisService']);
        $this->assertDatabaseHas('token_wallet_entries', ['team_id' => $scope['team_id'], 'kind' => 'tokens']);
        foreach (['meeting_transcripts', 'calendar_events', 'tasks'] as $table)
        {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_topics_combine_prior_context_voice_and_chat_with_verified_sources_and_owners(): void
    {
        $scope = $this->scope($this->manager());
        $prior = '[Resumen previo] '.str_repeat('Presupuesto. ', 300).'Pendiente.';
        $turns = [
            ['speaker' => 'Acta parcial', 'start' => 0, 'end' => 0, 'text' => $prior],
            ...self::TURNS,
            ['speaker' => 'Luis', 'start' => 7, 'end' => 7, 'text' => '[Chat] Aprobamos el plan.'],
        ];
        $topic = ['title' => 'Plan', 'conclusion' => 'Aprobado, pendiente de revisión.'];
        $base = ['summary' => 'Se aprobó el plan.', 'topic' => 'Plan', 'items' => []];
        AnonymousAgent::fake([json_encode($base + ['topics' => [
            $topic + ['items' => [
                ['kind' => 'task', 'text' => 'Revisar', 'owner' => 'Ana', 'source' => 2, 'at' => 123],
                ['kind' => 'decision', 'text' => 'Aprobar', 'owner' => 'Luis', 'source' => 3],
                ['kind' => 'task', 'text' => 'Preparar', 'owner' => 'Acta parcial', 'source' => 1],
                ['kind' => 'task', 'text' => 'Sin fuente', 'source' => 88],
                ['kind' => 'unknown', 'text' => 'Otro', 'source' => 1],
            ]],
            ['title' => '', 'conclusion' => 'No válido', 'items' => []],
            ['title' => 'Otro', 'items' => []],
        ]], JSON_THROW_ON_ERROR)]);

        $this->postJson(self::ANALYSIS, $scope + ['turns' => $turns, 'final' => true])
            ->assertOk()->assertExactJson($base + ['topics' => [$topic + ['items' => [
                ['kind' => 'task', 'text' => 'Revisar', 'owner' => 'Ana', 'at' => 2.75],
                ['kind' => 'decision', 'text' => 'Aprobar', 'at' => 7],
                ['kind' => 'task', 'text' => 'Preparar', 'at' => 0],
            ]]]]);
        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt): bool => json_decode($prompt->prompt, true)['turns'][0]['text'] === $prior);
        $this->assertDatabaseCount('token_usage_logs', 1);
    }

    public function test_only_closed_topics_share_positions_supported_by_the_actual_speaker_or_chat_author(): void
    {
        $scope = $this->scope($this->manager());
        $turns = [
            ['speaker' => 'Ana', 'start' => 0, 'end' => 1, 'text' => 'Prefiero el jueves.'],
            ['speaker' => 'Luis', 'start' => 2, 'end' => 2, 'text' => '[Chat] No acepto el jueves.'],
            ['speaker' => 'Ana', 'start' => 3, 'end' => 4, 'text' => 'Cambio de opinión. No acepto el jueves.'],
            ['speaker' => 'Sol', 'start' => 5, 'end' => 6, 'text' => 'Yo sí acepto el jueves. Lo dejamos pendiente.'],
            ['speaker' => 'Acta parcial', 'start' => 0, 'end' => 0, 'text' => '[Resumen previo] A favor.'],
        ];
        $topic = ['title' => 'Entrega', 'conclusion' => 'Sin acuerdo sobre la fecha.'];
        $proposal = ['text' => 'Entregar el jueves'];
        $items = [
            $proposal + ['source' => 2, 'kind' => 'disagreement', 'quote' => 'No acepto el jueves'],
            $proposal + ['source' => 0, 'kind' => 'agreement', 'quote' => 'Prefiero el jueves'],
            $proposal + ['source' => 1, 'kind' => 'disagreement', 'quote' => 'No acepto el jueves', 'speaker' => 'Otro'],
            $proposal + ['source' => 3, 'kind' => 'agreement', 'quote' => 'Yo sí acepto el jueves'],
            $proposal + ['source' => 4, 'kind' => 'agreement', 'quote' => 'A favor'],
            $proposal + ['source' => 3, 'kind' => 'disagreement', 'quote' => 'Cita inventada'],
            $proposal + ['source' => 1, 'kind' => 'agreement'],
        ];
        AnonymousAgent::fake([json_encode([
            'summary' => 'Acta interna', 'topic' => 'Costes', 'items' => [],
            'topics' => [
                $topic + ['closedBy' => 3, 'items' => $items],
                ['title' => 'Costes', 'conclusion' => 'En discusión', 'closedBy' => null, 'items' => []],
                $topic + ['closedBy' => 4, 'items' => []],
                $topic + ['closedBy' => 99, 'items' => []],
            ],
        ], JSON_THROW_ON_ERROR)]);

        $this->postJson(self::ANALYSIS, $scope + ['turns' => $turns, 'final' => false])
            ->assertOk()->assertJsonCount(3, 'topics.0.items')
            ->assertJsonPath('topics.0.items.0.text', 'Ana: Entregar el jueves')
            ->assertJsonPath('closedTopics', [$topic + ['at' => 5, 'positions' => [
                ['kind' => 'disagreement', 'at' => 3, 'text' => 'Entregar el jueves', 'speaker' => 'Ana'],
                ['kind' => 'disagreement', 'at' => 2, 'text' => 'Entregar el jueves', 'speaker' => 'Luis'],
                ['kind' => 'agreement', 'at' => 5, 'text' => 'Entregar el jueves', 'speaker' => 'Sol'],
            ]]])->assertDontSee('Cita inventada');
    }

    public function test_malformed_model_output_is_metered_but_never_returned(): void
    {
        $scope = $this->scope($this->manager());
        AnonymousAgent::fake(['invalid-private-response']);
        $this->postJson(self::ANALYSIS, $scope + ['turns' => self::TURNS, 'final' => false])
            ->assertStatus(502)->assertDontSee('invalid-private-response');
        $this->assertDatabaseCount('token_usage_logs', 1);
    }

    public function test_analysis_throttle_is_separate_from_turns(): void
    {
        $scope = $this->scope($this->manager());
        for ($i = 0; $i < 12; $i++)
        {
            $this->postJson(self::ANALYSIS, $scope)->assertUnprocessable();
        }
        $this->postJson(self::ANALYSIS, $scope)->assertTooManyRequests();
        $this->postJson(self::TURN, $scope)->assertUnprocessable();
    }
}
