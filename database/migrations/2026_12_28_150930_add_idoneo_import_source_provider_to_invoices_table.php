<?php

use App\Enums\InvoiceSourceProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceSourceProviderCheck(InvoiceSourceProvider::values());

        Schema::table('invoices', function (Blueprint $table)
        {
            $table->dropUnique('invoices_source_provider_reference_unique');
            $table->unique(
                ['team_id', 'source_provider', 'source_reference_id'],
                'invoices_team_source_reference_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table)
        {
            $table->dropUnique('invoices_team_source_reference_unique');
            $table->unique(
                ['source_provider', 'source_reference_id'],
                'invoices_source_provider_reference_unique',
            );
        });

        $this->replaceSourceProviderCheck([
            InvoiceSourceProvider::Manual->value,
            InvoiceSourceProvider::Stripe->value,
            InvoiceSourceProvider::MercadoPago->value,
            InvoiceSourceProvider::Paypal->value,
            InvoiceSourceProvider::Cuentica->value,
        ]);
    }

    /**
     * @param  list<string>  $providers
     */
    private function replaceSourceProviderCheck(array $providers): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $quoted = implode(', ', array_map(
            fn (string $provider): string => "'".str_replace("'", "''", $provider)."'",
            $providers,
        ));

        if ($driver === 'pgsql')
        {
            DB::statement('ALTER TABLE invoices DROP CONSTRAINT IF EXISTS invoices_source_provider_check');
            DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_source_provider_check CHECK (source_provider IN ('.$quoted.'))');

            return;
        }

        if ($driver === 'mysql')
        {
            DB::statement("ALTER TABLE invoices MODIFY source_provider ENUM({$quoted}) NOT NULL DEFAULT 'manual'");

            return;
        }

        Schema::table('invoices', function (Blueprint $table) use ($providers)
        {
            $table->enum('source_provider', $providers)->default('manual')->change();
        });
    }
};
