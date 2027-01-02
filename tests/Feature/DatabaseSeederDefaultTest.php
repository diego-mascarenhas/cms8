<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Module;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederDefaultTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_seed_creates_demo_team_users_and_enables_all_modules(): void
    {
        $this->seed(DatabaseSeeder::class);

        $team = Team::query()->where('name', 'Demo')->orderBy('id')->first();
        $this->assertNotNull($team);
        $this->assertSame('Demo', $team->name);

        $this->assertTrue(User::query()->where('email', 'admin@growhit.net')->exists());
        $this->assertTrue(User::query()->where('email', 'victor@machbel.com')->exists());
        $this->assertTrue(User::query()->where('email', 'diego.mascarenhas@icloud.com')->exists());
        $this->assertTrue(User::query()->where('email', 'sarah.johnson@growhit.net')->exists());
        $this->assertTrue(User::query()->where('email', 'client@growhit.net')->exists());
        $this->assertTrue(User::query()->where('email', 'collaborator@growhit.net')->exists());
        $this->assertTrue(User::query()->where('email', 'demo-admin1@growhit.net')->exists());
        $this->assertTrue(User::query()->where('email', 'owner.estudionorte@demo.com')->exists());

        $this->assertFalse(User::query()->where('email', 'admin@humano.app')->exists());
        $this->assertFalse(User::query()->where('email', 'admin@growhit.app')->exists());
        $this->assertFalse(User::query()->where('email', 'sarah.johnson@humano.app')->exists());
        $this->assertFalse(User::query()->where('email', 'owner.estudionorte@demo.growhit.net')->exists());
        $this->assertFalse(User::query()->where('email', 'martin.acosta@casalitoral.demo')->exists());
        $this->assertFalse(User::query()->where('email', 'fernando@revisionalpha.com')->exists());
        $this->assertFalse(User::query()->where('email', 'javier@humano.app')->exists());
        $this->assertFalse(Team::query()->where('name', "Humano's Team")->exists());
        $this->assertFalse(Team::query()->where('name', "REVISION ALPHA's Team")->exists());

        $this->assertSame(
            0,
            Invoice::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->where('number', 'like', 'HIST-%')
                ->count(),
        );

        $moduleKeys = Module::query()->orderBy('id')->pluck('key');
        $this->assertGreaterThan(0, $moduleKeys->count());

        foreach ($moduleKeys as $moduleKey)
        {
            $this->assertTrue(
                $team->fresh()->hasModule($moduleKey),
                "Demo team is missing module {$moduleKey}",
            );
        }
    }
}
