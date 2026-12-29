<?php

namespace Database\Factories;

use App\Enums\InvoiceSourceProvider;
use App\Models\ImportCredential;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportCredential>
 */
class ImportCredentialFactory extends Factory
{
    protected $model = ImportCredential::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => 'Importer',
            'source_provider' => InvoiceSourceProvider::IdoneoImport->value,
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'last_used_at' => null,
            'revoked_at' => null,
        ];
    }

    public function revoked(): static
    {
        return $this->state(fn (): array => [
            'revoked_at' => now(),
        ]);
    }
}
