<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\SiteAssistantMessage;
use App\Models\Team;
use App\Services\ChatAssistantReplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicAutomationEmbedTest extends TestCase
{
    use RefreshDatabase;

    public function test_meta_returns_welcome_message(): void
    {
        $team = Team::factory()->create();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'name' => 'Web support',
            'channels' => Automation::normalizeChannels(['api' => true]),
            'settings' => ['welcome_message' => 'Welcome visitor'],
        ]);

        $this->getJson(route('api.embed.automation.meta', $automation->public_token))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'name' => 'Web support',
                'welcome_message' => 'Welcome visitor',
            ]);
    }

    public function test_public_chat_runs_automation(): void
    {
        $team = Team::factory()->create();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'entry_prompt_key' => 'contacts:landing',
            'channels' => Automation::normalizeChannels(['api' => true]),
        ]);

        $this->mock(ChatAssistantReplyService::class, function ($mock) use ($team): void
        {
            $mock->shouldReceive('getReply')
                ->once()
                ->withArgs(function (string $message, array $history, int $teamId, bool $withTools, $userId, $phone, ?string $promptKey) use ($team): bool
                {
                    return $message === 'Need help'
                        && $teamId === $team->id
                        && $withTools === true
                        && $promptKey === 'contacts:landing';
                })
                ->andReturn([
                    'response' => 'Sure',
                    'routed_to' => 'contacts:landing',
                ]);
        });

        $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'Need help',
        ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'reply' => 'Sure',
                'response' => 'Sure',
                'demo' => false,
            ]);
    }

    public function test_public_chat_stores_mobile_origin(): void
    {
        $team = Team::factory()->create();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'entry_prompt_key' => 'contacts:landing',
            'channels' => Automation::normalizeChannels(['api' => true]),
        ]);

        $this->mock(ChatAssistantReplyService::class, function ($mock): void
        {
            $mock->shouldReceive('getReply')
                ->once()
                ->andReturn([
                    'response' => 'Sure',
                    'routed_to' => 'contacts:landing',
                ]);
        });

        $this->withHeader('User-Agent', 'Dart/3.5 (dart:io)')
            ->postJson(route('api.embed.automation.assistant', $automation->public_token), [
                'message' => 'Desde Mobile!',
                'session_key' => 'mobile-ua',
            ])
            ->assertOk();

        $this->assertSame('mobile', \App\Models\SiteAssistantMessage::withoutGlobalScopes()
            ->where('session_key', 'mobile-ua')
            ->where('role', 'visitor')
            ->value('channel'));
    }

    public function test_public_chat_stores_an_uploaded_photo(): void
    {
        Storage::fake('public');

        $team = Team::factory()->create();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'entry_prompt_key' => 'contacts:landing',
            'channels' => Automation::normalizeChannels(['api' => true]),
        ]);

        $this->post(route('api.embed.automation.assistant', $automation->public_token), [
            'session_key' => 'mobile-photo',
            'channel' => 'mobile',
            'image' => UploadedFile::fake()->image('casa.jpg', 80, 80),
        ], [
            'Accept' => 'application/json',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('session_key', 'mobile-photo');

        $message = SiteAssistantMessage::withoutGlobalScopes()
            ->where('session_key', 'mobile-photo')
            ->where('role', 'visitor')
            ->first();

        $this->assertNotNull($message);
        $this->assertSame('[Foto]', $message->body);
        $this->assertSame('mobile', $message->channel);
        $this->assertNotEmpty($message->media);
        $this->assertStringContainsString('/storage/site-assistant/', (string) ($message->media[0]['url'] ?? ''));

        $this->getJson(route('api.embed.automation.messages', $automation->public_token).'?session_key=mobile-photo')
            ->assertOk()
            ->assertJsonPath('messages.0.body', '[Foto]')
            ->assertJsonPath('messages.0.media.0.name', 'casa.jpg');
    }

    public function test_public_chat_404_for_invalid_token(): void
    {
        $this->postJson(route('api.embed.automation.assistant', 'invalidtokeninvalidtokeninvalidtokeninvalidtokeninvalidtoken12'), [
            'message' => 'Hi',
        ])->assertStatus(404);
    }

    public function test_public_chat_403_when_api_disabled(): void
    {
        $team = Team::factory()->create();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'channels' => Automation::normalizeChannels(['whatsapp' => true]),
        ]);

        $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'Hi',
        ])->assertStatus(403);
    }

    public function test_public_chat_continues_from_prior_turns(): void
    {
        $team = Team::factory()->create();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'entry_prompt_key' => 'contacts:landing',
            'channels' => Automation::normalizeChannels(['api' => true]),
            'settings' => ['welcome_message' => 'Hola. ¿En qué te puedo ayudar?'],
        ]);
        $sessionKey = 'sess-continue';

        SiteAssistantMessage::factory()->create([
            'team_id' => $team->id,
            'automation_id' => $automation->id,
            'session_key' => $sessionKey,
            'role' => SiteAssistantMessage::ROLE_VISITOR,
            'body' => 'Hola',
        ]);
        SiteAssistantMessage::factory()->create([
            'team_id' => $team->id,
            'automation_id' => $automation->id,
            'session_key' => $sessionKey,
            'role' => SiteAssistantMessage::ROLE_ASSISTANT,
            'body' => '¿Me decís tu nombre?',
        ]);

        $this->mock(ChatAssistantReplyService::class, function ($mock) use ($team): void
        {
            $mock->shouldReceive('getReply')
                ->once()
                ->withArgs(function (string $message, array $history, int $teamId, bool $withTools, $userId, $phone, ?string $promptKey) use ($team): bool
                {
                    return $message === 'Diego'
                        && $teamId === $team->id
                        && $withTools === true
                        && $promptKey === 'contacts:landing'
                        && $history === [
                            ['direction' => 'outbound', 'body' => 'Hola. ¿En qué te puedo ayudar?'],
                            ['direction' => 'inbound', 'body' => 'Hola'],
                            ['direction' => 'outbound', 'body' => '¿Me decís tu nombre?'],
                        ];
                })
                ->andReturn([
                    'response' => 'Hola Diego, ¿buscás una cita o ver el catálogo?',
                    'routed_to' => 'contacts:landing',
                ]);
        });

        $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'Diego',
            'session_key' => $sessionKey,
        ])
            ->assertOk()
            ->assertJsonPath('reply', 'Hola Diego, ¿buscás una cita o ver el catálogo?');
    }
}
