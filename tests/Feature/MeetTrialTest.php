<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetTrialTest extends TestCase
{
    use RefreshDatabase;

    public function test_cms_meet_url_redirects_to_the_business_site(): void
    {
        $user = $this->businessUser('https://cliente.test');

        $this->actingAs($user)
            ->get(route('meet.trial'))
            ->assertRedirect('https://cliente.test/meet');
    }

    public function test_custom_room_slug_is_canonicalized_on_the_business_site(): void
    {
        $user = $this->businessUser('cliente.test/nosotros');

        $this->actingAs($user)
            ->get(route('meet.trial', ['room' => 'Sala-Equipo', 'nombre' => 'Ana']))
            ->assertRedirect('https://cliente.test/meet/sala-equipo?nombre=Ana');
    }

    public function test_unsafe_room_slug_falls_back_to_the_business_room(): void
    {
        $user = $this->businessUser('https://cliente.test');

        $this->actingAs($user)
            ->get('/meet/'.rawurlencode('sala privada'))
            ->assertRedirect('https://cliente.test/meet');

        $this->actingAs($user)
            ->get('/meet/ab')
            ->assertRedirect('https://cliente.test/meet');
    }

    public function test_a_team_without_a_website_has_no_meet_redirect(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        $this->actingAs($user)
            ->get(route('meet.trial'))
            ->assertNotFound();
    }

    private function businessUser(string $website): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->currentTeam->setSetting('business_config', [
            'business_website' => $website,
        ], [
            'type' => 'json',
            'group' => 'business-config',
        ]);

        return $user->refresh();
    }
}
