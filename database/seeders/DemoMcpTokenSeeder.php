<?php

namespace Database\Seeders;

use App\Models\Team;
use App\Support\DemoTeam;
use Illuminate\Database\Seeder;

class DemoMcpTokenSeeder extends Seeder
{
    public function run(): void
    {
        $team = DemoTeam::current()
            ?? Team::withoutGlobalScopes()->where('name', DemoTeam::TEAM_NAME)->orderBy('id')->first();

        if (! $team instanceof Team)
        {
            $this->command?->warn('Demo MCP token skipped: Demo team not found.');

            return;
        }

        $plain = trim((string) config('knowledge.demo_mcp_token', ''));
        $name = (string) config('knowledge.demo_mcp_token_name', 'Cursor MCP');

        if ($plain === '')
        {
            $this->command?->warn('Demo MCP token skipped: DEMO_MCP_TOKEN is empty.');

            return;
        }

        $team->ensureApiToken($name, $plain, '*');

        $this->command?->info('Demo MCP token ensured for team '.$team->id.'.');
    }
}
