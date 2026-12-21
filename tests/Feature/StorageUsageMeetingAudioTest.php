<?php

namespace Tests\Feature;

use App\Enums\MeetingTranscriptStatus;
use App\Models\MeetingTranscript;
use App\Models\Module;
use App\Models\TeamBillingRate;
use App\Models\User;
use App\Services\TeamStorageUsageStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Features;
use Tests\TestCase;

class StorageUsageMeetingAudioTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploaded_meeting_audio_counts_toward_team_storage(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->enableMeetingsModule();
        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        $token = $team->createApiToken('Meetings')['plain'];
        TeamBillingRate::setAmount((int) $team->id, \App\Enums\TeamBillingProduct::StorageMegabyte, 0.05);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('Accept', 'application/json')
            ->post('/api/team/meetings', [
                'title' => 'Tema 1',
                'language' => 'es',
                'audio' => UploadedFile::fake()->create('tema.webm', 2048, 'audio/webm'),
            ])
            ->assertCreated();

        $meeting = MeetingTranscript::withoutGlobalScope('team')->first();
        $this->assertNotNull($meeting);
        $meeting->media()->delete();
        $meeting->unsetRelation('media');
        Storage::disk('local')->put($meeting->audio_path, str_repeat('a', 2048 * 1024));
        $meeting->registerAudioMedia();
        $media = $meeting->getFirstMedia('audio');
        $this->assertNotNull($media);
        $this->assertSame(Storage::disk('local')->size($meeting->audio_path), $media->size);

        $stats = TeamStorageUsageStatsService::forTeam($team);
        $this->assertSame($media->size, $stats['bytes']);
        $this->assertSame(10, $stats['our_amount_cents']);
        $this->assertSame(0.05, $stats['our_rate']);

        $sources = TeamStorageUsageStatsService::sourceLines($team);
        $this->assertSame('Audios de transcripción', $sources[0]['label'] ?? null);
        $this->assertSame($media->size, $sources[0]['bytes'] ?? null);
    }

    public function test_chat_only_meeting_does_not_add_storage(): void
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
                'title' => 'Solo chat',
                'language' => 'es',
                'external_ref' => 'colab:segment:1:point',
                'participants' => json_encode([['key' => 'user:1', 'name' => 'Ana']]),
                'chat' => json_encode([['author' => 'user:1', 'text' => 'Hola']]),
            ])
            ->assertCreated();

        $this->assertSame(0, TeamStorageUsageStatsService::forTeam($team)['bytes']);
    }

    public function test_deleting_a_meeting_removes_its_audio_from_storage(): void
    {
        Storage::fake('local');
        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        Storage::disk('local')->put('meetings/'.$team->id.'/reunion.webm', str_repeat('a', 1024));

        $meeting = MeetingTranscript::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'title' => 'Reunión',
            'original_filename' => 'reunion.webm',
            'audio_path' => 'meetings/'.$team->id.'/reunion.webm',
            'status' => MeetingTranscriptStatus::Ready,
        ]);

        $this->assertSame(1024, TeamStorageUsageStatsService::forTeam($team)['bytes']);

        $meeting->delete();

        $this->assertSame(0, TeamStorageUsageStatsService::forTeam($team)['bytes']);
    }

    public function test_backfill_registers_audio_stored_before_media_rows(): void
    {
        Storage::fake('local');
        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        Storage::disk('local')->put('meetings/'.$team->id.'/viejo.webm', str_repeat('b', 512));

        $meeting = MeetingTranscript::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'title' => 'Anterior',
            'original_filename' => 'viejo.webm',
            'audio_path' => 'meetings/'.$team->id.'/viejo.webm',
            'status' => MeetingTranscriptStatus::Ready,
        ]);
        $meeting->media()->delete();
        $this->assertSame(0, TeamStorageUsageStatsService::forTeam($team)['bytes']);

        $this->artisan('meetings:register-audio-media', ['--team' => $team->id])
            ->assertSuccessful();

        $this->assertSame(512, TeamStorageUsageStatsService::forTeam($team)['bytes']);
        $this->assertNotNull($meeting->fresh()->getFirstMedia('audio'));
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
