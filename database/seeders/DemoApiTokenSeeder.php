<?php

namespace Database\Seeders;

use App\Models\Team;
use App\Support\DemoTeam;
use Illuminate\Database\Seeder;

class DemoApiTokenSeeder extends Seeder
{
    public const LEGACY_TOKEN_NAME = 'Cursor MCP';

    public function run(): void
    {
        $team = DemoTeam::current()
            ?? Team::withoutGlobalScopes()->where('name', DemoTeam::TEAM_NAME)->orderBy('id')->first();

        if (! $team instanceof Team)
        {
            $this->command?->warn('Demo API token skipped: Demo team not found.');

            return;
        }

        $plain = trim((string) config('humano_demo.api_token', ''));
        $name = (string) config('humano_demo.api_token_name', 'Demo API');

        if ($plain === '')
        {
            $this->command?->warn('Demo API token skipped: DEMO_API_TOKEN is empty.');

            return;
        }

        $this->renameLegacyToken($team, $name);
        $team->ensureApiToken($name, $plain, '*');

        $this->command?->info('Demo API token ensured for team '.$team->id.'.');
    }

    private function renameLegacyToken(Team $team, string $name): void
    {
        $tokens = $team->getApiTokens();
        $hasCurrent = false;
        $legacyIndex = null;

        foreach ($tokens as $index => $token)
        {
            if (($token['name'] ?? null) === $name)
            {
                $hasCurrent = true;
            }

            if (($token['name'] ?? null) === self::LEGACY_TOKEN_NAME)
            {
                $legacyIndex = $index;
            }
        }

        if ($legacyIndex === null)
        {
            return;
        }

        if ($hasCurrent)
        {
            unset($tokens[$legacyIndex]);
            $team->persistApiTokens(array_values($tokens));

            return;
        }

        $tokens[$legacyIndex]['name'] = $name;
        $team->persistApiTokens($tokens);
    }
}
