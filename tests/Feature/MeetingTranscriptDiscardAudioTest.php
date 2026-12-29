<?php

namespace Tests\Feature;

use App\Enums\MeetingTranscriptStatus;
use App\Jobs\TranscribeMeetingTranscript;
use App\Models\MeetingTranscript;
use App\Models\Module;
use App\Models\User;
use App\Services\MeetingTranscriptService;
use App\Services\TeamStorageUsageStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Features;
use Tests\TestCase;

class MeetingTranscriptDiscardAudioTest extends TestCase
{
    use RefreshDatabase;

    public function test_colab_backup_upload_discards_the_file_after_transcription_and_keeps_team_storage(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->enableMeetingsModule();
        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        $token = $team->createApiToken('Meetings')['plain'];

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('Accept', 'application/json')
            ->post('/api/team/meetings', [
                'title' => 'Tema 1',
                'language' => 'es',
                'external_ref' => 'colab:segment:12:point',
                'participants' => json_encode([['key' => 'user:1', 'name' => 'Ana']]),
                'discard_audio_after_transcription' => '1',
                'audio' => UploadedFile::fake()->createWithContent('tema.webm', 'webm-audio'),
            ])
            ->assertCreated();

        $meeting = MeetingTranscript::withoutGlobalScope('team')->first();
        $this->assertNotNull($meeting);
        $this->assertTrue($meeting->discard_audio_after_transcription);
        Storage::disk('local')->assertExists($meeting->audio_path);
        $size = $meeting->getFirstMedia('audio')?->size;
        $this->assertNotNull($size);

        Http::fake([
            'api.elevenlabs.io/*' => Http::response([
                'text' => 'Hola',
                'words' => [
                    ['text' => 'Hola', 'type' => 'word', 'speaker_id' => 'speaker_0', 'start' => 0, 'end' => 1],
                ],
            ]),
        ]);
        (new TranscribeMeetingTranscript($meeting->id))->handle(app(MeetingTranscriptService::class));

        $meeting->refresh();
        $this->assertSame(MeetingTranscriptStatus::Ready, $meeting->status);
        Storage::disk('local')->assertMissing($meeting->audio_path);
        $this->assertSame($size, $meeting->getFirstMedia('audio')?->size);
        $this->assertSame($size, TeamStorageUsageStatsService::forTeam($team)['bytes']);
    }

    public function test_regular_meeting_keeps_the_audio_file_after_transcription(): void
    {
        Storage::fake('local');
        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        Storage::disk('local')->put('meetings/'.$team->id.'/reunion.mp3', 'audio');
        $meeting = MeetingTranscript::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'title' => 'Weekly',
            'original_filename' => 'reunion.mp3',
            'audio_path' => 'meetings/'.$team->id.'/reunion.mp3',
            'language' => 'es',
            'status' => MeetingTranscriptStatus::Pending,
        ]);

        Http::fake([
            'api.elevenlabs.io/*' => Http::response([
                'text' => 'Hola',
                'words' => [
                    ['text' => 'Hola', 'type' => 'word', 'speaker_id' => 'speaker_0', 'start' => 0, 'end' => 1],
                ],
            ]),
        ]);
        (new TranscribeMeetingTranscript($meeting->id))->handle(app(MeetingTranscriptService::class));

        Storage::disk('local')->assertExists($meeting->audio_path);
    }

    public function test_failed_transcription_keeps_the_colab_audio_file(): void
    {
        Storage::fake('local');
        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        Storage::disk('local')->put('meetings/'.$team->id.'/tema.webm', 'audio');
        $meeting = MeetingTranscript::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'title' => 'Tema 1',
            'external_ref' => 'colab:segment:12:point',
            'original_filename' => 'tema.webm',
            'audio_path' => 'meetings/'.$team->id.'/tema.webm',
            'discard_audio_after_transcription' => true,
            'language' => 'es',
            'status' => MeetingTranscriptStatus::Pending,
        ]);

        Http::fake([
            'api.elevenlabs.io/*' => Http::response(['detail' => 'unavailable'], 503),
        ]);
        (new TranscribeMeetingTranscript($meeting->id))->handle(app(MeetingTranscriptService::class));

        $this->assertSame(MeetingTranscriptStatus::Failed, $meeting->fresh()->status);
        Storage::disk('local')->assertExists($meeting->audio_path);
    }

    private function userWithTeam(): User
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->enableModule('meetings');
        $user->forceFill(['current_team_id' => $team->id])->save();

        return $user->fresh();
    }

    private function enableMeetingsModule(): void
    {
        Module::query()->updateOrCreate(
            ['key' => 'meetings'],
            [
                'name' => 'Meetings',
                'icon' => 'microphone',
                'description' => 'Test',
                'is_core' => false,
                'status' => 1,
            ],
        );
    }
}
