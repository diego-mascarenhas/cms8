<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\MeetingContribution;
use App\Models\MeetingReport;
use App\Models\MeetingVote;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\MeetingVoteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PublicMeetingReportTest extends TestCase
{
    use RefreshDatabase;

    private function report(array $attributes = []): MeetingReport
    {
        return MeetingReport::factory()->create($attributes + ['public_token' => Str::random(64)]);
    }

    private function assertPrivate(TestResponse $response): void
    {
        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function test_report_and_print_preserve_the_complete_conversation_and_analysis(): void
    {
        $report = $this->report([
            'title' => 'Acta <script>alert(1)</script>',
            'kind' => 'simulation',
            'allow_comments' => true,
            'journal' => [
                'started' => '2026-12-15T08:00:00Z',
                'duration' => 15,
                'speakers' => [['name' => 'Ana', 'role' => 'Diseño'], ['name' => 'Luis', 'role' => 'Ventas']],
                'turns' => [
                    ['speaker' => 'Luis', 'start' => 5, 'end' => 9, 'text' => 'Segunda voz', 'received' => 10],
                    ['speaker' => 'Ana', 'start' => 1, 'end' => 7, 'text' => 'Primera voz', 'received' => 8],
                    ['speaker' => 'Ana', 'start' => 12, 'end' => 14],
                ],
                'chat' => [['author' => 'Luis', 'at' => 2.5, 'text' => 'Chat <b>original</b>']],
                'warnings' => ['Hay texto pendiente.'],
                'snapshots' => [
                    ['received' => 10, 'final' => false, 'summary' => 'Balance parcial', 'topic' => 'Diseño',
                        'items' => [['at' => 2, 'kind' => 'question', 'text' => '¿Qué color?']]],
                    ['received' => 16, 'final' => true, 'summary' => 'Balance final', 'topic' => 'Lanzamiento',
                        'topics' => [[
                            'title' => 'Imagen <b>final</b>', 'conclusion' => 'Se eligió el verde <script>bad()</script>.',
                            'items' => [
                                ['at' => 3, 'kind' => 'task', 'text' => 'Enviar muestra', 'owner' => 'Luis'],
                                ['at' => 6, 'kind' => 'agreement', 'text' => 'Revisar en conjunto'],
                            ],
                        ]],
                        'items' => [
                            ['at' => 3, 'kind' => 'task', 'text' => 'Enviar muestra', 'owner' => 'Luis'],
                            ['at' => 4, 'kind' => 'decision', 'text' => 'Usar verde'],
                        ]],
                ],
            ],
        ]);
        MeetingContribution::factory()->for($report)->create(['text' => 'Respuesta pública']);
        MeetingContribution::factory()->for($report)->create([
            'text' => 'Mensaje anterior', 'channel' => 'email', 'occurred_at' => now()->subHour(),
        ]);
        MeetingContribution::factory()->create(['text' => 'Otra reunión']);

        $url = route('meeting-report.public', $report->public_token);
        $this->assertStringEndsWith('/informe-reunion/'.$report->public_token, $url);
        $page = $this->get($url);
        $print = $this->get(route('meeting-report.print', $report->public_token));
        foreach ([$page, $print] as $response)
        {
            $this->assertPrivate($response);
            $response->assertOk()->assertSee($report->title)->assertDontSee('<script>alert(1)</script>', false)
                ->assertSee('Simulación')->assertSee('Hay texto pendiente.')->assertSee('Balance final')
                ->assertSeeInOrder(['Conclusiones por tema', 'Imagen <b>final</b>', 'Se eligió el verde <script>bad()</script>.', 'Revisar en conjunto'])
                ->assertDontSee('<script>bad()</script>', false)
                ->assertSee('Enviar muestra')->assertSee('Responsable: Luis')->assertSee('Decisión')
                ->assertSee('Usar verde')->assertSee('Balance parcial')->assertSee('¿Qué color?')
                ->assertSee('66,7 %')->assertSee('5,0 s')->assertSee('Ana y Luis')
                ->assertSeeInOrder(['Primera voz', 'Chat <b>original</b>', 'Segunda voz', '[Sin transcribir]',
                    'Correo electrónico', 'Mensaje anterior', 'Nombre no verificado', 'Respuesta pública'])
                ->assertDontSee('Otra reunión')->assertDontSee('fonts.googleapis.com');
            $this->assertSame(1, substr_count($response->getContent(), 'Enviar muestra'));
        }

        $page->assertSee('data-received="8"', false)->assertSee('data-chat="2.5"', false)
            ->assertSee('data-snapshot="10"', false)->assertSee('data-seek="3"', false)
            ->assertSee('name="_token"', false)->assertSee('Imprimir / Guardar PDF');
        $print->assertSee('window.print()', false)->assertDontSee('<form', false)
            ->assertDontSee('data-seek', false)->assertDontSee('<audio', false)->assertDontSee('<video', false);
    }

    public function test_unlock_is_session_and_token_specific_and_all_endpoints_recheck_access(): void
    {
        $report = $this->report([
            'allow_comments' => true, 'share_media' => true,
            'password_hash' => Hash::make('shared secret'), 'expires_at' => now()->addHour(),
        ]);
        $token = $report->public_token;
        $show = route('meeting-report.public', $token);
        $print = route('meeting-report.print', $token);
        $media = route('meeting-report.media', [$token, 'audio']);
        $messages = route('meeting-report.contributions', $token);
        $unlock = route('meeting-report.unlock', $token);
        $comment = route('meeting-report.comment', $token);

        $this->assertPrivate($this->get($show)->assertOk()->assertSee('Informe protegido')->assertDontSee($report->title));
        $this->get($print)->assertDontSee($report->title)->assertSee('Informe protegido');
        $this->get($media)->assertForbidden();
        $this->get($messages)->assertForbidden();
        $this->post($comment, [])->assertForbidden();
        $this->post($unlock, ['password' => 'incorrect'])->assertSessionHasErrors('password');
        $this->get($show)->assertDontSee($report->title);
        $this->post($unlock, ['password' => 'shared secret'])->assertRedirect($show);
        $this->get($show)->assertSee($report->title);
        $this->get($print)->assertSee($report->title);
        $this->get($messages)->assertOk();
        $report->update(['public_token' => Str::random(64)]);
        $this->get(route('meeting-report.public', $report->public_token))->assertSee('Informe protegido');
        $this->get($show)->assertNotFound();

        $report->update(['public_token' => $token, 'expires_at' => now()]);
        foreach (['expired', 'revoked'] as $state)
        {
            if ($state === 'revoked')
            {
                $report->update(['public_token' => null, 'expires_at' => null]);
            }
            foreach ([$show, $print, $media, $messages] as $url)
            {
                $this->assertPrivate($this->get($url)->assertNotFound());
            }
            $this->post($unlock, ['password' => 'shared secret'])->assertNotFound();
            $this->post($comment, [])->assertNotFound();
        }
    }

    public function test_unverified_messages_are_validated_isolated_and_never_modify_the_journal(): void
    {
        $this->freezeTime();
        $report = $this->report();
        $original = $report->journal;
        $show = route('meeting-report.public', $report->public_token);
        $comment = route('meeting-report.comment', $report->public_token);
        $this->get($show)->assertDontSee('Publicar mensaje')->assertSee('Sin análisis de contenido.');
        $this->post($comment, [])->assertForbidden();
        $report->update(['allow_comments' => true]);
        $this->post($comment, ['author' => ' ', 'text' => ' '])->assertSessionHasErrors(['author', 'text']);
        $this->post($comment, ['author' => str_repeat('á', 101), 'text' => str_repeat('a', 2001)])
            ->assertSessionHasErrors(['author', 'text'])->assertRedirect($show.'#continuacion');
        $this->assertDatabaseCount('meeting_contributions', 0);
        $this->actingAs(User::factory()->withPersonalTeam()->create());
        $text = '<img src=x onerror=alert(1)>';
        $this->post($comment, [
            'author' => 'Invitado', 'text' => $text, 'user_id' => $report->user_id,
            'team_id' => 999, 'channel' => 'email', 'occurred_at' => '2000-01-01',
        ])->assertRedirect($show.'#continuacion');
        $this->assertDatabaseHas('meeting_contributions', [
            'meeting_report_id' => $report->id, 'user_id' => null, 'team_id' => $report->team_id,
            'author' => 'Invitado', 'text' => $text, 'channel' => 'public_chat', 'occurred_at' => now(),
        ]);
        $response = $this->get(route('meeting-report.contributions', $report->public_token));
        $this->assertPrivate($response);
        $response->assertOk()->assertSee('Nombre no verificado')->assertSee($text)->assertDontSee($text, false);
        $this->assertSame($original, $report->fresh()->journal);
    }

    private function votingReport(): MeetingReport
    {
        $this->seed(MeetingVoteSeeder::class);
        $report = MeetingReport::query()->sole();
        $report->update(['public_token' => Str::random(64), 'allow_comments' => true]);

        return $report;
    }

    public function test_votes_require_verified_identity_and_keep_one_choice_per_person_and_target(): void
    {
        $report = $this->votingReport();
        $url = route('meeting-report.public', $report->public_token);
        $vote = route('meeting-report.vote', $report->public_token);
        [$topic, $point] = array_keys($report->feedbackTargets());
        $choice = ['target' => $point, 'vote' => 'yes', 'user_id' => 999, 'author' => 'Fake'];
        $this->get($url)->assertOk()->assertDontSee('name="vote"', false);
        $this->post($vote, $choice)->assertForbidden();
        $this->actingAs(User::factory()->withPersonalTeam()->create())->post($vote, $choice)->assertForbidden();
        $owner = $report->user;
        $owner->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($owner)->post($vote, $choice)->assertForbidden();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $this->get($url)->assertOk()->assertSee('name="vote"', false)->assertSee('Abstención');
        $this->post($vote, ['target' => 'wrong'] + $choice)->assertSessionHasErrors('target');
        $this->post($vote, ['vote' => 'inferred'] + $choice)->assertSessionHasErrors('vote');
        $this->post($vote, $choice)->assertRedirect($url.'#vote-'.$point);
        $this->post($vote, ['vote' => 'no'] + $choice)->assertRedirect();
        $this->assertDatabaseCount('meeting_votes', 1);
        $this->assertDatabaseHas('meeting_votes', [
            'user_id' => $owner->id, 'vote' => 'no', 'team_id' => $report->team_id, 'point' => 'Aprobar el presupuesto',
        ]);
        $this->post($vote, ['target' => $topic] + $choice)->assertRedirect();
        $this->assertDatabaseCount('meeting_votes', 2);
        $report->update(['allow_votes' => false]);
        $this->post($vote, $choice)->assertForbidden();
        $report->update(['allow_votes' => true, 'password_hash' => Hash::make('shared secret')]);
        $this->post($vote, $choice)->assertForbidden();
        $report->update(['expires_at' => now()]);
        $this->post($vote, $choice)->assertNotFound();
    }

    public function test_verified_guest_can_vote_only_while_invited_to_the_linked_event(): void
    {
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        $report = $this->votingReport();
        $guest = User::factory()->withPersonalTeam()->create();
        $contact = Contact::factory()->create(['team_id' => $report->team_id, 'email' => strtoupper($guest->email)]);
        $event = CalendarEvent::query()->create([
            'team_id' => $report->team_id, 'title' => 'Acta', 'start' => now()->subHours(8), 'end' => now()->subHours(7),
        ]);
        $report->update(['calendar_event_id' => $event->id]);
        $vote = route('meeting-report.vote', $report->public_token);
        $choice = ['target' => array_key_first($report->feedbackTargets()), 'vote' => 'abstain'];
        $this->actingAs($guest)->post($vote, $choice)->assertForbidden();
        $event->guests()->attach($contact);
        $this->post($vote, $choice)->assertRedirect();
        $this->assertTrue(MeetingVote::query()->where('user_id', $guest->id)->sole()->meetingReport->is($report));
        $event->guests()->detach($contact);
        $this->post($vote, $choice)->assertForbidden();
    }

    public function test_targeted_comments_keep_the_original_wording_and_cannot_cast_votes(): void
    {
        $report = $this->votingReport();
        $comment = route('meeting-report.comment', $report->public_token);
        $point = array_key_last($report->feedbackTargets());
        $message = ['author' => 'Ana', 'text' => 'Cambiar la fecha.', 'vote' => 'no', 'target' => $point];
        $this->post($comment, ['target' => 'elsewhere'] + $message)->assertSessionHasErrors('target');
        $this->post($comment, $message)->assertRedirect();
        $this->assertDatabaseHas('meeting_contributions', [
            'topic' => 'Presupuesto', 'point' => 'Aprobar el presupuesto', 'author' => 'Ana', 'user_id' => null,
        ]);
        $journal = $report->journal;
        $journal['snapshots'][0]['items'][0]['text'] = 'Rechazar el presupuesto';
        $journal['turns'][] = ['speaker' => 'Ana', 'start' => 2, 'end' => 5];
        $report->update(['journal' => $journal]);
        $this->post($comment, $message)->assertSessionHasErrors('target');
        $this->get(route('meeting-report.public', $report->public_token))->assertOk()->assertSee('4,0 s')
            ->assertSeeTextInOrder(['Rechazar el presupuesto', 'Nombre no verificado', 'Aprobar el presupuesto', 'Cambiar la fecha.']);
        $this->assertSame('abstain', $report->votes()->sole()->vote);
    }

    public function test_recordings_are_private_seekable_and_only_available_when_shared(): void
    {
        Storage::set('local', Storage::fake('public-report-test'));
        $report = $this->report();
        $sound = $report->addMediaFromString('0123456789')->usingFileName('private-name.wav')->toMediaCollection('audio', 'local');
        $movie = $report->addMediaFromString('video')->usingFileName('private-name.webm')->toMediaCollection('video', 'local');
        $report->update(['audio_path' => $sound->getPathRelativeToRoot(), 'video_path' => $movie->getPathRelativeToRoot()]);
        $audio = route('meeting-report.media', [$report->public_token, 'audio']);
        $video = route('meeting-report.media', [$report->public_token, 'video']);
        $show = route('meeting-report.public', $report->public_token);
        $this->get($show)->assertDontSee($audio)->assertDontSee($video);
        $this->get($audio)->assertNotFound();
        $this->get($video)->assertNotFound();

        $report->update(['share_media' => true]);
        $this->get($show)->assertSee($audio)->assertSee($video)->assertDontSee('private-name');
        $response = $this->get($audio, ['Range' => 'bytes=2-5']);
        $this->assertPrivate($response);
        $response->assertStatus(206)->assertHeader('Content-Type', 'audio/wav')
            ->assertHeader('Content-Range', 'bytes 2-5/10')->assertHeader('Content-Length', '4')
            ->assertHeader('Content-Disposition', 'inline; filename=audio.wav');
        ob_start();
        $response->baseResponse->sendContent();
        $this->assertSame('2345', ob_get_clean());
        $this->get($video)->assertOk()->assertHeader('Content-Type', 'video/webm')->assertHeader('Accept-Ranges', 'bytes');
        $other = $this->report()->addMediaFromString('other')->usingFileName('other.wav')->toMediaCollection('audio', 'local');
        $report->update(['audio_path' => $other->getPathRelativeToRoot()]);
        $this->get($audio)->assertNotFound();
        $report->update(['audio_path' => $sound->getPathRelativeToRoot()]);
        Storage::disk('local')->delete($report->audio_path);
        $this->get($audio)->assertNotFound();
    }

    public function test_unlock_and_comment_limits_are_independent(): void
    {
        $report = $this->report(['password_hash' => Hash::make('secret password'), 'allow_comments' => true]);
        $unlock = route('meeting-report.unlock', $report->public_token);
        $comment = route('meeting-report.comment', $report->public_token);
        for ($i = 0; $i < 5; $i++)
        {
            $this->post($unlock, ['password' => 'incorrect'])->assertSessionHasErrors('password');
        }
        $this->assertPrivate($this->post($unlock, ['password' => 'secret password'])->assertStatus(429));
        $report->update(['password_hash' => null]);
        $data = ['author' => str_repeat('a', 100), 'text' => str_repeat('t', 2000)];
        for ($i = 0; $i < 10; $i++)
        {
            $this->post($comment, $data)->assertRedirect();
        }
        $this->post($comment, $data)->assertStatus(429);
        $this->assertDatabaseCount('meeting_contributions', 10);
    }
}
