<?php

namespace Tests\Feature;

use App\Mail\CalendarEventInvitationMail;
use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\User;
use App\Services\Billing\AiWallet;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CalendarEventInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'calendar.wall_clock_timezone' => 'Europe/Madrid',
            'mail.from.address' => 'agenda@example.test',
            'mail.from.name' => 'Agenda',
        ]);
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_creating_a_meeting_emails_the_room_link_to_guests(): void
    {
        Mail::fake();
        $user = $this->calendarUser();
        $guest = $this->guest($user, 'ana@example.com', 'Ana');
        $this->guest($user, null, 'Sin correo');

        $response = $this->actingAs($user)->postJson(route('app-calendar-events-store'), [
            'title' => 'Revisión',
            'start' => '2026-10-26 10:00:00',
            'end' => '2026-10-26 11:00:00',
            'all_day' => false,
            'guests' => Contact::query()->pluck('id')->all(),
        ]);

        $response->assertCreated();
        $url = (string) $response->json('url');
        $this->assertMatchesRegularExpression('#https://revisionalpha.test/meet/ra-[a-f0-9]{12}$#', $url);

        Mail::assertSent(CalendarEventInvitationMail::class, function (CalendarEventInvitationMail $mail) use ($guest, $url)
        {
            $html = $mail->render();

            return $mail->hasTo($guest->email)
                && $mail->kind === 'created'
                && $mail->url === $url
                && str_contains($mail->when, '10:00')
                && str_contains($html, $url)
                && str_contains($html, 'Entrar a la sala')
                && str_contains($html, 'https://revisionalpha.com/assets/img/revision-alpha-new-logo-color.png')
                && str_contains($html, 'https://revisionalpha.com/assets/img/logo-footer-email.png')
                && str_contains($html, '<em>Reunión</em>')
                && ! str_contains($html, 'revision-alpha-email-footer.png');
        });
        Mail::assertSentCount(1);
    }

    public function test_changing_the_schedule_emails_the_new_time(): void
    {
        Mail::fake();
        $user = $this->calendarUser();
        $guest = $this->guest($user, 'ana@example.com', 'Ana');

        $created = $this->actingAs($user)->postJson(route('app-calendar-events-store'), [
            'title' => 'Revisión',
            'start' => '2026-10-26 10:00:00',
            'end' => '2026-10-26 11:00:00',
            'all_day' => false,
            'guests' => [$guest->id],
        ]);
        $created->assertCreated();

        $this->putJson(route('app-calendar-events-update', $created->json('id')), [
            'title' => 'Revisión comercial',
            'start' => '2026-10-26 10:00:00',
            'end' => '2026-10-26 11:00:00',
            'url' => $created->json('url'),
            'guests' => [$guest->id],
        ])->assertOk();

        Mail::assertSentCount(1);

        $this->putJson(route('app-calendar-events-update', $created->json('id')), [
            'title' => 'Revisión comercial',
            'start' => '2026-10-26 12:00:00',
            'end' => '2026-10-26 13:00:00',
            'url' => '',
            'guests' => [$guest->id],
        ])->assertOk();

        Mail::assertSent(CalendarEventInvitationMail::class, function (CalendarEventInvitationMail $mail) use ($created)
        {
            $html = $mail->render();

            return $mail->kind === 'updated'
                && $mail->hasTo('ana@example.com')
                && $mail->url === $created->json('url')
                && str_contains($mail->when, '12:00')
                && str_contains($mail->when, '13:00')
                && str_contains($html, 'Nuevo horario');
        });
        Mail::assertSentCount(2);
    }

    public function test_personal_links_only_admit_current_guests_to_their_scheduled_room(): void
    {
        Mail::fake();
        $this->travelTo(now()->setDate(2026, 10, 26)->setTime(9, 5));
        $user = $this->calendarUser();
        $this->enableTeamModules($user->currentTeam, ['meetings']);
        $ana = $this->guest($user, 'ana@example.com', 'Ana');
        $luis = $this->guest($user, 'luis@example.com', 'Luis');
        $created = $this->actingAs($user)->postJson(route('app-calendar-events-store'), [
            'title' => 'Planificación',
            'start' => '2026-10-26 10:00:00',
            'end' => '2026-10-26 11:00:00',
            'guests' => [$ana->id, $luis->id],
            'description' => 'Información interna',
            'meeting_objectives' => ['Definir fecha'],
        ])->assertCreated();
        $event = CalendarEvent::findOrFail($created->json('id'));
        $this->assertSame(config('calendar.meet_url').'#calendar.'.$event->meeting_room, $created->json('url'));
        $this->travelTo($event->start->copy()->addMinutes(5));
        $links = [];
        foreach ([$ana, $luis] as $guest)
        {
            $mail = Mail::sent(CalendarEventInvitationMail::class, fn ($mail) => $mail->hasTo($guest->email))->sole();
            $this->assertEmpty($mail->bcc);
            $this->assertStringStartsWith(config('calendar.meet_url').'#guest.', $mail->url);
            $this->assertStringNotContainsString('Información interna', $mail->render());
            $links[] = ['invitation' => explode('#guest.', $mail->url)[1]];
        }
        $this->assertNotSame(...$links);
        Mail::assertSent(CalendarEventInvitationMail::class, fn ($mail) => $mail->hasBcc($user->email) && $mail->url === $event->url);

        auth()->logout();
        $endpoint = route('api.growhit-game.meetings.invitation');
        $this->postJson($endpoint, $links[0] + ['name' => 'Otro'])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'room' => $event->meeting_room,
                'name' => trim($ana->name.' '.$ana->surname),
                'objectives' => ['Definir fecha'],
                'title' => 'Planificación',
                'ends_at' => $event->end->toIso8601String(),
                'can_close' => false,
            ]);
        $this->postJson($endpoint, ['invitation' => 'invalid'])->assertForbidden();
        $this->postJson($endpoint, ['invitation' => $event->meeting_room])->assertForbidden();
        $event->guests()->detach($ana->id);
        $this->postJson($endpoint, $links[0])->assertForbidden();
        $event->guests()->attach($ana->id);
        $this->postJson($endpoint, $links[0])->assertForbidden();
        $this->postJson($endpoint, $links[1])->assertOk();
        $this->travelTo($event->start->copy()->subHour());
        $this->postJson($endpoint, $links[1])->assertForbidden();
        $this->travelTo($event->end->copy()->addHours(3));
        $this->postJson($endpoint, $links[1])->assertForbidden();
        $this->travelTo($event->start);
        $event->update(['end' => $event->end->copy()->addHour()]);
        $this->postJson($endpoint, $links[1])->assertForbidden();
    }

    public function test_host_loads_only_the_active_teams_objectives_and_analysis_ignores_client_goals(): void
    {
        $user = $this->calendarUser();
        $this->enableTeamModules($user->currentTeam, ['meetings']);
        $room = (string) Str::uuid();
        $event = CalendarEvent::create([
            'team_id' => $user->current_team_id, 'start' => now(), 'end' => now()->addHour(),
            'title' => 'Planificación', 'notes' => 'Nota privada', 'meeting_objectives' => ['Definir fecha'],
            'meeting_room' => $room, 'url' => config('calendar.meet_url').'#calendar.'.$room,
        ]);
        $endpoint = route('api.growhit-game.meetings.scheduled');
        $scope = ['team_id' => $user->current_team_id, 'user_id' => $user->id, 'room' => $room];
        $this->postJson($endpoint, $scope)->assertUnauthorized();
        $this->withToken($user->createToken('test')->plainTextToken);
        $this->postJson($endpoint, $scope)->assertOk()->assertExactJson([
            'room' => $room, 'name' => $user->name, 'objectives' => ['Definir fecha'],
            'title' => 'Planificación', 'ends_at' => $event->end->toIso8601String(), 'can_close' => true,
        ]);
        $this->postJson($endpoint, ['team_id' => $user->current_team_id + 1] + $scope)->assertConflict();
        $this->postJson($endpoint, ['room' => (string) Str::uuid()] + $scope)->assertForbidden();
        app(AiWallet::class)->configure($user->current_team_id, 'prepaid', 500, $user->id, 'grant');
        AnonymousAgent::fake(['{"summary":"Fecha pendiente","topic":"Fecha","items":[]}']);
        $analysis = route('api.growhit-game.meetings.live-analysis');
        $body = $scope + [
            'turns' => [['speaker' => 'Ana', 'start' => 0, 'end' => 1, 'text' => '¿Cuándo entregamos?']],
            'final' => false, 'objectives' => ['Otro objetivo'],
        ];
        $this->postJson($analysis, $body)->assertOk()->assertJsonPath('guidance.objectives.0.title', 'Definir fecha');
        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt): bool => json_decode($prompt->prompt, true)['objectives'] === ['Definir fecha']
            && ! str_contains($prompt->prompt, 'Nota privada'));
        $event->delete();
        $this->postJson($analysis, $body)->assertForbidden();
    }

    public function test_host_closes_the_scheduled_room_by_writing_end_and_guests_keep_access_within_two_hours(): void
    {
        Mail::fake();
        $this->travelTo(now()->setDate(2026, 10, 26)->setTime(10, 5));
        $user = $this->calendarUser();
        $this->enableTeamModules($user->currentTeam, ['meetings']);
        $ana = $this->guest($user, 'ana@example.com', 'Ana');
        $created = $this->actingAs($user)->postJson(route('app-calendar-events-store'), [
            'title' => 'Planificación',
            'start' => '2026-10-26 10:00:00',
            'end' => '2026-10-26 11:00:00',
            'guests' => [$ana->id],
            'meeting_objectives' => ['Definir fecha'],
        ])->assertCreated();
        $event = CalendarEvent::findOrFail($created->json('id'));
        $mail = Mail::sent(CalendarEventInvitationMail::class, fn ($mail) => $mail->hasTo($ana->email))->sole();
        $invitation = explode('#guest.', $mail->url)[1];
        $scope = ['team_id' => $user->current_team_id, 'user_id' => $user->id, 'room' => $event->meeting_room];
        $this->withToken($user->createToken('test')->plainTextToken);
        $this->postJson(route('api.growhit-game.meetings.close'), $scope)
            ->assertOk()
            ->assertJsonPath('can_close', false)
            ->assertJsonPath('objectives.0', 'Definir fecha');
        $event->refresh();
        $this->assertTrue($event->end->equalTo(now()) || $event->end->lte(now()->addSecond()));
        $this->postJson(route('api.growhit-game.meetings.scheduled'), $scope)
            ->assertOk()->assertJsonPath('can_close', false);
        $this->app['auth']->forgetGuards();
        $this->postJson(route('api.growhit-game.meetings.invitation'), ['invitation' => $invitation])
            ->assertOk()->assertJsonPath('ends_at', $event->end->toIso8601String());
        $this->travelTo($event->end->copy()->addHours(3));
        $this->withToken($user->createToken('later')->plainTextToken);
        $this->postJson(route('api.growhit-game.meetings.scheduled'), $scope)->assertForbidden();
    }

    public function test_a_member_without_calendar_update_cannot_close_the_room(): void
    {
        $user = $this->calendarUser();
        $this->enableTeamModules($user->currentTeam, ['meetings']);
        $room = (string) Str::uuid();
        $event = CalendarEvent::create([
            'team_id' => $user->current_team_id, 'start' => now(), 'end' => now()->addHour(),
            'title' => 'Planificación', 'meeting_objectives' => ['Definir fecha'],
            'meeting_room' => $room, 'url' => config('calendar.meet_url').'#calendar.'.$room,
        ]);
        $employee = User::factory()->create(['current_team_id' => $user->current_team_id]);
        $employee->assignRole('admin');
        $user->currentTeam->users()->attach($employee->id, ['role' => 'employee']);
        $this->withToken($employee->createToken('member')->plainTextToken);
        $this->postJson(route('api.growhit-game.meetings.close'), [
            'team_id' => $user->current_team_id, 'user_id' => $employee->id, 'room' => $room,
        ])->assertForbidden();
        $this->assertTrue($event->refresh()->end->isFuture());
    }

    private function calendarUser(): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $user->currentTeam->setSetting('business_config', [
            'business_website' => 'https://revisionalpha.test',
        ], [
            'type' => 'json',
            'group' => 'business-config',
        ]);

        return $user->refresh();
    }

    private function guest(User $user, ?string $email, string $name): Contact
    {
        return Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'name' => $name,
            'email' => $email,
            'status_id' => 1,
        ]);
    }
}
