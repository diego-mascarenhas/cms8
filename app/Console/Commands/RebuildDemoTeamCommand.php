<?php

namespace App\Console\Commands;

use Database\Seeders\CasaLitoralDemoSeeder;
use Illuminate\Console\Command;

class RebuildDemoTeamCommand extends Command
{
    protected $signature = 'demo:rebuild';

    protected $description = 'Replace the Demo team content with the Casa Litoral company demo';

    public function handle(): int
    {
        $this->info('Rebuilding Demo team as Casa Litoral...');
        $this->call('db:seed', [
            '--class' => CasaLitoralDemoSeeder::class,
            '--force' => true,
        ]);

        return self::SUCCESS;
    }
}
