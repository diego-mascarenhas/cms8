<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppCalendarDatePickerUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_event_form_renders_kanban_style_date_pickers(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $team->setSetting('business_config', [
            'business_website' => 'https://cliente.test',
        ], [
            'type' => 'json',
            'group' => 'business-config',
        ]);

        $this->actingAs($user)
            ->get(route('app-calendar'))
            ->assertOk()
            ->assertSee('id="event-start-date-settings"', false)
            ->assertSee('id="event-end-date-settings"', false)
            ->assertSee(__('Selecciona una fecha'), false)
            ->assertSee('ti-calendar', false)
            ->assertSee('id="eventMeetRoom"', false)
            ->assertSee('data-meet-base="https://cliente.test/meet"', false)
            ->assertSee('Abrir sala', false);
    }
}
