<?php

namespace App\Console\Commands;

use App\Enums\InvoiceSourceProvider;
use App\Models\Team;
use App\Services\Import\ImportCredentialService;
use Illuminate\Console\Command;

class CreateImportCredentialCommand extends Command
{
    protected $signature = 'import:create-credential
                            {team_id : Team that owns the imported records}
                            {--name=Importer : Label stored with the credential}';

    protected $description = 'Create a dedicated import credential limited to company, invoice, and contact import endpoints';

    public function handle(ImportCredentialService $credentials): int
    {
        $team = Team::query()->find((int) $this->argument('team_id'));
        if (! $team instanceof Team)
        {
            $this->error('Team not found.');

            return self::FAILURE;
        }

        $created = $credentials->create(
            $team,
            (string) $this->option('name'),
            InvoiceSourceProvider::IdoneoImport->value,
        );

        $this->info('Import credential created. Store the token securely; it is shown once.');
        $this->line('Team ID: '.$team->id);
        $this->line('Source provider: '.$created['credential']->source_provider);
        $this->line('Token: '.$created['plain']);

        return self::SUCCESS;
    }
}
