<?php

namespace Tests\Feature\Api;

use App\Enums\PaidAdUsageKind;
use App\Jobs\GeneratePaidAdVideoJob;
use App\Models\Module;
use App\Models\PaidAdUsageLog;
use App\Models\User;
use App\Services\PaidAds\GrokImagineVideoService;
use App\Services\PaidAds\PaidAdCreativeAssetService;
use App\Services\PaidAds\PaidAdVideoComposer;
use App\Services\PaidAds\PaidAdVideoGenerationService;
use App\Services\PaidAds\PaidAdVideoScriptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Ai\Audio;
use Laravel\Ai\Image;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaidAdVideoApiTest extends TestCase
{
    use RefreshDatabase;

    private const TINY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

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

        Module::query()->firstOrCreate(
            ['key' => 'paid_ads'],
            [
                'name' => 'Paid Ads',
                'icon' => 'target-arrow',
                'description' => 'Paid advertising campaigns',
                'is_core' => false,
                'status' => 1,
            ],
        );
        $team->enableModule('paid_ads');

        return [$user, $team->fresh(), $user->createToken('idoneo-ads-video')->plainTextToken];
    }

    /**
     * @return array{headline: string, body: string, voice: string, scenes: array<int, array{caption: string, spoken: string, visual: string}>}
     */
    private function payload(): array
    {
        return [
            'headline' => 'Seguí cada venta',
            'body' => 'Dejá de anotar seguimientos en un papel. Pedí una demo.',
            'voice' => 'female',
            'scenes' => [
                [
                    'caption' => '¿Cuánto ganaste?',
                    'spoken' => 'Si vendiste tres autos esta semana, ¿cuánto te quedó de verdad?',
                    'visual' => 'A salesperson in a bright dealership looking at a phone.',
                ],
                [
                    'caption' => 'Echó tres horas',
                    'spoken' => 'El seguimiento a mano se come la tarde y se pierde el cliente.',
                    'visual' => 'A cluttered desk with a notebook and a set of car keys.',
                ],
                [
                    'caption' => 'Lo vendiste',
                    'spoken' => 'Con el tablero al día, el próximo llamado sale solo. Pedí la demo.',
                    'visual' => 'A clean laptop dashboard in a bright car showroom.',
                ],
            ],
        ];
    }

    public function test_suggests_a_three_scene_script(): void
    {
        config(['ai.providers.xai.key' => 'test-key']);
        [, , $token] = $this->adminWithToken();

        $this->mock(PaidAdVideoScriptService::class, function ($mock)
        {
            $mock->shouldReceive('suggest')
                ->once()
                ->andReturn([
                    'headline' => 'Seguí cada venta',
                    'body' => 'Pedí una demo.',
                    'scenes' => $this->payload()['scenes'],
                ]);
        });

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/paid-ads/suggest-video', [
                'goal' => 'Quiero un reel para concesionarios que pierden ventas por hacer el seguimiento a mano.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.motion_available', true)
            ->assertJsonPath('data.scenes.0.caption', '¿Cuánto ganaste?')
            ->assertJsonCount(3, 'data.scenes');
    }

    public function test_goal_is_required(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/paid-ads/suggest-video', [
                'goal' => 'corto',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['goal']);
    }

    public function test_guest_cannot_generate_a_video(): void
    {
        $this->postJson('/api/paid-ads/generate-video', $this->payload())
            ->assertUnauthorized();
    }

    public function test_generate_queues_a_story_reel(): void
    {
        [, $team, $token] = $this->adminWithToken();
        Bus::fake();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/paid-ads/generate-video', $this->payload())
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'queued');

        Bus::assertDispatchedAfterResponse(GeneratePaidAdVideoJob::class, function (GeneratePaidAdVideoJob $job) use ($team)
        {
            return $job->teamId === $team->id
                && $job->payload['scenes'][0]['caption'] === '¿Cuánto ganaste?';
        });
    }

    public function test_motion_requires_a_configured_provider_and_an_explicit_boolean(): void
    {
        [, , $token] = $this->adminWithToken();
        config(['ai.providers.xai.key' => null]);
        Bus::fake();
        $payload = $this->payload();
        $payload['scenes'][0]['motion'] = true;
        $this->withToken($token)->postJson('/api/paid-ads/generate-video', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('scenes.0.motion');
        Bus::assertNothingDispatched();
        $payload['scenes'][0]['motion'] = false;
        $this->postJson('/api/paid-ads/generate-video', $payload)->assertOk();
        Bus::assertDispatchedAfterResponse(GeneratePaidAdVideoJob::class, fn ($job): bool => $job->timeout === 360);

        config(['ai.providers.xai.key' => 'test-key', 'queue.default' => 'redis']);
        $payload['scenes'][0]['motion'] = 'yes';
        $this->postJson('/api/paid-ads/generate-video', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('scenes.0.motion');
        $payload['scenes'][0]['motion'] = true;
        $this->postJson('/api/paid-ads/generate-video', $payload)->assertOk();
        Bus::assertDispatched(GeneratePaidAdVideoJob::class, fn ($job): bool => $job->connection === 'redis-meetings'
            && $job->queue === 'meetings' && $job->payload['scenes'][0]['motion'] === true
            && $job->timeout === 900 && $job->timeout < config('queue.connections.redis-meetings.retry_after'));
    }

    public function test_voice_id_must_look_like_an_elevenlabs_id(): void
    {
        [, , $token] = $this->adminWithToken();

        $payload = $this->payload();
        $payload['voice_id'] = 'no es un id';

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/paid-ads/generate-video', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['voice_id']);
    }

    public function test_missing_video_returns_not_found(): void
    {
        [, , $token] = $this->adminWithToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/paid-ads/videos/'.Str::uuid())
            ->assertNotFound();
    }

    public function test_parse_keeps_three_scenes_and_strips_the_caption_period(): void
    {
        $parsed = app(PaidAdVideoScriptService::class)->parse(<<<'JSON'
```json
{"headline":"Seguí cada venta.","body":"Pedí una demo.","scenes":[
  {"caption":"¿Cuánto ganaste?.","spoken":"Si vendiste tres autos esta semana, ¿cuánto te quedó de verdad?","visual":"A salesperson in a bright dealership looking at a phone."},
  {"caption":"Echó tres horas","spoken":"El seguimiento a mano se come la tarde y se pierde el cliente.","visual":"A cluttered desk with a notebook and a set of car keys."},
  {"caption":"Lo vendiste","spoken":"Con el tablero al día, el próximo llamado sale solo. Pedí la demo.","visual":"A clean laptop dashboard in a bright car showroom."},
  {"caption":"Sobra","spoken":"Esta escena no entra en el reel de quince segundos.","visual":"An extra scene that should be discarded from the script."}
]}
```
JSON);

        $this->assertSame('¿Cuánto ganaste?', $parsed['scenes'][0]['caption']);
        $this->assertCount(3, $parsed['scenes']);
        $this->assertSame('Seguí cada venta.', $parsed['headline']);
    }

    public function test_parse_rejects_a_short_script(): void
    {
        $this->expectException(\RuntimeException::class);

        app(PaidAdVideoScriptService::class)->parse(json_encode([
            'headline' => 'Hola',
            'body' => 'Un texto.',
            'scenes' => [
                [
                    'caption' => 'Solo',
                    'spoken' => 'Una sola frase no alcanza para el reel.',
                    'visual' => 'A single unfinished scene in a showroom.',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    public function test_render_stores_a_story_video_from_stills_and_voice(): void
    {
        [, $team] = $this->adminWithToken();
        config(['ai.providers.xai.key' => 'test-key']);
        Http::fake();
        Storage::fake('public');
        Image::fake([self::TINY_PNG, self::TINY_PNG, self::TINY_PNG]);
        Audio::fake();

        $videoId = (string) Str::uuid();
        $this->mock(PaidAdVideoComposer::class, function ($mock)
        {
            $mock->shouldReceive('compose')->once()->withArgs(function (array $scenes, string $output): bool
            {
                if (count($scenes) !== 3)
                {
                    return false;
                }

                foreach ($scenes as $scene)
                {
                    if (! is_file($scene['image']) || ! is_file($scene['audio']) || $scene['caption'] === '')
                    {
                        return false;
                    }
                }

                return file_put_contents($output, 'fake-mp4') !== false;
            });
        });

        app(PaidAdVideoGenerationService::class)->render($team->id, $videoId, $this->payload());
        Http::assertNothingSent();

        $status = app(PaidAdVideoGenerationService::class)->status($team->id, $videoId);
        $this->assertSame('ready', $status['status']);
        $this->assertSame('story', $status['asset']['format']);
        $this->assertSame('video', $status['asset']['media']);
        $this->assertSame(1080, $status['asset']['width']);
        $this->assertSame(1920, $status['asset']['height']);
        Storage::disk('public')->assertExists($status['asset']['path']);
        $this->assertDirectoryDoesNotExist(sys_get_temp_dir().'/paid-ad-video-'.$videoId);

        $characters = 0;
        foreach ($this->payload()['scenes'] as $scene)
        {
            $characters += mb_strlen($scene['spoken'], 'UTF-8');
        }

        $this->assertSame($characters, (int) PaidAdUsageLog::query()->where('team_id', $team->id)->where('kind', PaidAdUsageKind::Voice)->sum('quantity'));
        $this->assertSame(1, (int) PaidAdUsageLog::query()->where('team_id', $team->id)->where('kind', PaidAdUsageKind::Video)->sum('quantity'));
    }

    public function test_render_animates_only_the_selected_still_and_keeps_the_voice(): void
    {
        [, $team] = $this->adminWithToken();
        config(['ai.providers.xai.key' => 'test-key']);
        Storage::fake('public');
        Image::fake([self::TINY_PNG, self::TINY_PNG, self::TINY_PNG]);
        Audio::fake();
        Sleep::fake(syncWithCarbon: true);
        $clip = "\x00\x00\x00\x18ftypisom";
        $url = 'https://vidgen.x.ai/example/video.mp4';
        Http::preventStrayRequests();
        Http::fake([
            'https://api.x.ai/v1/videos/generations' => Http::response(['request_id' => 'shot-2']),
            'https://api.x.ai/v1/videos/shot-2' => Http::sequence()
                ->push(['status' => 'pending'])
                ->push(['status' => 'done', 'video' => ['url' => $url, 'respect_moderation' => true]]),
            $url => Http::response($clip),
        ]);
        $this->mock(PaidAdVideoComposer::class)->shouldReceive('compose')->once()
            ->withArgs(function (array $scenes, string $output) use ($clip): bool
            {
                $this->assertArrayNotHasKey('video', $scenes[0]);
                $this->assertSame($clip, file_get_contents($scenes[1]['video']));
                $this->assertFileExists($scenes[1]['audio']);
                $this->assertArrayNotHasKey('video', $scenes[2]);

                return file_put_contents($output, 'fake-mp4') !== false;
            });
        $payload = $this->payload();
        $payload['scenes'][1]['motion'] = true;
        $videoId = (string) Str::uuid();
        $videos = app(PaidAdVideoGenerationService::class);
        $videos->render($team->id, $videoId, $payload);
        $this->assertSame('ready', $videos->status($team->id, $videoId)['status']);
        $this->assertDirectoryDoesNotExist(sys_get_temp_dir().'/paid-ad-video-'.$videoId);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-key')
            && $request['model'] === 'grok-imagine-video-1.5'
            && $request['image']['url'] === 'data:image/png;base64,'.self::TINY_PNG
            && str_contains($request['prompt'], $payload['scenes'][1]['visual']));
        Http::assertSent(fn (Request $request): bool => $request->url() === $url && ! $request->hasHeader('Authorization'));
    }

    public function test_rejected_motion_does_not_publish_a_partial_reel_or_retry_the_charge(): void
    {
        [, $team] = $this->adminWithToken();
        config(['ai.providers.xai.key' => 'test-key']);
        Storage::fake('public');
        Image::fake([self::TINY_PNG, self::TINY_PNG, self::TINY_PNG]);
        Audio::fake();
        Http::fake([
            'https://api.x.ai/v1/videos/generations' => Http::response(['request_id' => 'shot-1']),
            'https://api.x.ai/v1/videos/shot-1' => Http::response([
                'status' => 'done',
                'video' => ['url' => 'https://vidgen.x.ai/example/video.mp4', 'respect_moderation' => false],
            ]),
        ]);
        $this->mock(PaidAdVideoComposer::class)->shouldNotReceive('compose');
        $payload = $this->payload();
        $payload['scenes'][0]['motion'] = true;
        $videoId = (string) Str::uuid();
        $videos = app(PaidAdVideoGenerationService::class);
        try
        {
            $videos->render($team->id, $videoId, $payload);
            $this->fail('Rejected clips cannot be used.');
        } catch (\RuntimeException $exception)
        {
            $this->assertStringContainsString('approved video', $exception->getMessage());
        }
        Http::assertSentCount(2);
        $status = $videos->status($team->id, $videoId);
        $this->assertSame('failed', $status['status']);
        $this->assertStringContainsString('escena 1', $status['message']);
        $this->assertNull($status['asset']);
        $this->assertDirectoryDoesNotExist(sys_get_temp_dir().'/paid-ad-video-'.$videoId);
    }

    public function test_pending_motion_stops_at_the_shared_deadline(): void
    {
        config(['ai.providers.xai.key' => 'test-key']);
        Sleep::fake(syncWithCarbon: true);
        Http::fake(['https://api.x.ai/v1/videos/slow' => Http::response(['status' => 'pending'])]);
        $this->expectExceptionMessage('Grok Imagine timed out.');
        app(GrokImagineVideoService::class)->downloadWhenReady('slow', 'unused.mp4', now()->getTimestamp() + 10);
    }

    public function test_render_bills_voice_when_the_reel_fails(): void
    {
        [, $team] = $this->adminWithToken();
        Storage::fake('public');
        Image::fake([self::TINY_PNG, self::TINY_PNG, self::TINY_PNG]);
        Audio::fake();

        $this->mock(PaidAdVideoComposer::class, function ($mock)
        {
            $mock->shouldReceive('compose')->once()->andThrow(new \RuntimeException('ffmpeg failed'));
        });

        try
        {
            app(PaidAdVideoGenerationService::class)->render($team->id, (string) Str::uuid(), $this->payload());
            $this->fail('The render should fail when the reel cannot be composed.');
        } catch (\RuntimeException)
        {
            $characters = 0;
            foreach ($this->payload()['scenes'] as $scene)
            {
                $characters += mb_strlen($scene['spoken'], 'UTF-8');
            }

            $this->assertSame($characters, (int) PaidAdUsageLog::query()->where('team_id', $team->id)->where('kind', PaidAdUsageKind::Voice)->sum('quantity'));
            $this->assertSame(0, (int) PaidAdUsageLog::query()->where('team_id', $team->id)->where('kind', PaidAdUsageKind::Video)->count());
        }
    }

    public function test_story_mp4_is_reported_as_video(): void
    {
        $formatted = app(PaidAdCreativeAssetService::class)->formatCreative([
            'assets' => [[
                'format' => 'story',
                'path' => 'paid-ads/1/reel.mp4',
                'width' => 1080,
                'height' => 1920,
            ]],
        ]);

        $this->assertSame('video', $formatted['assets'][0]['media']);
    }
}
