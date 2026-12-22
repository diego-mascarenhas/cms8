<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\User;
use App\Services\Stripe\CustomerPaymentMethodReader;
use App\Services\Stripe\SubscriptionScheduleReader;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceCreditedStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(CustomerPaymentMethodReader::class)->shouldReceive('forCustomer')->andReturnNull();
        $this->mock(SubscriptionScheduleReader::class)->shouldReceive('upcomingForCustomer')->andReturn(collect());

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_overdue_invoice_with_full_credit_note_is_not_shown_as_vencida(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $owner->assignRole('admin');
        $team = $owner->ownedTeams()->first();
        $owner->forceFill(['current_team_id' => $team->id])->save();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Gabriel Meoli',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-1293',
            'date' => '2026-11-22',
            'due_date' => '2026-12-02',
            'gross_amount' => 24,
            'discount' => 0,
            'total_amount' => 24,
            'balance' => 24,
            'status' => 1,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_0005_1293',
        ]);

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 2,
            'operation' => 'sell',
            'number' => 'CN-0005-0036',
            'date' => '2026-12-11',
            'due_date' => null,
            'gross_amount' => 24,
            'discount' => 0,
            'total_amount' => 24,
            'balance' => 0,
            'status' => 4,
            'source_provider' => 'stripe',
            'source_reference_id' => 'cn_0005_0036',
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'cn_0005_0036',
            'number' => 'CN-STRIPE-36',
            'status' => 'issued',
            'currency' => 'eur',
            'paid' => true,
            'raw_payload' => [
                'id' => 'cn_0005_0036',
                'invoice' => 'in_0005_1293',
            ],
        ]);

        $this->actingAs($owner)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('Bonificada (Nota de Crédito)', false)
            ->assertDontSee('Vencida', false)
            ->assertDontSee('Registrar pago', false)
            ->assertSee('CN-0005-0036', false);

        $invoice->refresh();
        $this->assertSame(6, (int) $invoice->status);
        $this->assertSame(0.0, (float) $invoice->balance);

        $this->actingAs($owner)
            ->get(route('client.show', $enterprise->id))
            ->assertOk()
            ->assertSee('0005-1293', false)
            ->assertSee('Bonificada (Nota de Crédito)', false);
    }
}
