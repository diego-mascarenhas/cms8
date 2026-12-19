<?php

namespace Tests\Feature\Api;

use App\Mail\CalendarEventInvitationMail;
use App\Mail\MeetingInviteMail;
use App\Mail\MeetingPollMail;
use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Enterprise;
use App\Models\MeetingPoll;
use App\Models\MeetingPollGuest;
use App\Models\User;
use App\Services\MeetingDeskService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MeetingDeskTest extends TestCase
{
    use RefreshDatabase;

    private const DESK = '/api/growhit-game/meetings/desk';

    private const AVAILABILITY = '/api/growhit-game/meetings/availability';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'calendar.wall_clock_timezone' => 'Europe/Madrid',
            'calendar.meet_url' => 'https://play.growhit.net/meet',
            'mail.from.address' => 'agenda@example.test',
            'mail.from.name' => 'Agenda',
        ]);
        $this->seed([
            ContactStatusSeeder::class,
            CountrySeeder::class,
            LanguageSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_guests_cannot_open_the_meeting_desk(): void
    {
        $this->getJson(self::DESK)->assertUnauthorized();
        $this->postJson(self::DESK, ['action' => 'client'])->assertUnauthorized();
    }

    public function test_catalog_lists_meeting_templates_and_people_with_email(): void
    {
        $user = $this->manager();
        $this->contact($user, 'Ana Cliente', 'ana@example.test');
        $this->contact($user, 'Sin correo', null);

        $this->getJson(self::DESK.'?'.$this->query($user))
            ->assertOk()
            ->assertJsonPath('templates.0.key', 'general')
            ->assertJsonPath('availability.weekdays.monday', true)
            ->assertJsonPath('availability.weekdays.saturday', false)
            ->assertJsonPath('availability.slots.0.weekday', 'monday')
            ->assertJsonPath('availability.slots.0.start_time', '09:00')
            ->assertJsonPath('availability.slots.0.end_time', '18:00')
            ->assertJsonFragment(['email' => 'ana@example.test', 'kind' => 'contact'])
            ->assertJsonMissing(['name' => 'Sin correo']);
    }

    public function test_a_missing_person_can_be_stored_as_a_lead(): void
    {
        $user = $this->manager();
        $leadStatusId = (int) ContactStatus::query()->where('name', 'Lead')->value('id');

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'client',
            'name' => 'Luis',
            'surname' => 'Nuevo',
            'email' => 'Luis@Example.test',
            'phone' => '+34 600 111 222',
        ])->assertOk()->assertJsonPath('email', 'luis@example.test')->assertJsonPath('name', 'Luis Nuevo')->assertJsonPath('kind', 'contact');

        $this->assertDatabaseHas('contacts', [
            'team_id' => $user->current_team_id,
            'email' => 'luis@example.test',
            'name' => 'Luis',
            'surname' => 'Nuevo',
            'phone' => 34600111222,
            'status_id' => $leadStatusId,
        ]);
        $this->assertFalse(Enterprise::query()->where('team_id', $user->current_team_id)->where('email', 'luis@example.test')->exists());
        $this->assertDatabaseHas('game_experiences', [
            'team_id' => $user->current_team_id,
            'user_id' => $user->id,
            'action' => 'lead_created',
        ]);
    }

    public function test_scheduling_a_meeting_emails_availability_links(): void
    {
        Mail::fake();
        $user = $this->manager();
        $guest = $this->contact($user, 'Ana', 'ana@example.test');

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'schedule',
            'title' => 'Revisión de precios',
            'template' => 'estimate',
            'participants' => ['c:'.$guest->id],
            'slots' => [
                ['start' => '2026-12-21 10:00:00', 'end' => '2026-12-21 11:00:00'],
                ['start' => '2026-12-22 16:00:00', 'end' => '2026-12-22 17:00:00'],
            ],
        ])->assertOk()->assertJsonPath('status', 'open')->assertJsonPath('slots.1.available', 0);

        Mail::assertSent(MeetingPollMail::class, function (MeetingPollMail $mail): bool
        {
            return $mail->hasTo('ana@example.test')
                && $mail->title === 'Revisión de precios'
                && str_contains($mail->url, 'https://play.growhit.net/disponibilidad#');
        });
    }

    public function test_invitees_can_mark_availability_from_the_personal_link(): void
    {
        Mail::fake();
        $user = $this->manager();
        $guest = $this->contact($user, 'Ana', 'ana@example.test');
        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'schedule',
            'title' => 'Kickoff',
            'template' => 'project_kickoff',
            'participants' => ['c:'.$guest->id],
            'slots' => [
                ['start' => '2026-12-21 10:00:00', 'end' => '2026-12-21 11:00:00'],
            ],
        ])->assertOk();

        $pollGuest = MeetingPollGuest::query()->firstOrFail();
        $url = app(MeetingDeskService::class)->availabilityUrl($pollGuest->load('contact'));
        $invitation = substr($url, strpos($url, '#') + 1);

        $this->postJson(self::AVAILABILITY, ['invitation' => $invitation])
            ->assertOk()
            ->assertJsonPath('title', 'Kickoff')
            ->assertJsonPath('dates.0.id', $pollGuest->poll->slots()->first()->id);

        $slotId = (int) $pollGuest->poll->slots()->first()->id;
        $this->postJson(self::AVAILABILITY, ['invitation' => $invitation, 'slots' => [$slotId]])
            ->assertOk()
            ->assertJsonPath('selected.0', $slotId);

        $this->assertNotNull($pollGuest->fresh()->responded_at);
        $this->postJson(self::AVAILABILITY, ['invitation' => 'nope'])->assertForbidden();
    }

    public function test_confirming_a_slot_creates_the_calendar_meeting_and_emails_guests(): void
    {
        Mail::fake();
        $user = $this->manager();
        $guest = $this->contact($user, 'Ana', 'ana@example.test');
        $created = $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'schedule',
            'title' => 'Decisión',
            'template' => 'decision',
            'participants' => ['c:'.$guest->id],
            'slots' => [
                ['start' => '2026-12-21 10:00:00', 'end' => '2026-12-21 11:00:00'],
            ],
        ])->assertOk();

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'confirm',
            'poll_id' => $created->json('id'),
            'slot_id' => $created->json('slots.0.id'),
        ])->assertOk()->assertJsonPath('status', 'confirmed');

        $event = CalendarEvent::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('Decisión', $event->title);
        $this->assertNotNull($event->meeting_room);
        $this->assertSame($guest->id, $event->guests()->first()->id);
        Mail::assertSent(CalendarEventInvitationMail::class);
        $this->assertSame('confirmed', MeetingPoll::query()->first()->status);
    }

    public function test_public_meet_invite_emails_the_hash_link(): void
    {
        Mail::fake();
        $user = $this->manager();
        $guest = $this->contact($user, 'Ana', 'ana@example.test');

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'invite',
            'template' => 'discovery',
            'participants' => ['c:'.$guest->id],
            'invitation_url' => 'https://play.growhit.net/reunion#abc.123.signature',
        ])->assertOk()->assertJsonPath('sent', 1)->assertJsonPath('title', 'Primera reunión con un cliente');

        Mail::assertSent(MeetingInviteMail::class, function (MeetingInviteMail $mail): bool
        {
            return $mail->hasTo('ana@example.test')
                && $mail->url === 'https://play.growhit.net/reunion#abc.123.signature';
        });
    }

    public function test_scheduling_rejects_past_dates_and_invalid_durations(): void
    {
        $this->travelTo('2026-12-19 15:00:00');
        $user = $this->manager();
        $guest = $this->contact($user, 'Ana', 'ana@example.test');
        $payload = $this->scope($user) + [
            'action' => 'schedule',
            'title' => 'Revisión de precios',
            'template' => 'estimate',
            'participants' => ['c:'.$guest->id],
        ];

        $this->postJson(self::DESK, $payload + [
            'slots' => [
                ['start' => '2026-12-19 14:00:00', 'end' => '2026-12-19 15:00:00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('slots');

        $this->postJson(self::DESK, $payload + [
            'slots' => [
                ['start' => '2026-12-21 10:00:00', 'end' => '2026-12-21 10:10:00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('slots');

        $this->postJson(self::DESK, $payload + [
            'slots' => [
                ['start' => '2026-12-21 10:00:00', 'end' => '2026-12-21 14:30:00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('slots');
    }

    public function test_booking_a_meeting_uses_host_availability_and_emails_the_guest(): void
    {
        Mail::fake();
        $this->travelTo('2026-12-21 08:00:00');
        $user = $this->manager();
        $host = $this->contact($user, 'Anfitrion', 'host@example.test');
        $host->forceFill(['user_id' => $user->id])->save();
        $host->weeklyAvailability()->create([
            'team_id' => $host->team_id,
            'monday' => true,
            'tuesday' => false,
            'wednesday' => true,
            'thursday' => true,
            'friday' => true,
            'saturday' => false,
            'sunday' => false,
        ]);
        $guest = $this->contact($user, 'Ana', 'ana@example.test');

        $this->getJson(self::DESK.'?'.$this->query($user))
            ->assertOk()
            ->assertJsonPath('availability.weekdays.tuesday', false)
            ->assertJsonFragment(['weekday' => 'monday', 'start_time' => '09:00', 'end_time' => '18:00']);

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'book',
            'title' => 'Revisión de precios',
            'template' => 'estimate',
            'participants' => ['c:'.$guest->id],
            'start' => '2026-12-22 10:00:00',
            'end' => '2026-12-22 11:00:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('start');

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'book',
            'title' => 'Revisión de precios',
            'template' => 'estimate',
            'participants' => ['c:'.$guest->id],
            'start' => '2026-12-21 10:00:00',
            'end' => '2026-12-21 11:00:00',
        ])->assertOk()
            ->assertJsonPath('title', 'Revisión de precios')
            ->assertJsonPath('start', '2026-12-21 10:00')
            ->assertJsonPath('end', '2026-12-21 11:00');

        $this->assertDatabaseHas('calendar_events', [
            'team_id' => $user->current_team_id,
            'title' => 'Revisión de precios',
        ]);
        Mail::assertSent(CalendarEventInvitationMail::class, function (CalendarEventInvitationMail $mail): bool
        {
            return $mail->hasTo('ana@example.test');
        });
    }

    public function test_booking_rejects_an_absence_day(): void
    {
        $this->travelTo('2026-12-21 08:00:00');
        $user = $this->manager();
        $host = $this->contact($user, 'Anfitrion', 'host@example.test');
        $host->forceFill(['user_id' => $user->id])->save();
        $host->weeklyAvailability()->create([
            'team_id' => $host->team_id,
            'monday' => true,
            'tuesday' => true,
            'wednesday' => true,
            'thursday' => true,
            'friday' => true,
            'saturday' => false,
            'sunday' => false,
        ]);
        $host->absences()->create([
            'team_id' => $host->team_id,
            'absence_date' => '2026-12-21',
        ]);
        $guest = $this->contact($user, 'Ana', 'ana@example.test');

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'book',
            'title' => 'Revisión de precios',
            'template' => 'estimate',
            'participants' => ['c:'.$guest->id],
            'start' => '2026-12-21 10:00:00',
            'end' => '2026-12-21 11:00:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('start');
    }

    public function test_booking_rejects_a_time_outside_the_host_hours(): void
    {
        $this->travelTo('2026-12-21 08:00:00');
        $user = $this->manager();
        $host = $this->contact($user, 'Anfitrion', 'host@example.test');
        $host->forceFill(['user_id' => $user->id])->save();
        $weekly = $host->weeklyAvailability()->create([
            'team_id' => $host->team_id,
            'monday' => true,
            'tuesday' => true,
            'wednesday' => true,
            'thursday' => true,
            'friday' => true,
            'saturday' => false,
            'sunday' => false,
        ]);
        $weekly->replaceSlots([
            ['weekday' => 'monday', 'start_time' => '10:00', 'end_time' => '13:00'],
            ['weekday' => 'monday', 'start_time' => '18:00', 'end_time' => '20:00'],
        ]);
        $guest = $this->contact($user, 'Ana', 'ana@example.test');

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'book',
            'title' => 'Revisión de precios',
            'template' => 'estimate',
            'participants' => ['c:'.$guest->id],
            'start' => '2026-12-21 09:00:00',
            'end' => '2026-12-21 10:00:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('start');

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'book',
            'title' => 'Revisión de precios',
            'template' => 'estimate',
            'participants' => ['c:'.$guest->id],
            'start' => '2026-12-21 14:00:00',
            'end' => '2026-12-21 15:00:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('start');
    }

    public function test_unknown_templates_and_foreign_contacts_are_rejected(): void
    {
        $user = $this->manager();
        $other = User::factory()->withPersonalTeam()->create();
        $foreign = $this->contact($other, 'Otro', 'otro@example.test');

        $this->postJson(self::DESK, $this->scope($user) + [
            'action' => 'invite',
            'template' => 'unknown',
            'participants' => ['c:'.$foreign->id],
            'invitation_url' => 'https://play.growhit.net/reunion#abc.123.signature',
        ])->assertStatus(422);
    }

    private function manager(): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        $this->enableTeamModules($user->currentTeam, ['meetings']);
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return $user;
    }

    /**
     * @return array{teamId: int, userId: int}
     */
    private function scope(User $user): array
    {
        return ['teamId' => $user->current_team_id, 'userId' => $user->id];
    }

    private function query(User $user): string
    {
        return http_build_query($this->scope($user));
    }

    private function contact(User $user, string $name, ?string $email): Contact
    {
        return Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => $name,
            'surname' => null,
            'email' => $email,
            'status_id' => 1,
        ]);
    }
}
