<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DataTablesProcessingOverlayTest extends TestCase
{
    use RefreshDatabase;

    public function test_processing_overlay_css_hides_the_table_behind_it(): void
    {
        $css = file_get_contents(public_path('assets/css/custom.css'));

        $this->assertNotFalse($css);
        $this->assertMatchesRegularExpression(
            '/div\.dataTables_processing\s*\{[^}]*background-color:\s*#fff;/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/div\.dataTables_processing\s*\{[^}]*z-index:\s*3;/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/html\.dark-style div\.dataTables_processing\s*\{[^}]*background-color:\s*#2f3349;/s',
            $css,
        );
    }

    public function test_invoice_list_loads_the_updated_processing_overlay_stylesheet(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();
        $user->assignRole('admin');

        $this->actingAs($user)
            ->get(route('invoice.index'))
            ->assertOk()
            ->assertSee('assets/css/custom.css?v=20261222a', false);
    }
}
