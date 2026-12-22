<?php

namespace Tests\Unit\Support;

use App\Models\Country;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Team;
use App\Models\User;
use App\Support\StripeInvoiceBillTo;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StripeInvoiceBillToTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_stripe_invoice_bill_to_reads_customer_details_from_the_synced_payload(): void
    {
        Country::query()->updateOrCreate(['id' => 32], ['name' => 'Argentina', 'code' => 'AR']);

        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Local Name',
            'type_id' => 1,
            'status_id' => 1,
            'phone' => '111',
            'email' => 'local@example.com',
        ]);
        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 840,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-1',
            'date' => '2026-11-25',
            'gross_amount' => 10,
            'total_amount' => 10,
            'balance' => 0,
            'status' => 2,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_unit_bill_to',
        ]);
        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_unit_bill_to',
            'raw_payload' => [
                'customer_details' => [
                    'name' => 'Stripe Name',
                    'email' => 'stripe@example.com',
                    'phone' => '+54 11 5555-0000',
                    'tax_exempt' => 'exempt',
                    'address' => [
                        'line1' => 'Av. Stripe 100',
                        'city' => 'CABA',
                        'postal_code' => 'C1000',
                        'country' => 'AR',
                    ],
                    'tax_ids' => [
                        ['value' => '30-11111111-1'],
                    ],
                ],
            ],
        ]);

        $billTo = StripeInvoiceBillTo::forInvoice($invoice->fresh(['enterprise', 'stripeInvoiceSync']));

        $this->assertNotNull($billTo);
        $this->assertSame('Stripe Name', $billTo->name);
        $this->assertSame('30-11111111-1', $billTo->taxId);
        $this->assertSame('Av. Stripe 100', $billTo->address);
        $this->assertSame('CABA C1000', $billTo->localityLine);
        $this->assertSame('Argentina', $billTo->country);
        $this->assertSame('+54 11 5555-0000', $billTo->phone);
        $this->assertSame('stripe@example.com', $billTo->email);
        $this->assertSame(__('tax_status.Exempt from tax'), $billTo->fiscalCondition);
    }
}
