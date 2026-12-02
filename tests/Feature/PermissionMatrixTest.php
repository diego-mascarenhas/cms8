<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use App\Services\AuthorizationMatrixService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    private function actingTeamManager(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $team = Team::factory()->create(['user_id' => $admin->id]);
        $admin->teams()->attach($team->id, ['role' => 'admin']);
        $admin->forceFill(['current_team_id' => $team->id])->save();

        $client = User::factory()->create(['name' => 'Client Probe', 'email' => 'client-probe@example.com']);
        $client->assignRole('client');
        $client->teams()->attach($team->id, ['role' => 'client']);

        return [$admin, $client, $team];
    }

    public function test_permissions_page_requires_team_manager(): void
    {
        [, $client] = $this->actingTeamManager();
        $client->forceFill(['current_team_id' => $client->teams()->first()->id])->save();
        $client->unsetRelation('currentTeam');

        $this->assertFalse($client->fresh()->canManageTeam($client->fresh()->currentTeam));

        $this->actingAs($client->fresh())
            ->getJson(route('permissions.index'))
            ->assertForbidden();
    }

    public function test_permissions_page_shows_role_rows_not_every_user(): void
    {
        [$admin, $client] = $this->actingTeamManager();

        $response = $this->actingAs($admin)->get(route('permissions.index'));

        $response->assertOk();
        $response->assertSee(__('Permissions'), false);
        $response->assertSee('Contact::viewAny', false);
        $response->assertSee('perfiles de rol', false);
        $response->assertDontSee($client->email, false);
        $response->assertDontSee('name="per_page"', false);
    }

    public function test_user_search_shows_only_matching_user(): void
    {
        [$admin, $client] = $this->actingTeamManager();

        $response = $this->actingAs($admin)->get(route('permissions.index', [
            'q' => 'client-probe@example.com',
        ]));

        $response->assertOk();
        $response->assertSee($client->name, false);
        $response->assertSee($client->email, false);
        $response->assertDontSee($admin->email, false);
    }

    public function test_tools_staff_view_marks_admin_tools_allowed(): void
    {
        [$admin] = $this->actingTeamManager();

        $response = $this->actingAs($admin)->get(route('permissions.index', ['view' => 'tools_staff']));

        $response->assertOk();
        $response->assertSee('search_contacts', false);
        $response->assertSee('get_account_report', false);
    }

    public function test_matrix_service_differentiates_staff_and_whatsapp_customer(): void
    {
        [$admin, , $team] = $this->actingTeamManager();

        $matrix = app(AuthorizationMatrixService::class)->forTeam($team, 'all');
        $row = collect($matrix['users'])->first(
            fn (array $row) => in_array('admin', $row['spatie_roles'], true),
        );

        $this->assertNotNull($row);
        $this->assertSame('role', $row['row_type']);
        $this->assertTrue($row['has_full_tool_access']);
        $this->assertTrue($row['tools_staff']['get_account_report']['allowed']);
        $this->assertFalse($row['tools_whatsapp_customer']['get_account_report']['allowed']);
        $this->assertTrue($row['tools_catalog']['list_product_catalog']['allowed']);
        $this->assertFalse($row['tools_catalog']['get_account_report']['allowed']);
        $this->assertTrue($row['policies']['contact.viewAny']['allowed']);
    }

    public function test_api_permissions_requires_auth(): void
    {
        $this->getJson('/api/permissions')->assertUnauthorized();
    }

    public function test_api_permissions_returns_matrix_for_manager(): void
    {
        [$admin, , $team] = $this->actingTeamManager();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/permissions');

        $response->assertOk();
        $response->assertJsonPath('team.id', $team->id);
        $response->assertJsonPath('meta.scope', 'roles');
        $response->assertJsonStructure([
            'team' => ['id', 'name'],
            'legend' => ['surfaces', 'rule_types'],
            'policy_columns',
            'tool_columns',
            'users',
            'meta' => ['scope', 'q', 'role_count', 'user_matches'],
        ]);
    }

    public function test_role_matrix_collapses_duplicate_clients(): void
    {
        [$admin, , $team] = $this->actingTeamManager();

        for ($i = 0; $i < 5; $i++)
        {
            $member = User::factory()->create(['name' => 'Member '.$i]);
            $member->assignRole('client');
            $member->teams()->attach($team->id, ['role' => 'client']);
        }

        $matrix = app(AuthorizationMatrixService::class)->forTeam($team, 'policies');

        $this->assertSame('roles', $matrix['meta']['scope']);
        $this->assertLessThanOrEqual(3, $matrix['meta']['role_count']);
        $clientRow = collect($matrix['users'])->first(
            fn (array $row) => ($row['team_pivot_role'] ?? null) === 'client',
        );
        $this->assertNotNull($clientRow);
        $this->assertGreaterThanOrEqual(6, $clientRow['member_count']);
    }

    public function test_csv_export_downloads(): void
    {
        [$admin] = $this->actingTeamManager();

        $this->actingAs($admin)
            ->get(route('permissions.export', ['view' => 'policies']))
            ->assertOk()
            ->assertHeader('content-disposition');
    }
}
