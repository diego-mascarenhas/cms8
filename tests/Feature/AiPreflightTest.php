<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use App\Services\AssistantChatService;
use App\Services\Billing\AiWallet;
use App\Services\DocumentAiOcrService;
use App\Services\GrowhitMailerService;
use App\Services\MeetingSpeakerLibrary;
use App\Services\PaidAds\PaidAdVideoGenerationService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Events as AiEvents;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AiPreflightTest extends TestCase
{
    public function test_only_signed_in_sdk_events_check_the_current_team(): void
    {
        $wallet = $this->mock(AiWallet::class);
        $wallet->shouldReceive('assertCanSpend')->with(42)->times(7)->andThrow(new HttpException(402));
        Event::dispatch(AiEvents\PromptingAgent::class);
        $this->actingAs((new User)->forceFill(['current_team_id' => 42]));
        foreach ([
            AiEvents\PromptingAgent::class, AiEvents\StreamingAgent::class, AiEvents\GeneratingAudio::class,
            AiEvents\GeneratingImage::class, AiEvents\GeneratingTranscription::class,
            AiEvents\GeneratingEmbeddings::class, AiEvents\Reranking::class,
        ] as $event)
        {
            $this->assertDenied(fn () => Event::dispatch($event));
        }
    }

    public function test_video_checks_the_full_payload_before_queue_and_render(): void
    {
        Queue::fake();
        $team = (new Team)->forceFill(['id' => 42]);
        $payload = ['voice' => 'test', 'scenes' => [['motion' => true]]];
        $this->mock(AiWallet::class)->shouldReceive('assertVideo')->with(42, $payload)->twice()->andThrow(new HttpException(402));
        $videos = app(PaidAdVideoGenerationService::class);
        $this->assertDenied(fn () => $videos->start($team, $payload));
        $this->assertDenied(fn () => $videos->render(42, (string) Str::uuid(), $payload));
        Queue::assertNothingPushed();
    }

    public function test_guest_services_check_the_explicit_team_before_generation(): void
    {
        Http::fake();
        Storage::fake('local')->put('voice.wav', 'sample');
        config(['ai.providers.eleven.key' => 'test']);
        $user = (new User)->forceFill(['current_team_id' => 42, 'voice_sample_path' => 'voice.wav']);
        $team = (new Team)->forceFill(['id' => 42]);
        $this->mock(AiWallet::class)->shouldReceive('assertCanSpend')->with(42)->times(4)->andThrow(new HttpException(402));
        $this->assertDenied(fn () => app(MeetingSpeakerLibrary::class)->enroll($user));
        $this->assertDenied(fn () => app(DocumentAiOcrService::class)->complete('read', 'text', 42));
        $this->assertDenied(fn () => app(GrowhitMailerService::class)->prepare($team, []));
        $this->assertDenied(fn () => app(AssistantChatService::class)->run('test', 42));
        Http::assertNothingSent();
    }

    private function assertDenied(callable $operation): void
    {
        try
        {
            $operation();
            $this->fail('Expected a prepaid denial.');
        } catch (HttpException $exception)
        {
            $this->assertSame(402, $exception->getStatusCode());
        }
    }
}
