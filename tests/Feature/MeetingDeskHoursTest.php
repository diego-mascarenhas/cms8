<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactWeeklyAvailabilitySlot;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MeetingDeskHoursTest extends TestCase
{
    use RefreshDatabase;

    private const DESK = '/api/growhit-game/meetings/desk';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            ContactStatusSeeder::class,
            CountrySeeder::class,
            LanguageSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_the_host_can_save_weekday_bands_from_the_desk(): void
    {
        $user = $this->manager();
        $host = $this->contact($user, 'Anfitrion', 'host@example.test');
        $host->forceFill(['user_id' => $user->id])->save();

        $this->postJson(self::DESK, $this->scope($user) + $this->hoursPayload([
            ['weekday' => 'monday', 'start_time' => '09:00', 'end_time' => '13:00'],
            ['weekday' => 'monday', 'start_time' => '18:00', 'end_time' => '20:00'],
            ['weekday' => 'tuesday', 'start_time' => '10:00', 'end_time' => '16:00'],
        ]))
            ->assertOk()
            ->assertJsonPath('weekdays.monday', true)
            ->assertJsonPath('weekdays.wednesday', false)
            ->assertJsonFragment(['weekday' => 'monday', 'start_time' => '09:00', 'end_time' => '13:00'])
            ->assertJsonFragment(['weekday' => 'monday', 'start_time' => '18:00', 'end_time' => '20:00'])
            ->assertJsonFragment(['weekday' => 'tuesday', 'start_time' => '10:00', 'end_time' => '16:00']);

        $this->assertSame(3, ContactWeeklyAvailabilitySlot::withoutGlobalScope('team')->count());

        $this->getJson(self::DESK.'?'.$this->query($user))
            ->assertOk()
            ->assertJsonPath('availability.weekdays.wednesday', false)
            ->assertJsonFragment(['weekday' => 'monday', 'start_time' => '18:00', 'end_time' => '20:00']);
    }

    public function test_saving_hours_links_or_creates_the_host_contact(): void
    {
        $user = $this->manager();

        $this->postJson(self::DESK, $this->scope($user) + $this->hoursPayload([
            ['weekday' => 'monday', 'start_time' => '09:00', 'end_time' => '18:00'],
        ]))->assertOk();

        $this->assertDatabaseHas('contacts', [
            'team_id' => $user->current_team_id,
            'user_id' => $user->id,
            'email' => $user->email,
        ]);
    }

    public function test_overlapping_host_bands_are_rejected(): void
    {
        $user = $this->manager();

        $this->postJson(self::DESK, $this->scope($user) + $this->hoursPayload([
            ['weekday' => 'monday', 'start_time' => '09:00', 'end_time' => '13:00'],
            ['weekday' => 'monday', 'start_time' => '12:00', 'end_time' => '15:00'],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('slots.1.start_time');
    }

    /**
     * @param  list<array{weekday: string, start_time: string, end_time: string}>  $slots
     * @return array<string, mixed>
     */
    private function hoursPayload(array $slots): array
    {
        return [
            'action' => 'hours',
            'monday' => true,
            'tuesday' => true,
            'wednesday' => false,
            'thursday' => true,
            'friday' => true,
            'saturday' => false,
            'sunday' => false,
            'slots' => $slots,
        ];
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
