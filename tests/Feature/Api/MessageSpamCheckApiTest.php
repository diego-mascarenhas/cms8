<?php

namespace Tests\Feature\Api;

use App\Models\Message;
use App\Models\Module;
use App\Models\Team;
use App\Models\User;
use App\Services\Mail\MailerSpamAnalysisService;
use Database\Seeders\MessageTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Jetstream\Features;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MessageSpamCheckApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MessageTypeSeeder::class);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    /**
     * @return array{0: Team, 1: string}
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

        Module::query()->firstOrCreate(
            ['key' => 'mailer'],
            [
                'name' => 'Mailer',
                'icon' => 'mail',
                'description' => 'Mailer',
                'is_core' => false,
                'status' => 1,
            ],
        );
        $team->enableModule('mailer');

        return [$team->fresh(), $user->createToken('idoneo-mailer-spam')->plainTextToken];
    }

    private function message(Team $team): Message
    {
        return Message::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Asunto guardado',
            'text' => 'Texto guardado',
            'type_id' => 1,
            'status_id' => 0,
            'mail_html' => '<p>HTML guardado</p>',
        ]);
    }

    public function test_analyzes_the_edited_content_without_saving_it(): void
    {
        [$team, $token] = $this->adminWithToken();
        $message = $this->message($team);

        AnonymousAgent::fake([json_encode([
            'score' => 6.24,
            'summary' => 'El asunto suena a spam.',
            'suggestions' => [
                ['area' => 'subject', 'title' => 'Bajá las mayúsculas', 'detail' => 'Cambiá "GRATIS!!!" por "Novedades de enero".'],
            ],
        ])]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/message/{$message->id}/spam-check", [
                'name' => 'GRATIS GRATIS!!!',
                'text' => 'Texto editado',
                'mail_html' => '<p>HTML editado</p><img src="data:image/png;base64,AAAABBBB">',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.score', 6.2)
            ->assertJsonPath('data.max_score', 10)
            ->assertJsonPath('data.risk', 'high')
            ->assertJsonPath('data.suggestions.0.area', 'subject')
            ->assertJsonPath('data.suggestions.0.title', 'Bajá las mayúsculas');

        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'GRATIS GRATIS!!!')
            && str_contains($prompt->prompt, 'Texto editado')
            && str_contains($prompt->prompt, 'HTML editado')
            && ! str_contains($prompt->prompt, 'AAAABBBB')
            && ! str_contains($prompt->prompt, 'guardado'));

        $this->assertSame('Asunto guardado', $message->fresh()->name);
    }

    public function test_falls_back_to_the_saved_message(): void
    {
        [$team, $token] = $this->adminWithToken();
        $message = $this->message($team);

        AnonymousAgent::fake(['{"score":1,"summary":"Todo bien.","suggestions":[]}']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/message/{$message->id}/spam-check")
            ->assertOk()
            ->assertJsonPath('data.risk', 'low');

        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Asunto guardado')
            && str_contains($prompt->prompt, 'Texto guardado')
            && str_contains($prompt->prompt, 'HTML guardado'));
    }

    public function test_reports_an_invalid_ai_response(): void
    {
        [$team, $token] = $this->adminWithToken();
        $message = $this->message($team);

        AnonymousAgent::fake(['No puedo responder.']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/message/{$message->id}/spam-check", ['name' => 'Hola'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_rejects_empty_content(): void
    {
        [$team, $token] = $this->adminWithToken();
        $message = $this->message($team);

        AnonymousAgent::fake();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/message/{$message->id}/spam-check", ['name' => '', 'text' => '', 'mail_html' => null])
            ->assertStatus(422);

        AnonymousAgent::assertNeverPrompted();
    }

    public function test_cannot_analyze_another_teams_message(): void
    {
        [$otherTeam] = $this->adminWithToken();
        $message = $this->message($otherTeam);
        [, $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/message/{$message->id}/spam-check", ['name' => 'Hola'])
            ->assertNotFound();
    }

    public function test_guest_cannot_analyze_spam(): void
    {
        $this->postJson('/api/message/1/spam-check', ['name' => 'Hola'])->assertUnauthorized();
    }

    public function test_parse_clamps_the_score_and_normalizes_suggestions(): void
    {
        $service = app(MailerSpamAnalysisService::class);

        $parsed = $service->parse("```json\n".json_encode([
            'score' => 14,
            'suggestions' => [
                'Acortá el asunto',
                ['area' => 'unknown', 'title' => 'Agregá alt', 'detail' => 'Poné alt en la imagen.'],
                ['title' => '', 'detail' => ''],
            ],
        ])."\n```");

        $this->assertSame(10.0, $parsed['score']);
        $this->assertSame('high', $parsed['risk']);
        $this->assertCount(2, $parsed['suggestions']);
        $this->assertSame('html', $parsed['suggestions'][1]['area']);

        $this->expectException(RuntimeException::class);
        $service->parse('{"summary":"sin puntaje"}');
    }

    public function test_signals_describe_the_content(): void
    {
        $signals = implode("\n", app(MailerSpamAnalysisService::class)->signals(
            'OFERTA IMPERDIBLE!!',
            '',
            '<p>Hola</p><a href="https://bit.ly/x">Ver</a><img src="https://example.com/a.png">',
        ));

        $this->assertStringContainsString('mayúsculas', $signals);
        $this->assertStringContainsString('texto plano', $signals);
        $this->assertStringContainsString('1 enlaces, 1 imágenes (1 sin texto alternativo)', $signals);
        $this->assertStringContainsString('acortados', $signals);
    }
}
