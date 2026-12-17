<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Notifications\GrowhitGameAccess;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class GrowhitGameLeadUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_game_lead_email_uses_the_request_game_origin(): void
    {
        Notification::fake();
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        config([
            'growhit.lead_team_id' => Team::factory()->create()->id,
            'growhit.game_url' => 'https://play.growhit.net',
        ]);

        $this->postJson('/api/auth/game-lead', [
            'email' => 'player@example.com',
            'game_url' => 'http://localhost:3000',
        ])->assertStatus(202);

        Notification::assertSentOnDemand(GrowhitGameAccess::class, function (GrowhitGameAccess $notice)
        {
            $this->assertStringStartsWith('http://localhost:3000/?registro=', $notice->link);

            return true;
        });
    }
}
