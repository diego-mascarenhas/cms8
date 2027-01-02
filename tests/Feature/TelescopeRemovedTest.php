<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TelescopeRemovedTest extends TestCase
{
    use RefreshDatabase;

    public function test_telescope_package_and_dashboard_are_gone(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);

        $this->assertIsArray($composer);
        $this->assertArrayNotHasKey('laravel/telescope', $composer['require'] ?? []);
        $this->assertArrayNotHasKey('laravel/telescope', $composer['require-dev'] ?? []);
        $this->assertFalse(class_exists(\Laravel\Telescope\Telescope::class));
        $this->assertFalse(class_exists(\App\Providers\TelescopeServiceProvider::class));
        $this->assertFileDoesNotExist(database_path('migrations/2018_08_08_100000_create_telescope_entries_table.php'));
        $this->assertFileDoesNotExist(database_path('migrations/2027_01_02_000002_drop_telescope_tables.php'));
        $this->assertFalse(Schema::hasTable('telescope_entries'));
        $this->assertFalse(Schema::hasTable('telescope_entries_tags'));
        $this->assertFalse(Schema::hasTable('telescope_monitoring'));
        $this->get('/telescope')->assertNotFound();
    }
}
