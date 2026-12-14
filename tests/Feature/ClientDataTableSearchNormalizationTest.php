<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Module;
use App\Models\User;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientDataTableSearchNormalizationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);

        Module::query()->firstOrCreate(
            ['key' => 'contacts'],
            [
                'name' => 'Contacts',
                'icon' => 'users',
                'description' => 'CRM contacts',
                'status' => 1,
            ],
        );

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->user = User::factory()->withPersonalTeam()->create();
        $team = $this->user->ownedTeams()->first();
        $this->user->forceFill(['current_team_id' => $team->id])->save();
        $this->user->assignRole('admin');
        $team->enableModule('contacts');
    }

    public function test_client_datatable_search_matches_spanish_accents_when_query_has_none(): void
    {
        $team = $this->user->currentTeam;

        $matchingId = DB::table('enterprises')->insertGetId([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 2,
            'name' => 'Gestión Fernández SL',
            'code' => 'GF1',
            'creator_id' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('enterprises')->insert([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 2,
            'name' => 'Other Active Client',
            'code' => 'OAC',
            'creator_id' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->clientDataTableUrl('fernandez'));

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('recordsFiltered'));
        $this->assertSame((string) $matchingId, (string) $response->json('data.0.DT_RowId'));
        $this->assertStringNotContainsString('cms7/empresa', (string) $response->json('data.0.action'));
        $this->assertStringNotContainsString('ti-database', (string) $response->json('data.0.action'));
    }

    public function test_client_list_can_filter_archived_enterprises(): void
    {
        $team = $this->user->currentTeam;

        $keeper = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 2,
            'name' => 'DOA',
            'code' => 'cus_keep',
        ]);
        $archived = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 2,
            'name' => 'Estudio Doa',
            'data' => ['merged_into_enterprise_id' => $keeper->id],
        ]);
        $archived->delete();

        $this->actingAs($this->user)
            ->get(route('client-list'))
            ->assertOk()
            ->assertSee('Archivadas');

        $active = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->clientDataTableUrl(''));

        $active->assertOk();
        $activeNames = collect($active->json('data'))->pluck('name')->implode(' ');
        $this->assertStringContainsString('DOA', $activeNames);
        $this->assertStringNotContainsString('Estudio Doa', $activeNames);

        $query = $this->clientDataTableBaseQuery();
        $query['archived'] = 1;
        $archivedResponse = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get(route('client-list').'?'.http_build_query($query));

        $archivedResponse->assertOk();
        $this->assertSame(1, (int) $archivedResponse->json('recordsFiltered'));
        $archivedName = (string) $archivedResponse->json('data.0.name');
        $this->assertStringContainsString('Estudio Doa', $archivedName);
        $this->assertStringContainsString('Fusionada en DOA', $archivedName);

        $this->actingAs($this->user)
            ->get(route('empresas.show', $archived->id))
            ->assertOk()
            ->assertSee('Esta empresa está archivada.')
            ->assertSee('ti-alert-triangle', false)
            ->assertSee('DOA');

        $this->actingAs($this->user)
            ->post(route('client.restore', $archived->id))
            ->assertRedirect(route('empresas.show', $archived->id));

        $this->actingAs($this->user)
            ->get(route('empresas.show', $keeper->id))
            ->assertOk()
            ->assertDontSee('modalArchiveEnterprise', false)
            ->assertSee(route('client.edit', $keeper->id), false);

        $this->actingAs($this->user)
            ->get(route('client.edit', $keeper->id))
            ->assertOk()
            ->assertSee('data-bs-target="#modalArchiveEnterprise"', false)
            ->assertSee(route('client.destroy', $keeper->id), false)
            ->assertSee('Deja de aparecer en el listado.', false);

        $this->actingAs($this->user)
            ->delete(route('client.destroy', $keeper->id), [], ['Accept' => 'text/html'])
            ->assertRedirect(route('client-list'));

        $this->assertNotNull($keeper->fresh()->deleted_at);

        $jsonTarget = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 2,
            'name' => 'JSON Co',
        ]);

        $this->actingAs($this->user)
            ->deleteJson(route('client.destroy', $jsonTarget->id))
            ->assertOk()
            ->assertJsonPath('success', 'The record has been deleted.');

        $this->assertNotNull($jsonTarget->fresh()->deleted_at);

        $this->assertNull($archived->fresh()->deleted_at);
    }

    private function clientDataTableUrl(string $searchValue): string
    {
        $query = $this->clientDataTableBaseQuery();
        $query['search'] = ['value' => $searchValue, 'regex' => 'false'];

        return route('client-list').'?'.http_build_query($query);
    }

    /**
     * @return array<string, mixed>
     */
    private function clientDataTableBaseQuery(): array
    {
        $columns = [];
        foreach ($this->clientDataTableColumnDefinitions() as $def)
        {
            $columns[] = array_merge($def, [
                'search' => ['value' => '', 'regex' => 'false'],
            ]);
        }

        return [
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'search' => ['value' => '', 'regex' => 'false'],
            'order' => [['column' => 1, 'dir' => 'asc']],
            'columns' => $columns,
        ];
    }

    /**
     * @return array<int, array{data: string, name: string, searchable: string, orderable: string}>
     */
    private function clientDataTableColumnDefinitions(): array
    {
        return [
            ['data' => 'id', 'name' => 'id', 'searchable' => 'false', 'orderable' => 'true'],
            ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'sources', 'name' => 'sources', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'responsible_name', 'name' => 'responsible_name', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'status_id', 'name' => 'status_id', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'action', 'name' => 'action', 'searchable' => 'false', 'orderable' => 'false'],
        ];
    }
}
