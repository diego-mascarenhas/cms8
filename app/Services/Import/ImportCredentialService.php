<?php

namespace App\Services\Import;

use App\Enums\InvoiceSourceProvider;
use App\Models\ImportCredential;
use App\Models\Team;

class ImportCredentialService
{
    /**
     * @return array{credential: ImportCredential, plain: string}
     */
    public function create(Team $team, string $name, ?string $sourceProvider = null): array
    {
        $plain = bin2hex(random_bytes(32));
        $provider = $sourceProvider ?: (string) config('import.source_provider', InvoiceSourceProvider::IdoneoImport->value);

        $credential = ImportCredential::query()->create([
            'team_id' => $team->id,
            'name' => $name !== '' ? $name : 'Importer',
            'source_provider' => $provider,
            'token_hash' => hash('sha256', $plain),
        ]);

        return [
            'credential' => $credential,
            'plain' => $plain,
        ];
    }

    public function findActiveByPlainToken(?string $plain): ?ImportCredential
    {
        $plain = trim((string) $plain);
        if ($plain === '')
        {
            return null;
        }

        return ImportCredential::query()
            ->active()
            ->where('token_hash', hash('sha256', $plain))
            ->with('team')
            ->first();
    }

    public function touch(ImportCredential $credential): void
    {
        $credential->forceFill(['last_used_at' => now()])->save();
    }

    public function revoke(ImportCredential $credential): void
    {
        if ($credential->isRevoked())
        {
            return;
        }

        $credential->forceFill(['revoked_at' => now()])->save();
    }
}
