<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactWeeklyAvailabilitySlot;
use App\Models\Module;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContactWeeklyAvailabilityHoursTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Module::query()->firstOrCreate(
            ['key' => 'contacts'],
            [
                'name' => 'Contacts',
                'icon' => 'users',
                'description' => 'CRM contacts',
                'status' => 1,
            ],
        );
    }

    public function test_contact_availability_tab_shows_weekday_bands(): void
    {
        [$admin, $contact] = $this->adminContact();

        $html = $this->actingAs($admin)
            ->get(route('contact.show', $contact->id))
            ->assertOk()
            ->assertSee('Franjas horarias', false)
            ->assertSee('ti ti-plus me-1', false)
            ->assertSee('ti ti-trash me-1', false)
            ->assertSee('Agregar franja', false)
            ->assertSee('availability-day-slots', false)
            ->assertSee('card-header d-flex align-items-center justify-content-between', false)
            ->assertSee('09:00–18:00', false)
            ->getContent();

        $this->assertTrue(strpos($html, 'Fechas específicas de no disponibilidad') < strpos($html, 'Franjas horarias'));
    }

    public function test_a_day_can_store_several_bands(): void
    {
        [$admin, $contact] = $this->adminContact();
        $weekly = $contact->weeklyAvailability()->create([
            'team_id' => $contact->team_id,
            'monday' => true,
            'tuesday' => true,
            'wednesday' => true,
            'thursday' => true,
            'friday' => true,
            'saturday' => false,
            'sunday' => false,
        ]);

        $this->actingAs($admin)
            ->postJson(route('collaborator.absences.update-weekly', $contact->id), [
                'monday' => true,
                'tuesday' => true,
                'wednesday' => true,
                'thursday' => true,
                'friday' => true,
                'saturday' => false,
                'sunday' => false,
                'slots' => [
                    ['weekday' => 'monday', 'start_time' => '09:00', 'end_time' => '13:00'],
                    ['weekday' => 'monday', 'start_time' => '18:00', 'end_time' => '20:00'],
                    ['weekday' => 'tuesday', 'start_time' => '10:00', 'end_time' => '16:30'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertSame(3, ContactWeeklyAvailabilitySlot::withoutGlobalScope('team')->where('contact_weekly_availability_id', $weekly->id)->count());
        $this->assertTrue($weekly->fresh()->load('slots')->covers('monday', '18:30', '19:30'));
        $this->assertFalse($weekly->fresh()->load('slots')->covers('monday', '14:00', '15:00'));

        $this->actingAs($admin)
            ->get(route('contact.show', $contact->id))
            ->assertOk()
            ->assertSee('09:00–13:00, 18:00–20:00', false)
            ->assertSee('10:00–16:30', false);
    }

    public function test_overlapping_bands_on_the_same_day_are_rejected(): void
    {
        [$admin, $contact] = $this->adminContact();

        $this->actingAs($admin)
            ->postJson(route('collaborator.absences.update-weekly', $contact->id), [
                'monday' => true,
                'tuesday' => true,
                'wednesday' => true,
                'thursday' => true,
                'friday' => true,
                'saturday' => false,
                'sunday' => false,
                'slots' => [
                    ['weekday' => 'monday', 'start_time' => '09:00', 'end_time' => '13:00'],
                    ['weekday' => 'monday', 'start_time' => '12:00', 'end_time' => '15:00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('slots.1.start_time');
    }

    /**
     * @return array{0: User, 1: Contact}
     */
    private function adminContact(): array
    {
        $admin = User::factory()->withPersonalTeam()->create();
        $admin->assignRole('admin');
        $team = $admin->ownedTeams()->first();
        $team->enableModule('contacts');
        $admin->forceFill(['current_team_id' => $team->id])->save();

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Cliente',
            'email' => 'cliente@example.com',
            'creator_id' => $admin->id,
            'responsible_id' => $admin->id,
            'status_id' => 1,
        ]);

        return [$admin, $contact];
    }
}
