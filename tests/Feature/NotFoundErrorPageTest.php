<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\Module;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NotFoundErrorPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
    }

    public function test_missing_page_renders_not_found_instead_of_coming_soon(): void
    {
        $this->get('/esta-pagina-no-existe')
            ->assertNotFound()
            ->assertSee('Página No Encontrada', false)
            ->assertSee('page-misc-error.png', false)
            ->assertDontSee('Próximamente', false)
            ->assertDontSee('Estamos trabajando en esta funcionalidad', false)
            ->assertDontSee('page-misc-launching-soon.png', false);
    }

    public function test_client_opening_another_groups_enterprise_sees_not_found(): void
    {
        [$owner, $provider, $client] = $this->providerClientPair();

        $foreignEnterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'type_id' => 1,
            'name' => 'Empresa Ajena',
            'code' => 'AJN001',
            'status_id' => 1,
            'creator_id' => $owner->id,
        ]);

        $this->actingAs($client)
            ->get(route('client.show', $foreignEnterprise->id))
            ->assertNotFound()
            ->assertSee('Página No Encontrada', false)
            ->assertDontSee('Próximamente', false)
            ->assertDontSee('Estamos trabajando en esta funcionalidad', false)
            ->assertDontSee('Empresa Ajena', false);
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: User}
     */
    private function providerClientPair(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $provider = $owner->currentTeam;
        $owner->assignRole('admin');

        Module::query()->firstOrCreate(
            ['key' => 'projects'],
            [
                'name' => 'Projects',
                'icon' => 'layout',
                'description' => 'Test',
                'is_core' => false,
                'status' => 1,
            ],
        );
        $provider->enableModule('projects');

        $client = User::factory()->withPersonalTeam()->create();
        $client->assignRole('admin');
        $client->teams()->attach($provider->id, ['role' => 'client']);
        $client->forceFill(['current_team_id' => $provider->id])->save();

        Contact::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'user_id' => $client->id,
            'email' => $client->email,
            'name' => 'Cliente',
            'surname' => 'Propio',
            'phone' => '34600000111',
            'creator_id' => $owner->id,
            'responsible_id' => $owner->id,
            'status_id' => 1,
            'country' => 724,
            'language' => 'es',
        ]);

        return [
            $owner->fresh(['currentTeam.modules', 'roles']),
            $provider->fresh('modules'),
            $client->fresh(['currentTeam.modules', 'roles', 'teams']),
        ];
    }
}
