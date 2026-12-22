<?php

namespace Tests\Feature\Api;

use App\Models\Currency;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceApiDeletedInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            CurrencySeeder::class,
            InvoiceTypeSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_invoice_api_hides_deleted_invoices(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $eur = Currency::query()->where('code', 'EUR')->firstOrFail();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Norte Studio',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $deleted = Invoice::query()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'operation' => 'sell',
            'number' => 'STR-DELETED-API',
            'date' => '2026-11-16',
            'gross_amount' => 416.68,
            'total_amount' => 416.68,
            'balance' => 416.68,
            'status' => 9,
            'type_id' => 1,
            'currency_id' => $eur->id,
        ]);
        $deleted->delete();

        $token = $user->createToken('invoice-api-deleted')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/invoices?search=STR-DELETED-API')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/invoices/'.$deleted->id)
            ->assertNotFound()
            ->assertJsonPath('message', 'Invoice not found');
    }
}
