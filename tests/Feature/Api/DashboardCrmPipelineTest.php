<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\Opportunity;
use App\Models\OpportunityStage;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\OpportunityStageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardCrmPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_crm_dashboard_counts_open_opportunities_only(): void
    {
        $this->seed([
            OpportunityStageSeeder::class,
            ContactStatusSeeder::class,
            CountrySeeder::class,
            LanguageSeeder::class,
        ]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id, 'personal_team' => false]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $openStage = OpportunityStage::query()->where('slug', 'proposal')->firstOrFail();
        $wonStage = OpportunityStage::query()->where('slug', 'won')->firstOrFail();
        $lostStage = OpportunityStage::query()->where('slug', 'lost')->firstOrFail();

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'language' => 'es',
            'country' => 724,
        ]);

        Opportunity::query()->create([
            'team_id' => $team->id,
            'contact_id' => $contact->id,
            'responsible_id' => $user->id,
            'opportunity_stage_id' => $openStage->id,
            'name' => 'Abierta',
            'opened_at' => now()->toDateString(),
            'closed_at' => null,
            'won_project_id' => null,
        ]);
        Opportunity::query()->create([
            'team_id' => $team->id,
            'contact_id' => $contact->id,
            'responsible_id' => $user->id,
            'opportunity_stage_id' => $wonStage->id,
            'name' => 'Ganada',
            'opened_at' => now()->toDateString(),
            'closed_at' => now(),
        ]);
        Opportunity::query()->create([
            'team_id' => $team->id,
            'contact_id' => $contact->id,
            'responsible_id' => $user->id,
            'opportunity_stage_id' => $lostStage->id,
            'name' => 'Perdida',
            'opened_at' => now()->toDateString(),
            'closed_at' => now(),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.opportunities', 1);
    }
}
