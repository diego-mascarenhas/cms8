<?php

namespace Tests\Feature\Api;

use App\Enums\MeetingTranscriptStatus;
use App\Jobs\TranscribeMeetingTranscript;
use App\Models\MeetingTranscript;
use App\Models\Module;
use App\Models\User;
use App\Services\MeetingSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TeamMeetingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_token_can_upload_and_read_a_meeting(): void
    {
        Storage::fake('local');
        Queue::fake();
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
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->enableModule('meetings');
        $token = $team->createApiToken('Jitsi')['plain'];

        $store = $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('Accept', 'application/json')
            ->post('/api/team/meetings', [
                'title' => 'Sala 1234',
                'language' => 'es',
                'external_ref' => '1234',
                'audio' => UploadedFile::fake()->create('sala.mp3', 100, 'audio/mpeg'),
            ]);

        $store->assertCreated()
            ->assertJsonPath('data.title', 'Sala 1234')
            ->assertJsonPath('data.external_ref', '1234')
            ->assertJsonPath('data.status', 'pending');

        $id = $store->json('data.id');
        Storage::disk('local')->assertExists(MeetingTranscript::withoutGlobalScope('team')->find($id)->audio_path);
        Queue::assertPushedOn('meetings', TranscribeMeetingTranscript::class);
        $this->assertNotNull(MeetingTranscript::withoutGlobalScope('team')->findOrFail($id)->calendar_event_id);
        $topic = [
            'title' => 'Fundamentación',
            'language' => 'es',
            'external_ref' => 'colab:segment:12:point',
            'participants' => json_encode([['key' => 'user:1', 'name' => 'Ana']]),
            'chat' => json_encode([['author' => 'user:1', 'text' => 'Propongo el viernes']]),
        ];
        $segment = $this->post('/api/team/meetings', $topic + [
            'audio' => UploadedFile::fake()->create('reunion.webm', 100, 'audio/webm'),
        ])->assertCreated()->assertJsonPath('data.turns.0.label', 'Ana (chat)');
        $written = $this->postJson('/api/team/meetings', $topic)->assertCreated()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.transcript', 'Ana (chat): Propongo el viernes');
        Queue::assertPushed(\App\Jobs\SummarizeMeetingTranscript::class, fn ($job): bool => $job->meetingTranscriptId === $written->json('data.id'));
        Queue::assertNotPushed(TranscribeMeetingTranscript::class, fn (TranscribeMeetingTranscript $job): bool => $job->meetingTranscriptId === $written->json('data.id'));
        $this->postJson('/api/team/meetings', ['participants' => []] + $topic)->assertJsonValidationErrors('chat');
        $this->postJson('/api/team/meetings', ['external_ref' => 'normal'] + $topic)->assertJsonValidationErrors(['audio', 'chat']);
        app(\App\Services\MeetingCalendarSync::class)->syncTeam($team->id);
        $this->assertNull(MeetingTranscript::withoutGlobalScope('team')->findOrFail($segment->json('data.id'))->calendar_event_id);
        Queue::assertPushed(TranscribeMeetingTranscript::class, fn (TranscribeMeetingTranscript $job): bool => $job->meetingTranscriptId === $segment->json('data.id'));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/team/meetings/'.$id)
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonMissingPath('data.consumption')
            ->assertJsonMissingPath('data.summary.consumption');

        $this->flushHeaders()
            ->getJson('/api/team/meetings/'.$id)
            ->assertUnauthorized();
    }

    public function test_team_token_can_ask_again_for_the_summary(): void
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
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->enableModule('meetings');
        $token = $team->createApiToken('Jitsi')['plain'];
        $meeting = MeetingTranscript::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'title' => 'iniciativa: Primera semana visible',
            'external_ref' => 'colab:proposal:12',
            'original_filename' => 'reunion.m4a',
            'audio_path' => 'meetings/'.$team->id.'/reunion.m4a',
            'language' => 'es',
            'status' => MeetingTranscriptStatus::Pending,
            'turns' => [
                ['speaker' => 'speaker_0', 'label' => 'Persona 1', 'text' => 'Arrancamos con las pausas activas.'],
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/team/meetings/'.$meeting->id.'/summary')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'La reunión todavía no tiene una transcripción para resumir.');

        $meeting->forceFill(['status' => MeetingTranscriptStatus::Ready])->save();
        $this->mock(MeetingSummaryService::class)
            ->shouldReceive('summarize')
            ->once()
            ->withArgs(function (MeetingTranscript $row, bool $createTasks) use ($meeting): bool
            {
                return $row->id === $meeting->id && $createTasks === false;
            })
            ->andReturnUsing(function (MeetingTranscript $row): array
            {
                $summary = ['minutes' => 'Resumen nuevo de las pausas activas.'];
                $row->forceFill(['summary' => $summary])->save();

                return $summary;
            });

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/team/meetings/'.$meeting->id.'/summary')
            ->assertOk()
            ->assertJsonPath('data.summary.minutes', 'Resumen nuevo de las pausas activas.');
    }

    public function test_team_token_can_link_a_voice_to_a_participant(): void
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
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $team->enableModule('meetings');
        $token = $team->createApiToken('Jitsi')['plain'];
        $meeting = MeetingTranscript::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'title' => 'Pausas',
            'original_filename' => 'reunion.m4a',
            'audio_path' => 'meetings/'.$team->id.'/reunion.m4a',
            'language' => 'es',
            'status' => MeetingTranscriptStatus::Ready,
            'participants' => [
                ['key' => 'user:4', 'name' => 'Paulina Rojas', 'email' => 'paulina@humano.test'],
            ],
            'turns' => [
                ['speaker' => 'speaker_0', 'label' => 'Persona 1', 'text' => 'Arrancamos.'],
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/team/meetings/'.$meeting->id.'/speakers', [
                'speaker' => 'speaker_0',
                'participant' => 'user:4',
            ])
            ->assertOk()
            ->assertJsonPath('data.turns.0.contact_name', 'Paulina Rojas');
    }
}
