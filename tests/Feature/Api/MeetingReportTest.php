<?php

namespace Tests\Feature\Api;

use App\Models\CalendarEvent;
use App\Models\MeetingContribution;
use App\Models\MeetingReport;
use App\Models\MeetingVote;
use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\OpenRouterModelCatalog;
use App\Services\TeamStorageUsageStatsService;
use App\Support\MeetRoomLink;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Idoneo\Meetings\RecordingApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Prompts\AgentPrompt;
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

    private int $reserve = 0;

    private bool $offline = false;

    protected function migrateDatabases(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.meeting_recordings.endpoint' => null, 'filesystems.disks.meeting_recordings.api_key' => null]);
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
        foreach (['share' => self::FLAGS, 'revoke' => [], 'contributions' => ['channel' => 'chat', 'text' => 'Message'], 'synthesize' => []] as $path => $data)
        {
            $this->postJson($url.'/'.$path, $scope + $data)->assertJsonValidationErrors('confirmed');
            $this->postJson($url.'/'.$path, ['confirmed' => 1, 'user_id' => true] + $scope + $data)->assertJsonValidationErrors('user_id');
            $this->postJson($url.'/'.$path, ['confirmed' => 1] + $scope + $data)->assertNotFound();
        }
        $this->assertNull($foreign->fresh()->public_token);
        $this->assertDatabaseCount('meeting_contributions', 0);
    }

    private function connectRecordingApi(): void
    {
        require_once base_path('deploy/bifrost/recordings.php');
        $this->assertSame('private', config('filesystems.disks.meeting_recordings.visibility'));
        $root = realpath(Storage::fake('recording-server')->path(''));
        $key = bin2hex(random_bytes(32));
        config([
            'filesystems.disks.meeting_recordings.endpoint' => 'https://storage.test/v1/recordings',
            'filesystems.disks.meeting_recordings.api_key' => $key,
        ]);
        Storage::forgetDisk('meeting_recordings');
        Http::fake(['https://storage.test/v1/recordings*' => function (Request $request, array $options) use ($key, $root): PromiseInterface
        {
            $this->assertFalse($options['allow_redirects']);
            $this->assertStringNotContainsString($key, $request->url());
            if ($this->offline)
            {
                return Http::response([], 503);
            }
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            [$status, $headers, $body] = (new RecordingApi($root, $key, $this->reserve))->handle(
                $request->method(),
                $request->header('Authorization')[0] ?? '',
                $query,
                $request->body(),
                $request->header('Range')[0] ?? '',
            );
            if ($body instanceof Closure)
            {
                $this->assertTrue($options['stream']);
                $output = fopen('php://temp', 'w+b');
                $body($output);
                rewind($output);
                $body = $output;
            }

            return Http::response($body, $status, $headers);
        }]);
    }

    public function test_storage_api_requires_its_own_key_and_only_accepts_recording_paths_and_bounded_blocks(): void
    {
        $this->connectRecordingApi();
        $root = realpath(Storage::disk('recording-server')->path(''));
        $key = bin2hex(random_bytes(32));
        $api = new RecordingApi($root, $key);
        $authorization = 'Bearer '.$key;
        $query = ['path' => '123/'.str_repeat('a', 40).'.webm', 'offset' => '0'];
        foreach (['GET', 'PUT', 'DELETE'] as $method)
        {
            $this->assertSame(401, $api->handle($method, '', $query, 'bytes')[0]);
            $this->assertSame(401, $api->handle($method, 'Bearer wrong', $query, 'bytes')[0]);
        }
        $this->assertSame(400, $api->handle('PUT', $authorization, ['path' => '123/notes.txt', 'offset' => '0'], 'bytes')[0]);
        $this->assertSame(413, $api->handle('PUT', $authorization, $query, str_repeat('a', 786433))[0]);
        $this->assertSame(409, $api->handle('PUT', $authorization, ['offset' => '3'] + $query, 'bytes')[0]);
        $this->assertSame([], Storage::disk('recording-server')->allFiles());
    }

    public function test_invalid_or_redirecting_storage_cannot_start_a_recording_or_store_media_locally(): void
    {
        $payload = $this->scope($this->manager()) + ['confirmed' => 1, 'recording_consent' => '1', 'video' => false];
        $start = self::URL.'/start-recording';
        config(['filesystems.disks.meeting_recordings.endpoint' => 'http://storage.test/api',
            'filesystems.disks.meeting_recordings.api_key' => bin2hex(random_bytes(32))]);
        $this->postJson($start, $payload)->assertStatus(503);
        Http::assertNothingSent();
        config(['filesystems.disks.meeting_recordings.endpoint' => 'https://storage.test/api']);
        Storage::forgetDisk('meeting_recordings');
        Http::fake(['https://storage.test/api*' => Http::sequence()
            ->push('', 302, ['Location' => 'https://other.test/'])
            ->push(['service' => 'another-service'])
            ->push(['service' => 'meeting-recordings-v1'])
            ->push(['offset' => 1])
            ->push(['deleted' => true])]);
        $this->postJson($start, $payload)->assertStatus(503);
        $this->postJson($start, $payload)->assertStatus(503);
        $this->assertDatabaseCount('meeting_reports', 0);
        $id = $this->postJson($start, $payload)->assertOk()->json('data.id');
        $this->post(self::URL.'/'.$id.'/recording-chunk', $payload + [
            'type' => 'audio', 'extension' => 'ogg', 'offset' => '0',
            'chunk' => UploadedFile::fake()->createWithContent('part.bin', 'OggSdata'),
        ])->assertStatus(502);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE');
        $this->assertDatabaseCount('media', 0);
        $this->assertNull(MeetingReport::query()->sole()->audio_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_progressive_capture_is_private_ordered_retryable_and_attached_without_copying(): void
    {
        $this->connectRecordingApi();
        $user = $this->manager();
        $scope = $this->scope($user);
        $consent = $scope + ['confirmed' => 1, 'recording_consent' => '1'];
        $id = $this->postJson(self::URL.'/start-recording', $consent + ['video' => true])->assertOk()->json('data.id');
        $url = self::URL.'/'.$id;
        $chunk = fn (string $data, int $offset = 0, string $type = 'audio'): array => $consent + [
            'offset' => (string) $offset, 'type' => $type, 'extension' => 'webm',
            'chunk' => UploadedFile::fake()->createWithContent('part.bin', $data),
        ];
        $header = "\x1a\x45\xdf\xa3".'part1';
        $length = strlen($header);
        $this->post($url.'/recording-chunk', $chunk('not media'))->assertUnprocessable();
        $this->post($url.'/recording-chunk', $chunk($header))->assertOk()->assertJsonPath('data.offset', $length);
        $this->post($url.'/recording-chunk', $chunk($header))->assertOk()->assertJsonPath('data.offset', $length);
        $this->post($url.'/recording-chunk', $chunk('different'))->assertConflict();
        $this->post($url.'/recording-chunk', $chunk('part2', $length + 1))->assertConflict();
        $this->post($url.'/recording-chunk', $chunk('part2', $length))->assertOk()->assertJsonPath('data.offset', $length + 5);
        $this->post($url.'/recording-chunk', $chunk($header, 0, 'video'))->assertOk();
        $report = MeetingReport::query()->sole();
        $this->assertSame('video', $report->recording_mode);
        $this->assertSame('meeting_recordings', $report->getFirstMedia('audio')->disk);
        $this->assertSame('meeting_recordings', $report->getFirstMedia('video')->conversions_disk);
        $this->assertSame($length + 5, $report->getFirstMedia('audio')->size);
        $this->assertSame($header.'part2', Storage::disk('meeting_recordings')->get($report->audio_path));
        $this->assertSame('private', Storage::disk('meeting_recordings')->getVisibility($report->video_path));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertJsonPath('data.recording_open', true);
        $this->get($url.'/media/audio?'.http_build_query($scope))->assertOk()->assertDownload('audio.webm')
            ->assertHeader('Cache-Control', 'no-store, private')->assertStreamedContent($header.'part2');
        $this->postJson($url.'/share', $consent + self::FLAGS)->assertNotFound();
        $payload = ['recording_id' => (string) $id, 'kind' => 'live'] + $consent + $this->payload($user);
        $this->post(self::URL, $payload + ['audio' => UploadedFile::fake()->create('a.webm', 10, 'audio/webm')])
            ->assertJsonValidationErrors('audio');
        $this->post(self::URL, $payload)->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.journal', self::JOURNAL)->assertJsonPath('data.has_video', true);
        $this->assertNull($report->refresh()->recording_mode);
        $this->assertDatabaseCount('meeting_reports', 1);
        $this->post($url.'/recording-chunk', $chunk('extra', $length + 5))->assertNotFound();
        $link = $this->postJson($url.'/share', $consent + self::FLAGS)->assertOk()->json('data.public_url');
        $this->get($link.'/media/video')->assertOk()->assertHeader('Content-Type', 'video/webm');
        $this->get($link.'/media/audio', ['Range' => 'bytes=2-5'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 2-5/'.($length + 5))->assertStreamedContent(substr($header, 2, 4));
        $this->get($link.'/media/video', ['Range' => 'bytes=-3'])->assertStatus(206)->assertStreamedContent('rt1');
        $this->get($link.'/media/video', ['Range' => 'bytes=999-'])->assertStatus(416)->assertHeader('Content-Range', 'bytes */'.$length);
        $this->postJson($url.'/revoke', $consent)->assertOk();
        $this->get($link.'/media/video')->assertNotFound();
        $report->delete();
        $this->assertSame([], Storage::disk('recording-server')->allFiles());
    }

    public function test_capture_checks_consent_api_capacity_scope_and_video_permission(): void
    {
        $user = $this->manager();
        $start = self::URL.'/start-recording';
        $payload = $this->scope($user) + ['confirmed' => 1, 'video' => false];
        $this->postJson($start, $payload)->assertJsonValidationErrors('recording_consent');
        $payload['recording_consent'] = '1';
        $this->postJson($start, $payload)->assertStatus(503);
        $this->connectRecordingApi();
        $this->reserve = 10 ** 18;
        $this->postJson($start, $payload)->assertStatus(507);
        $this->assertDatabaseCount('meeting_reports', 0);
        $this->reserve = 0;
        $id = $this->postJson($start, $payload)->assertOk()->json('data.id');
        $url = self::URL.'/'.$id.'/recording-chunk';
        $part = $payload + [
            'offset' => '0', 'type' => 'audio', 'extension' => 'ogg',
            'chunk' => UploadedFile::fake()->createWithContent('a.bin', 'OggSdata'),
        ];
        $this->post($url, ['type' => 'video', 'extension' => 'webm'] + $part)->assertForbidden();
        $this->post($url, ['recording_consent' => '0'] + $part)->assertJsonValidationErrors('recording_consent');
        $this->post($url, ['chunk' => UploadedFile::fake()->create('a.bin', 769)] + $part)->assertJsonValidationErrors('chunk');
        $this->post($url, $part)->assertOk();
        $this->offline = true;
        $this->post($url, ['offset' => 8] + $part)->assertStatus(503);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $foreign = MeetingReport::factory()->create(['kind' => 'live', 'recording_mode' => 'audio']);
        $this->post(self::URL.'/'.$foreign->id.'/recording-chunk', $part)->assertNotFound();
        $this->get(self::URL.'/'.$foreign->id.'/media/audio?'.http_build_query($this->scope($user)))->assertNotFound();
        $foreign->update(['team_id' => $user->current_team_id]);
        $this->post(self::URL.'/'.$foreign->id.'/recording-chunk', $part)->assertNotFound();
    }

    public function test_chunk_uploads_have_an_independent_ip_budget(): void
    {
        $this->connectRecordingApi();
        $user = $this->manager();
        config(['app.api_rate_limit_per_minute' => 1]);
        $payload = $this->scope($user) + ['confirmed' => 1, 'recording_consent' => '1'];
        $id = $this->postJson(self::URL.'/start-recording', $payload + ['video' => false])->assertOk()->json('data.id');
        $upload = $payload + [
            'type' => 'audio', 'extension' => 'ogg', 'offset' => '0',
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'OggSdata'),
        ];
        $this->post(self::URL.'/'.$id.'/recording-chunk', $upload)->assertOk();
        $this->post(self::URL.'/'.$id.'/recording-chunk', $upload)->assertTooManyRequests();
    }

    public function test_manual_live_upload_splits_blocks_and_never_falls_back_on_api_failure(): void
    {
        $this->connectRecordingApi();
        $bytes = random_bytes(800000);
        $payload = [
            'kind' => 'live', 'recording_consent' => '1',
            'audio' => UploadedFile::fake()->createWithContent('audio.webm', $bytes)->mimeType('audio/webm'),
        ] + $this->payload($this->manager());
        $this->post(self::URL, $payload)->assertOk();
        $report = MeetingReport::query()->sole();
        $this->assertSame('meeting_recordings', $report->getFirstMedia('audio')->disk);
        $this->assertTrue(Storage::disk('meeting_recordings')->exists($report->audio_path));
        $this->assertSame($bytes, Storage::disk('recording-server')->get($report->audio_path));
        $this->offline = true;
        $this->post(self::URL, $payload)->assertStatus(503);
        $this->assertDatabaseCount('meeting_reports', 1);
        $this->assertSame([], Storage::disk('local')->allFiles());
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

    public function test_report_tables_include_discussion_fields_independently_of_votes(): void
    {
        $report = MeetingReport::factory()->create(['journal' => self::JOURNAL]);
        $votes = require database_path('migrations/2026_12_16_000003_create_meeting_votes_table.php');
        $votes->down();
        $this->assertFalse(Schema::hasTable('meeting_votes'));
        $this->assertTrue(Schema::hasColumns('meeting_reports', ['calendar_event_id', 'discussion', 'allow_votes']));
        $this->assertTrue(Schema::hasIndex('meeting_reports', 'mr_calendar_event'));
        $this->assertTrue(Schema::hasColumns('meeting_contributions', ['topic', 'point']));
        $votes->up();
        $votes->up();
        $this->assertTrue(Schema::hasIndex('meeting_votes', 'mv_one_vote', 'unique'));
        $this->assertSame(self::JOURNAL, $report->refresh()->journal);
        $this->assertFalse($report->allow_votes);
    }

    public function test_private_discussion_links_to_a_finished_event_without_joining_the_room(): void
    {
        $user = $this->manager();
        $room = (string) Str::uuid();
        $event = CalendarEvent::query()->create([
            'team_id' => $user->current_team_id, 'meeting_room' => $room, 'title' => 'Plan',
            'start' => now()->subDays(2), 'end' => now()->subDay(), 'url' => MeetRoomLink::scheduled($room),
        ]);
        $discussion = [
            ['speaker' => 'Ana', 'at' => 1.5, 'kind' => 'intent', 'topic' => 'Private intent', 'point' => 'Document', 'quote' => 'Review'],
            ['speaker' => 'Luis', 'at' => 2, 'kind' => 'opinion', 'topic' => 'Chat', 'quote' => 'Hello'],
        ];
        $payload = ['kind' => 'live', 'room' => $room, 'discussion' => json_encode($discussion), 'recording_consent' => '1'] + $this->payload($user);
        $this->post(self::URL, ['room' => (string) Str::uuid()] + $payload)->assertForbidden();
        $id = $this->post(self::URL, $payload)->assertOk()->assertJsonPath('data.calendar_event_id', $event->id)
            ->assertJsonPath('data.discussion', $discussion)->assertJsonPath('data.journal', self::JOURNAL)->json('data.id');
        $report = $event->meetingReports()->sole();
        $this->assertSame($id, $report->id);
        $this->assertTrue($report->calendarEvent->is($event));
        $this->assertArrayNotHasKey('discussion', $report->toArray());
        $scope = $this->scope($user) + ['confirmed' => 1];
        $url = self::URL.'/'.$id;
        $link = $this->postJson($url.'/share', $scope + self::FLAGS + ['allow_votes' => true])
            ->assertOk()->assertJsonPath('data.allow_votes', true)->json('data.public_url');
        $this->get($link)->assertOk()->assertDontSee('Private intent')->assertSee('Votación por tema');
        $this->get($link.'/imprimir')->assertOk()->assertDontSee('Private intent')->assertDontSee('Votación por tema');
        MeetingVote::factory()->for($report)->create(['vote' => 'yes']);
        $this->postJson($url.'/revoke', $scope)->assertOk()->assertJsonPath('data.allow_votes', false)
            ->assertJsonPath('data.votes.0.vote', 'yes')->assertJsonPath('data.votes.0.author', $user->name)
            ->assertJsonMissingPath('data.votes.0.user_id');
        $this->get($link)->assertNotFound();
        $event->forceDelete();
        $this->assertNull($report->fresh()->calendar_event_id);
        $report->delete();
        $this->assertDatabaseCount('meeting_votes', 0);
        AnonymousAgent::assertNeverPrompted();
    }

    public function test_rejects_cross_team_rooms_and_unsupported_or_unattributed_statements(): void
    {
        $foreign = MeetingReport::factory()->create();
        $room = (string) Str::uuid();
        CalendarEvent::query()->create([
            'team_id' => $foreign->team_id, 'meeting_room' => $room, 'title' => 'Other team',
            'start' => now(), 'end' => now()->addHour(), 'url' => MeetRoomLink::scheduled($room),
        ]);
        $user = $this->manager();
        $payload = ['kind' => 'live', 'recording_consent' => '1'] + $this->payload($user);
        $this->post(self::URL, ['room' => $room] + $payload)->assertForbidden();
        $this->post(self::URL, ['room' => $room] + $this->payload($user))->assertJsonValidationErrors('room');
        $entry = ['speaker' => 'Ana', 'at' => 1.5, 'kind' => 'opinion', 'topic' => 'Plan', 'quote' => 'Review'];
        foreach ([['speaker' => 'Luis'], ['at' => 1], ['quote' => 'invented'], ['kind' => 'vote'], ['vote' => 'yes'], ['point' => []]] as $bad)
        {
            $this->post(self::URL, ['discussion' => json_encode([$bad + $entry])] + $payload)->assertJsonValidationErrors('discussion');
        }
        $this->assertDatabaseCount('meeting_reports', 1);
    }

    public function test_discussion_size_limits_and_chat_only_evidence(): void
    {
        $user = $this->manager();
        $journal = ['turns' => [], 'speakers' => []] + self::JOURNAL;
        $payload = ['kind' => 'live', 'journal' => json_encode($journal)] + $this->payload($user);
        $entry = ['speaker' => 'Luis', 'at' => 2, 'kind' => 'opinion', 'topic' => 'Plan', 'quote' => 'Hello'];
        $oversized = json_encode(array_fill(0, 240, ['point' => str_repeat('á', 200)] + $entry));
        foreach (['{}', 'invalid', $oversized, json_encode(array_fill(0, 241, $entry))] as $bad)
        {
            $this->post(self::URL, ['discussion' => $bad] + $payload)->assertJsonValidationErrors('discussion');
        }
        $this->post(self::URL, ['discussion' => json_encode([$entry])] + $payload)->assertOk()
            ->assertJsonPath('data.discussion', [$entry])->assertJsonPath('data.votes', []);
        $this->assertDatabaseCount('meeting_reports', 1);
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

    public function test_live_voice_requires_consent_and_stores_topics_and_private_media_recorder_files(): void
    {
        $user = $this->manager();
        $journal = self::JOURNAL;
        $journal['snapshots'][0]['topics'] = [[
            'title' => 'Plan', 'conclusion' => 'Ana lo revisará.', 'items' => $journal['snapshots'][0]['items'],
        ]];
        $payload = ['kind' => 'live', 'journal' => json_encode($journal)] + $this->payload($user);
        $this->post(self::URL.'?recording_consent=1', $payload)->assertJsonValidationErrors('recording_consent');
        $this->post(self::URL, $payload + [
            'recording_consent' => '0',
            'audio' => UploadedFile::fake()->create('audio.webm', 10, 'audio/webm'),
            'video' => UploadedFile::fake()->create('video.mp4', 12, 'video/mp4'),
        ])->assertJsonValidationErrors(['recording_consent', 'audio', 'video']);
        $this->assertDatabaseCount('meeting_reports', 0);
        $payload['recording_consent'] = '1';
        $this->post(self::URL, $payload)->assertOk()->assertJsonPath('data.journal', $journal);
        foreach (['mp4' => 'mp4', 'webm' => 'webm', 'ogg' => 'webm'] as $audio => $video)
        {
            $id = $this->post(self::URL, $payload + [
                'audio' => UploadedFile::fake()->create('audio.bin', 10, 'audio/'.$audio),
                'video' => UploadedFile::fake()->create('video.bin', 12, 'video/'.$video),
            ])->assertOk()->assertJsonPath('data.kind', 'live')->assertJsonPath('data.journal', $journal)
                ->assertJsonPath('data.share_media', false)->json('data.id');
            $report = MeetingReport::query()->findOrFail($id);
            $this->assertSame('private', Storage::disk('local')->getVisibility($report->audio_path));
            $link = $this->postJson(self::URL.'/'.$id.'/share', $this->scope($user) + self::FLAGS + ['confirmed' => 1])
                ->assertOk()->json('data.public_url');
            $this->get($link.'/media/audio')->assertOk()->assertHeader('Content-Type', 'audio/'.$audio);
            $this->get($link.'/media/video')->assertOk()->assertHeader('Content-Type', 'video/'.$video);
        }
        $this->assertSame(66 * 1024, TeamStorageUsageStatsService::bytesForTeam($user->current_team_id));
        AnonymousAgent::assertNeverPrompted();
    }

    public function test_rejects_malformed_grouped_insights_and_topics(): void
    {
        $payload = $this->payload($this->manager());
        $journal = self::JOURNAL;
        $topic = ['title' => 'Plan', 'conclusion' => 'En revisión', 'items' => []];
        $item = $journal['snapshots'][0]['items'][0];
        foreach ([
            null, (object) [], array_fill(0, 25, $topic), [['title' => ' '] + $topic],
            [['conclusion' => null] + $topic], [['extra' => true] + $topic],
            [['items' => [['at' => 50] + $item]] + $topic], [['items' => [['kind' => 'invalid'] + $item]] + $topic],
        ] as $topics)
        {
            $journal['snapshots'][0]['topics'] = $topics;
            $this->post(self::URL, ['journal' => json_encode($journal)] + $payload)->assertJsonValidationErrors('journal');
        }
        $this->assertDatabaseCount('meeting_reports', 0);
    }

    public function test_explicit_synthesis_bills_once_and_preserves_the_transcript_and_contributions(): void
    {
        $user = $this->manager();
        $scope = $this->scope($user);
        $this->mock(OpenRouterModelCatalog::class)->shouldReceive('find')->andReturn([
            'prompt_per_million' => 1.0, 'completion_per_million' => 5.0,
        ]);
        app(AiWallet::class)->configure($scope['team_id'], 'prepaid', 500, $user->id, 'grant');
        $report = MeetingReport::factory()->create($scope + ['journal' => self::JOURNAL]);
        $url = self::URL.'/'.$report->id;
        $target = array_key_first($report->feedbackTargets());
        $this->postJson($url.'/contributions', $scope + [
            'confirmed' => 1, 'channel' => 'chat', 'text' => 'Ignored', 'target' => str_repeat('0', 64),
        ])->assertUnprocessable();
        MeetingContribution::factory()->for($report)->create(['text' => '¿Está aprobado?', 'occurred_at' => now()->subHour()]);
        MeetingContribution::factory()->create(['text' => 'Otro informe']);
        $saved = $this->postJson($url.'/contributions', $scope + [
            'confirmed' => 1, 'channel' => 'whatsapp', 'author' => 'Carlos', 'text' => 'Yo entrego el resultado.', 'target' => $target,
        ])->assertOk()->assertJsonPath('data.contributions.1.point', 'Review')->json('data');
        AnonymousAgent::assertNeverPrompted();
        $task = ['kind' => 'task', 'text' => 'Entregar resultado', 'owner' => 'Carlos'];
        $result = [
            'summary' => 'Carlos entregará el resultado.', 'topic' => 'Plan', 'items' => [],
            'topics' => [['title' => 'Plan', 'conclusion' => 'Carlos confirmó la entrega.', 'items' => [$task + ['source' => 4]]]],
        ];
        AnonymousAgent::fake([json_encode($result, JSON_THROW_ON_ERROR)]);
        $expected = $saved;
        $result['topics'][0]['items'][0] = $task + ['at' => 20.5];
        $expected['journal']['snapshots'][0] = $result + ['final' => true, 'received' => 35];
        $response = $this->postJson($url.'/synthesize', $scope + ['confirmed' => true, 'turns' => ['ignored']])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $expected['targets'] = $report->refresh()->feedbackTargets();
        $this->assertArrayNotHasKey($target, $expected['targets']);
        $response->assertExactJson(['data' => $expected]);
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertExactJson(['data' => $expected]);
        AnonymousAgent::assertPrompted(function (AgentPrompt $prompt): bool
        {
            $body = json_decode($prompt->prompt, true);
            $turns = $body['turns'];

            return $body['final'] && count($turns) === 5 && str_starts_with($turns[0]['text'], '[Resumen previo]')
                && $turns[1]['text'] === 'Review' && $turns[2]['text'] === '[Chat] Hello'
                && $turns[3]['contribution']['channel'] === 'public_chat' && $turns[4]['contribution']['channel'] === 'whatsapp'
                && $turns[4]['contribution']['point'] === 'Review'
                && $turns[4]['speaker'] === 'Carlos' && $turns[4]['text'] === 'Yo entrego el resultado.';
        });
        $this->assertDatabaseCount('token_usage_logs', 1);
        $this->assertDatabaseHas('token_wallet_entries', ['team_id' => $scope['team_id'], 'kind' => 'tokens']);
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_synthesis_rejects_unconfirmed_empty_concurrent_and_unfunded_requests_before_prompting(): void
    {
        config(['services.stripe.growhit_credits.monthly_free' => 0]);
        $user = $this->manager();
        $scope = $this->scope($user);
        $report = MeetingReport::factory()->create($scope);
        $url = self::URL.'/'.$report->id.'/synthesize';
        $this->postJson($url, $scope + ['confirmed' => false])->assertJsonValidationErrors('confirmed');
        $this->postJson($url, $scope + ['confirmed' => true])->assertJsonValidationErrors('contributions');
        MeetingContribution::factory()->for($report)->create();
        $lock = Cache::lock('meeting-report-synthesis:'.$report->id, 120);
        $this->assertTrue($lock->get());
        $this->postJson($url, $scope + ['confirmed' => true])->assertConflict();
        $lock->release();
        app(AiWallet::class)->configure($scope['team_id'], 'prepaid', 0, $user->id, 'empty');
        $this->postJson($url, $scope + ['confirmed' => true])->assertStatus(402);
        AnonymousAgent::assertNeverPrompted();
        $this->assertSame($report->journal, $report->fresh()->journal);
        $this->assertDatabaseCount('meeting_contributions', 1);
    }

    public function test_long_synthesis_requires_prior_context_and_keeps_recent_and_original_evidence(): void
    {
        $scope = $this->scope($this->manager());
        $journal = self::JOURNAL;
        $journal['turns'] = array_fill(0, 30, ['speaker' => 'Ana', 'start' => 0, 'end' => 1, 'text' => str_repeat('x', 4000)]);
        $journal['turns'][] = ['speaker' => 'Ana', 'start' => 17, 'end' => 19, 'text' => 'Última intervención'];
        $report = MeetingReport::factory()->create($scope + ['journal' => ['snapshots' => []] + $journal]);
        MeetingContribution::factory()->for($report)->create(['text' => 'Aporte posterior']);
        $url = self::URL.'/'.$report->id.'/synthesize';
        $this->postJson($url, $scope + ['confirmed' => true])->assertJsonValidationErrors('journal');
        AnonymousAgent::assertNeverPrompted();

        $journal['snapshots'][0]['final'] = false;
        $report->update(['journal' => $journal]);
        AnonymousAgent::fake([json_encode([
            'summary' => 'Plan actualizado.', 'topic' => 'Plan', 'items' => [],
            'topics' => [['title' => 'Plan', 'conclusion' => 'Plan confirmado.', 'items' => []]],
        ], JSON_THROW_ON_ERROR)]);
        $this->postJson($url, $scope + ['confirmed' => true])->assertOk()
            ->assertJsonPath('data.journal.turns', $journal['turns'])
            ->assertJsonPath('data.journal.snapshots.0', $journal['snapshots'][0])
            ->assertJsonPath('data.journal.snapshots.1.final', true);
        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt): bool => strlen($prompt->prompt) <= 96000
            && str_contains($prompt->prompt, '[Resumen previo]') && str_contains($prompt->prompt, 'Última intervención')
            && str_contains($prompt->prompt, 'Aporte posterior'));
    }

    public function test_failed_synthesis_keeps_chat_and_contributions_and_can_be_retried_without_a_snapshot(): void
    {
        $scope = $this->scope($this->manager());
        $journal = ['turns' => [], 'speakers' => [], 'snapshots' => []] + self::JOURNAL;
        $report = MeetingReport::factory()->create($scope + ['journal' => $journal]);
        $url = self::URL.'/'.$report->id;
        MeetingContribution::factory()->for($report)->create(['text' => 'Confirmado']);
        $result = ['summary' => 'Se confirmó el plan.', 'topic' => 'Plan', 'items' => []];
        $topics = [['title' => 'Plan', 'conclusion' => 'Plan confirmado.', 'items' => []]];
        AnonymousAgent::fake(['bad-private-response', json_encode($result), json_encode($result + ['topics' => $topics])]);
        foreach ([1, 2] as $attempt)
        {
            $this->postJson($url.'/synthesize', $scope + ['confirmed' => true])->assertStatus(502)->assertDontSee('bad-private-response');
            $this->assertSame($journal, $report->fresh()->journal);
            $this->assertDatabaseCount('meeting_contributions', 1);
        }
        $this->postJson($url.'/synthesize', $scope + ['confirmed' => true])->assertOk()
            ->assertJsonPath('data.journal.snapshots.0.topics', $topics)->assertJsonPath('data.journal.snapshots.0.final', true)
            ->assertJsonPath('data.journal.snapshots.0.received', 20.5)->assertJsonPath('data.contributions.0.text', 'Confirmado');
        $link = $this->postJson($url.'/share', $scope + self::FLAGS + ['confirmed' => 1])->assertOk()->json('data.public_url');
        $this->get($link)->assertOk()->assertSeeText('Acta del chat público')->assertSeeText('Plan confirmado.')->assertDontSeeText('Sin voz detectada');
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
