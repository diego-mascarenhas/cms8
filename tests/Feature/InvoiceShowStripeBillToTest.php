<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Enterprise;
use App\Models\EnterpriseBillingAddress;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTaxStatusTypeSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceShowStripeBillToTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            EnterpriseTaxStatusTypeSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_stripe_invoice_show_uses_stripe_bill_to_details(): void
    {
        [$user, $invoice] = $this->stripeInvoiceWithLocalAndStripeDetails();

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('Respuestos AV', false)
            ->assertSee('Argentina', false)
            ->assertSee('+54 9 11 5735-9506', false)
            ->assertSee('repuestosavcaseros@gmail.com', false)
            ->assertSee('30-7183017-49', false)
            ->assertSee('Exento de impuestos', false)
            ->assertDontSee('Marcelo T. de Alvear 2699', false)
            ->assertDontSee('Caseros B1678CIA', false)
            ->assertDontSee('4750-4640', false)
            ->assertDontSee('info@gustavobertani.com.ar', false)
            ->assertDontSee('Respuesto AV S:R:L.', false);
    }

    public function test_manual_invoice_show_keeps_local_bill_to_details(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Manual',
            'type_id' => 1,
            'status_id' => 1,
            'address' => 'Calle Local 1',
            'locality' => 'Madrid',
            'postal_code' => '28001',
            'phone' => '600111222',
            'email' => 'local@example.com',
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'MAN-0001',
            'date' => now()->toDateString(),
            'gross_amount' => 10,
            'total_amount' => 10,
            'balance' => 10,
            'status' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('Cliente Manual', false)
            ->assertSee('Calle Local 1', false)
            ->assertSee('Madrid 28001', false)
            ->assertSee('600111222', false)
            ->assertSee('local@example.com', false);
    }

    /**
     * @return array{0: User, 1: Invoice}
     */
    private function stripeInvoiceWithLocalAndStripeDetails(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        Country::query()->updateOrCreate(['id' => 32], ['name' => 'Argentina', 'code' => 'AR']);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Repuestos Avenida',
            'type_id' => 1,
            'status_id' => 1,
            'address' => 'Marcelo T. de Alvear 2699',
            'locality' => 'Caseros',
            'postal_code' => 'B1678CIA',
            'phone' => '4750-4640',
            'email' => 'info@gustavobertani.com.ar',
        ]);

        EnterpriseBillingAddress::query()->create([
            'enterprise_id' => $enterprise->id,
            'name' => 'Respuesto AV S:R:L.',
            'identification_number' => '30718301749',
            'tax_status_type_id' => 1,
            'address' => 'Marcelo T. de Alvear 2699',
            'locality' => 'Caseros',
            'postal_code' => 'B1678CIA',
            'status' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 840,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-1299',
            'date' => '2026-11-25',
            'gross_amount' => 87.64,
            'total_amount' => 87.64,
            'balance' => 0,
            'status' => 2,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_bill_to_stripe',
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_bill_to_stripe',
            'customer_name' => 'Respuestos AV',
            'customer_email' => 'repuestosavcaseros@gmail.com',
            'customer_tax_id' => '30-7183017-49',
            'customer_address_country' => 'AR',
            'raw_payload' => [
                'customer_name' => 'Respuestos AV',
                'customer_email' => 'repuestosavcaseros@gmail.com',
                'customer_phone' => '+54 9 11 5735-9506',
                'customer_tax_exempt' => 'exempt',
                'customer_address' => [
                    'country' => 'AR',
                ],
                'customer_tax_ids' => [
                    ['type' => 'ar_cuit', 'value' => '30-7183017-49'],
                ],
            ],
        ]);

        return [$user, $invoice];
    }
}
