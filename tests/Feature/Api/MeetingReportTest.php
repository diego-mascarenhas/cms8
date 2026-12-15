<?php

namespace Tests\Feature\Api;

use App\Models\MeetingContribution;
use App\Models\MeetingReport;
use App\Models\User;
use App\Services\TeamStorageUsageStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\AnonymousAgent;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MeetingReportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/growhit-game/meeting-reports';

    private const JOURNAL = [
        'started' => '2026-12-15T08:00:00.000Z',
        'duration' => 20.5,
        'speakers' => [['name' => 'Ana', 'role' => 'Host']],
        'turns' => [
            ['speaker' => 'Ana', 'start' => 0, 'end' => 1],
            ['speaker' => 'Ana', 'start' => 1.5, 'end' => 20, 'text' => 'Review', 'received' => 21],
        ],
        'snapshots' => [[
            'summary' => 'Plan', 'topic' => '', 'received' => 35, 'final' => true,
            'items' => [
                ['kind' => 'task', 'text' => 'Review', 'owner' => 'Ana', 'at' => 1.5],
                ['kind' => 'question', 'text' => 'When?', 'at' => 2],
            ],
        ]],
        'warnings' => ['Partial transcription'],
        'chat' => [['author' => 'Luis', 'text' => 'Hello', 'at' => 2]],
    ];

    private const FLAGS = ['share_media' => true, 'allow_comments' => true];

    protected function migrateDatabases(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        AnonymousAgent::fake();
        $this->withHeader('Accept', 'application/json');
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
        $this->withToken($user->createToken('reports')->plainTextToken);

        return $user;
    }

    private function scope(User $user): array
    {
        return ['team_id' => $user->current_team_id, 'user_id' => $user->id];
    }

    private function payload(User $user): array
    {
        return array_map('strval', $this->scope($user)) + [
            'confirmed' => '1', 'title' => 'Review', 'kind' => 'simulation',
            'journal' => json_encode(self::JOURNAL, JSON_THROW_ON_ERROR),
        ];
    }

    public function test_requires_sanctum_manager_and_active_module_without_switching_teams(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL)->assertUnauthorized();
        $manager = $this->manager(false);
        $this->getJson(self::URL.'?'.http_build_query($this->scope($manager)))->assertForbidden();
        $this->enableTeamModules($manager->currentTeam, ['meetings']);
        auth()->forgetGuards();
        $this->withToken($manager->currentTeam->createApiToken('reports')['plain']);
        $this->post(self::URL, $this->payload($manager))->assertUnauthorized();

        foreach (['employee', 'client'] as $role)
        {
            $member = User::factory()->withPersonalTeam()->create(['current_team_id' => $manager->current_team_id]);
            $member->assignRole('admin');
            $manager->currentTeam->users()->attach($member->id, ['role' => $role]);
            $this->enableTeamModules($member->ownedTeams()->firstOrFail(), ['meetings']);
            auth()->forgetGuards();
            $this->withToken($member->createToken('reports')->plainTextToken);
            $this->post(self::URL, $this->payload($member))->assertForbidden();
            $this->assertSame($manager->current_team_id, $member->fresh()->current_team_id);
        }
    }

    public function test_checks_identity_confirmation_and_report_team_on_all_operations(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        $foreign = MeetingReport::factory()->create();
        $url = self::URL.'/'.$foreign->id;
        $this->getJson(self::URL)->assertJsonValidationErrors(['team_id', 'user_id']);
        $this->getJson(self::URL.'?'.http_build_query(['team_id' => $foreign->team_id] + $scope))->assertConflict();
        $this->getJson($url.'?'.http_build_query($scope))->assertNotFound();
        $this->post(self::URL, ['user_id' => '1e0'] + $this->payload($user))->assertJsonValidationErrors('user_id');
        $this->post(self::URL, ['confirmed' => '0'] + $this->payload($user))->assertJsonValidationErrors('confirmed');
        $this->post(self::URL, ['user_id' => $user->id + 1] + $this->payload($user))->assertConflict();
        foreach (['share' => self::FLAGS, 'revoke' => [], 'contributions' => ['channel' => 'chat', 'text' => 'Message']] as $path => $data)
        {
            $this->postJson($url.'/'.$path, $scope + $data)->assertJsonValidationErrors('confirmed');
            $this->postJson($url.'/'.$path, ['confirmed' => 1, 'user_id' => true] + $scope + $data)->assertJsonValidationErrors('user_id');
            $this->postJson($url.'/'.$path, ['confirmed' => 1] + $scope + $data)->assertNotFound();
        }
        $this->assertNull($foreign->fresh()->public_token);
        $this->assertDatabaseCount('meeting_contributions', 0);
    }

    public function test_stores_private_media_and_exact_journal_without_ai_or_credits(): void
    {
        $user = $this->manager();
        $response = $this->post(self::URL, $this->payload($user) + [
            'audio' => UploadedFile::fake()->create('recording.bin', 65536, 'audio/x-wav'),
            'video' => UploadedFile::fake()->create('video.bin', 65536, 'video/mp4'),
            'public_token' => 'ignored', 'password_hash' => 'ignored',
        ] + self::FLAGS)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $report = MeetingReport::query()->sole();
        $response->assertExactJson(['data' => [
            'id' => $report->id, 'title' => 'Review', 'kind' => 'simulation',
            'journal' => self::JOURNAL, 'contributions' => [], 'contributions_count' => 0,
            'started' => self::JOURNAL['started'], 'duration' => 20.5, 'public_url' => null,
            'share_media' => false, 'allow_comments' => false, 'expires_at' => null, 'has_password' => false,
            'has_audio' => true, 'has_video' => true,
        ]]);
        $this->assertNull($report->public_token);
        $this->assertNull($report->password_hash);
        $this->assertSame($report->getFirstMedia('audio')->getPathRelativeToRoot(), $report->audio_path);
        $this->assertSame($report->getFirstMedia('video')->getPathRelativeToRoot(), $report->video_path);
        $this->assertSame(2 * 65536 * 1024, TeamStorageUsageStatsService::bytesForTeam($user->current_team_id));
        $this->assertStringEndsWith('.wav', $report->audio_path);
        $this->assertStringEndsWith('.mp4', $report->video_path);
        Storage::disk('local')->assertExists([$report->audio_path, $report->video_path]);
        $this->assertSame('private', Storage::disk('local')->getVisibility($report->audio_path));
        $this->getJson(self::URL.'/'.$report->id.'?'.http_build_query($this->scope($user)))
            ->assertOk()->assertExactJson($response->json())->assertHeader('Cache-Control', 'no-store, private');
        $link = $this->postJson(self::URL.'/'.$report->id.'/share', $this->scope($user) + self::FLAGS + ['confirmed' => 1])
            ->assertOk()->json('data.public_url');
        $this->get($link.'/media/audio')->assertOk()->assertHeader('Content-Type', 'audio/wav');
        $this->get($link.'/media/video')->assertOk()->assertHeader('Content-Type', 'video/mp4');
        AnonymousAgent::assertNeverPrompted();
        Http::assertNothingSent();
        foreach (['meeting_transcripts', 'token_usage_logs', 'token_wallet_entries', 'voice_recognition_usage_logs'] as $table)
        {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_public_discussion_and_external_updates_survive_revocation_without_changing_the_original(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user) + ['confirmed' => 1];
        $id = $this->post(self::URL, $this->payload($user))->assertOk()->json('data.id');
        $url = self::URL.'/'.$id;
        $link = $this->postJson($url.'/share', $scope + [
            'share_media' => false, 'allow_comments' => true, 'password' => null, 'expires_at' => null,
        ])->assertOk()->json('data.public_url');

        $this->flushHeaders();
        auth()->forgetGuards();
        $this->get($link)->assertOk()->assertSeeText('Hello');
        $this->post($link.'/mensajes', ['author' => 'Ana', 'text' => 'Envío el borrador.'])->assertRedirect();

        $this->withToken($user->createToken('review')->plainTextToken);
        $this->postJson($url.'/contributions', $scope + [
            'channel' => 'whatsapp', 'author' => 'Luis', 'text' => 'Borrador recibido.',
        ])->assertOk()->assertJsonPath('data.contributions.0.channel', 'public_chat')
            ->assertJsonPath('data.contributions.1.channel', 'whatsapp');
        $this->get($link.'/imprimir')->assertOk()
            ->assertSeeTextInOrder(['Hello', 'Envío el borrador.', 'WhatsApp', 'Borrador recibido.']);
        $this->postJson($url.'/revoke', $scope)->assertOk()->assertJsonPath('data.public_url', null);
        $this->get($link)->assertNotFound();
        $this->getJson($url.'?'.http_build_query($this->scope($user)))->assertOk()
            ->assertJsonPath('data.journal', self::JOURNAL)->assertJsonPath('data.contributions_count', 2);
        AnonymousAgent::assertNeverPrompted();
        Http::assertNothingSent();
    }

    public function test_accepts_chat_only_live_reports_and_webm_recordings(): void
    {
        $user = $this->manager();
        $journal = ['speakers' => [], 'turns' => [], 'snapshots' => [], 'duration' => 86400] + self::JOURNAL;
        $live = ['kind' => 'live', 'journal' => json_encode($journal)] + $this->payload($user);
        $this->post(self::URL, $live + ['audio' => UploadedFile::fake()->create('audio.wav', 32, 'audio/wav')])
            ->assertJsonValidationErrors('audio');
        $id = $this->post(self::URL, $live)
            ->assertOk()->assertJsonPath('data.journal', $journal)->assertJsonPath('data.has_audio', false)
            ->assertJsonPath('data.has_video', false)->json('data.id');
        $link = $this->postJson(self::URL.'/'.$id.'/share', $this->scope($user) + [
            'confirmed' => 1, 'allow_comments' => false, 'share_media' => false,
        ])->assertOk()->json('data.public_url');
        foreach ([$link, $link.'/imprimir'] as $view)
        {
            $this->get($view)->assertOk()->assertSeeText('Acta del chat público')
                ->assertSeeText('Mensajes: 1')->assertSeeText('Hello')->assertDontSeeText('Sin voz detectada');
        }
        $this->post(self::URL, $this->payload($user) + [
            'audio' => UploadedFile::fake()->create('audio.wav', 32, 'audio/webm'),
            'video' => UploadedFile::fake()->create('video.mp4', 32, 'video/webm'),
        ])->assertOk();
        $report = MeetingReport::query()->latest('id')->firstOrFail();
        $this->assertStringEndsWith('.webm', $report->audio_path);
        $this->assertStringEndsWith('.webm', $report->video_path);
    }

    public function test_validates_journal_shape_and_limits_upload_rate_independently(): void
    {
        $user = $this->manager();
        $this->actingAs($user, 'sanctum');
        $missing = self::JOURNAL;
        unset($missing['chat']);
        $this->post(self::URL, ['journal' => json_encode($missing)] + $this->payload($user))->assertJsonValidationErrors('journal');
        foreach ([
            ['chat' => (object) []], ['stats' => [], 'wer' => null], ['duration' => 86401],
            ['turns' => [['speaker' => 'Ana', 'start' => 2, 'end' => 1]]],
            ['snapshots' => [['items' => [['kind' => 'unknown', 'text' => 'Invalid', 'at' => 1]]] + self::JOURNAL['snapshots'][0]]],
            ['started' => 'yesterday'], ['warnings' => [false]],
        ] as $changes)
        {
            $this->post(self::URL, ['journal' => json_encode($changes + self::JOURNAL)] + $this->payload($user))->assertJsonValidationErrors('journal');
        }
        $this->post(self::URL, $this->payload($user))->assertTooManyRequests();
        $this->getJson(self::URL.'?'.http_build_query($this->scope($user)))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_rejects_invalid_uploads_and_removes_media_after_failed_save(): void
    {
        $user = $this->manager();
        $this->post(self::URL, $this->payload($user) + [
            'audio' => UploadedFile::fake()->create('audio.wav', 50, 'text/plain'),
            'video' => UploadedFile::fake()->create('video.webm', 65537, 'video/webm'),
        ])->assertJsonValidationErrors(['audio', 'video']);
        $this->post(self::URL, ['journal' => str_repeat('x', 1048577)] + $this->payload($user))->assertJsonValidationErrors('journal');
        MeetingReport::updating(static function (): void
        {
            throw new RuntimeException('Private error');
        });
        $this->post(self::URL, $this->payload($user) + [
            'audio' => UploadedFile::fake()->create('audio.wav', 50, 'audio/wav'),
            'video' => UploadedFile::fake()->create('video.webm', 15, 'video/webm'),
        ])->assertStatus(500)->assertDontSee('Private error');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('media', 0);
        $this->assertDatabaseCount('meeting_reports', 0);
    }

    public function test_paginates_team_only_and_excludes_journal_and_private_attributes(): void
    {
        $user = $this->manager();
        $reports = MeetingReport::factory()->count(16)->create($this->scope($user));
        MeetingContribution::factory()->for($reports->last())->create();
        MeetingReport::factory()->create();
        $url = self::URL.'?'.http_build_query($this->scope($user));
        $this->getJson($url)->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('current_page', 1)
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.id', $reports->last()->id)->assertJsonPath('data.0.contributions_count', 1)
            ->assertJsonPath('data.0.started', $reports->last()->journal['started'])->assertJsonPath('data.0.duration', 30)
            ->assertJsonMissingPath('data.0.journal')->assertJsonMissingPath('data.0.contributions')
            ->assertJsonMissingPath('data.0.public_token')->assertJsonMissingPath('data.0.user_id');
        $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('current_page', 2)->assertJsonPath('data.0.id', $reports->first()->id);
    }

    public function test_sharing_hashes_password_rotates_token_and_revokes_all_options(): void
    {
        $this->freezeSecond();
        $user = $this->manager();
        $report = MeetingReport::factory()->create($this->scope($user));
        $url = self::URL.'/'.$report->id;
        $scope = $this->scope($user) + ['confirmed' => 1];
        $this->postJson($url.'/share', $scope + ['password' => 'short', 'expires_at' => now()->subDay()->toISOString()])
            ->assertJsonValidationErrors(['password', 'expires_at', 'share_media', 'allow_comments']);
        $this->assertNull($report->fresh()->public_token);
        $expiry = now()->addDay();
        $share = $this->postJson($url.'/share', $scope + self::FLAGS + [
            'password' => 'test-password', 'expires_at' => $expiry->copy()->setTimezone('Asia/Tokyo')->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.has_password', true)->assertJsonPath('data.share_media', true)
            ->assertJsonPath('data.allow_comments', true)->assertJsonPath('data.expires_at', $expiry->toISOString())
            ->assertJsonMissingPath('data.password_hash')->assertJsonMissingPath('data.public_token')
            ->assertDontSee('test-password')->assertHeader('Cache-Control', 'no-store, private');
        $report->refresh();
        $this->assertTrue(Hash::check('test-password', $report->password_hash));
        $token = $report->public_token;
        $share->assertJsonPath('data.public_url', route('meeting-report.public', ['token' => $token]));
        $this->postJson($url.'/share', $scope + self::FLAGS)->assertOk()
            ->assertJsonPath('data.has_password', false)->assertJsonPath('data.expires_at', null);
        $this->assertNotSame($token, $report->fresh()->public_token);
        $this->postJson($url.'/revoke', $scope)->assertOk()->assertJsonPath('data.public_url', null)
            ->assertJsonPath('data.share_media', false)->assertJsonPath('data.allow_comments', false)
            ->assertJsonPath('data.journal', $report->journal)->assertJsonPath('data.contributions', []);
        $this->assertNull($report->fresh()->public_token);
    }

    public function test_records_external_and_authenticated_chat_in_chronological_order(): void
    {
        $this->freezeSecond();
        $user = $this->manager();
        $report = MeetingReport::factory()->create($this->scope($user));
        $url = self::URL.'/'.$report->id.'/contributions';
        $scope = $this->scope($user) + ['confirmed' => 1];
        $this->postJson($url, $scope + ['channel' => 'public_chat', 'text' => str_repeat('a', 2001), 'occurred_at' => 'now'])
            ->assertJsonValidationErrors(['channel', 'text', 'occurred_at']);
        $this->postJson($url, $scope + ['channel' => 'chat', 'author' => 'Fake', 'text' => 'Now', 'occurred_at' => now()->subWeek()->toISOString()])
            ->assertOk()->assertJsonPath('data.contributions.0.author', $user->name)
            ->assertJsonPath('data.contributions.0.occurred_at', now()->toISOString());
        $earlier = now()->subDay();
        $this->postJson($url, $scope + ['channel' => 'email', 'author' => 'Ana', 'text' => 'Earlier', 'occurred_at' => $earlier->toISOString()])
            ->assertOk()->assertJsonPath('data.contributions_count', 2)->assertJsonPath('data.contributions.0.author', 'Ana')
            ->assertJsonPath('data.contributions.0.channel', 'email')->assertJsonPath('data.contributions.0.occurred_at', $earlier->toISOString())
            ->assertJsonPath('data.contributions.1.text', 'Now')->assertJsonMissingPath('data.contributions.0.user_id')
            ->assertJsonMissingPath('data.contributions.0.team_id');

        $this->assertDatabaseHas('meeting_contributions', $this->scope($user) + ['meeting_report_id' => $report->id, 'channel' => 'email']);
    }
}
