<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoicePaymentRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_team_owner_can_register_payment_from_invoice_show(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $this->seed([\Database\Seeders\PaymentTypeSeeder::class]);

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'cash-ars',
            'name' => 'Efectivo',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-001',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => 2,
        ]);

        $this->actingAs($user)
            ->post(route('invoice.payments.store', $invoice), [
                'amount' => 100,
                'date' => now()->toDateString(),
                'account_id' => $account->id,
                'type_id' => 1,
            ])
            ->assertRedirect(route('invoice.show', $invoice->id))
            ->assertSessionHas('success');

        $invoice->refresh();

        $this->assertSame(0.0, (float) $invoice->balance);
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->id,
            'amount' => 100,
            'account_id' => $account->id,
        ]);
    }

    public function test_team_admin_can_register_payment_from_invoice_show(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $owner->assignRole('admin');
        $team = $owner->ownedTeams()->first();

        $member = User::factory()->create();
        $member->assignRole('admin');
        $team->users()->attach($member, ['role' => 'admin']);
        $member->forceFill(['current_team_id' => $team->id])->save();

        $this->seed([\Database\Seeders\PaymentTypeSeeder::class]);

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'cash-ars',
            'name' => 'Efectivo',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-002',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 50,
            'discount' => 0,
            'total_amount' => 50,
            'balance' => 50,
            'status' => 2,
        ]);

        $this->actingAs($member)
            ->post(route('invoice.payments.store', $invoice), [
                'amount' => 50,
                'date' => now()->toDateString(),
                'account_id' => $account->id,
                'type_id' => 1,
            ])
            ->assertRedirect(route('invoice.show', $invoice->id))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->id,
            'amount' => 50,
        ]);
    }

    public function test_collaborator_cannot_register_payment_from_invoice_show(): void
    {
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);

        $owner = User::factory()->withPersonalTeam()->create();
        $owner->assignRole('admin');
        $team = $owner->ownedTeams()->first();

        $member = User::factory()->create();
        $member->assignRole('collaborator');
        $team->users()->attach($member, ['role' => 'collaborator']);
        $member->forceFill(['current_team_id' => $team->id])->save();

        $this->seed([\Database\Seeders\PaymentTypeSeeder::class]);

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'cash-ars',
            'name' => 'Efectivo',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-002-C',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 50,
            'discount' => 0,
            'total_amount' => 50,
            'balance' => 50,
            'status' => 2,
        ]);

        $this->actingAs($member)
            ->from(route('invoice.show', $invoice->id))
            ->post(route('invoice.payments.store', $invoice), [
                'amount' => 50,
                'date' => now()->toDateString(),
                'account_id' => $account->id,
                'type_id' => 1,
            ])
            ->assertRedirect('/misc-not-authorized');

        $this->assertDatabaseMissing('payments', [
            'invoice_id' => $invoice->id,
            'amount' => 50,
        ]);
    }

    public function test_invoice_show_displays_payment_forms_for_team_owner_and_admin(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $owner->assignRole('admin');
        $team = $owner->ownedTeams()->first();

        $owner->forceFill(['current_team_id' => $team->id])->save();

        $this->seed([\Database\Seeders\PaymentTypeSeeder::class]);

        PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'cash-ars',
            'name' => 'Efectivo',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-003',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 80,
            'discount' => 0,
            'total_amount' => 80,
            'balance' => 80,
            'status' => 2,
        ]);

        $member = User::factory()->create();
        $member->assignRole('admin');
        $team->users()->attach($member, ['role' => 'admin']);
        $member->forceFill(['current_team_id' => $team->id])->save();

        $this->actingAs($owner)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee(__('invoice_payment.register_title'), false)
            ->assertSee('id="account_id"', false);

        $this->actingAs($member)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee(__('invoice_payment.register_title'), false)
            ->assertSee('id="account_id"', false);
    }

    public function test_invoice_show_hides_electronic_payment_form_when_balance_is_zero(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $owner->assignRole('admin');
        $team = $owner->ownedTeams()->first();
        $owner->forceFill(['current_team_id' => $team->id])->save();

        PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'bank-eur',
            'name' => 'Caja Rural',
            'symbol' => '€',
            'currency_id' => 978,
            'status' => 1,
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-004',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 0,
            'status' => 2,
        ]);

        $this->actingAs($owner)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertDontSee(__('invoice_payment.register_title'), false)
            ->assertDontSee(__('invoice_payment.electronic_title'), false);
    }

    public function test_team_owner_can_link_mercadopago_sync_from_invoice_show(): void
    {
        $this->seed([\Database\Seeders\PaymentTypeSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
            'code' => 'cus_test_electronic',
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-010',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 1500.50,
            'discount' => 0,
            'total_amount' => 1500.50,
            'balance' => 1500.50,
            'status' => 1,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_electronic_link_1',
        ]);

        $sync = \App\Models\PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'mercadopago',
            'external_id' => 'mp-electronic-1',
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 150050,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 150050,
            'charge_created_at' => now(),
            'last_synced_at' => now(),
            'raw_payload' => [
                'transaction_details' => [
                    'transaction_id' => 'REF-ELECTRONIC-1',
                ],
            ],
        ]);

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('id="payment_sync_id"', false)
            ->assertSee('id="mp_operation_number"', false)
            ->assertSee('form-control select2', false);

        $this->actingAs($user)
            ->getJson(route('payments.syncs.mercadopago.search', ['q' => 'mp-electronic-1']))
            ->assertOk()
            ->assertJsonFragment(['operation_number' => 'mp-electronic-1']);

        $this->actingAs($user)
            ->post(route('invoice.electronic-payments.store', $invoice), [
                'payment_sync_id' => $sync->id,
            ])
            ->assertRedirect(route('invoice.show', $invoice->id))
            ->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame(0.0, (float) $invoice->balance);
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->id,
            'source_provider' => 'mercadopago',
            'source_reference_id' => 'mp-electronic-1',
        ]);

        // Linked sync stays searchable, but only as an already assigned result.
        $this->actingAs($user)
            ->get(route('invoice.show', Invoice::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'enterprise_id' => $enterprise->id,
                'currency_id' => 32,
                'type_id' => 1,
                'operation' => 'sell',
                'number' => 'F-010-B',
                'date' => now()->toDateString(),
                'due_date' => now()->addDays(10)->toDateString(),
                'gross_amount' => 100,
                'discount' => 0,
                'total_amount' => 100,
                'balance' => 100,
                'status' => 1,
            ])->id))
            ->assertOk()
            ->assertSee('id="payment_sync_id"', false);

        $this->actingAs($user)
            ->getJson(route('payments.syncs.mercadopago.search', ['q' => 'mp-electronic-1']))
            ->assertOk()
            ->assertJsonPath('results.0.operation_number', 'mp-electronic-1')
            ->assertJsonPath('results.0.assigned', true)
            ->assertJsonPath('results.0.disabled', true);
    }

    public function test_invoice_show_lists_electronic_payments_newest_first(): void
    {
        $this->seed([\Database\Seeders\PaymentTypeSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-011',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => 1,
        ]);

        \App\Models\PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'mercadopago',
            'external_id' => 'mp-old',
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 10000,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 10000,
            'charge_created_at' => '2026-03-10 12:00:00',
            'last_synced_at' => now(),
            'raw_payload' => [
                'settlement_payer' => [
                    'name' => 'Hygeia Sa',
                    'id_type' => 'CUIT',
                    'id_number' => '30712345678',
                ],
            ],
        ]);
        \App\Models\PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'mercadopago',
            'external_id' => 'mp-new',
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 10000,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 10000,
            'charge_created_at' => '2026-08-10 12:00:00',
            'last_synced_at' => now(),
        ]);
        \App\Models\PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'mercadopago',
            'external_id' => 'mp-mid',
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 10000,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 10000,
            'charge_created_at' => '2026-07-16 12:00:00',
            'last_synced_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('id="payment_sync_id"', false);

        $results = $this->actingAs($user)
            ->getJson(route('payments.syncs.mercadopago.search', ['q' => 'mp-']))
            ->assertOk()
            ->json('results');

        $this->assertSame(
            ['mp-new', 'mp-mid', 'mp-old'],
            collect($results)->pluck('operation_number')->all(),
        );
    }

    public function test_invoice_show_offers_mercadopago_operation_and_identification_fields(): void
    {
        $this->seed([\Database\Seeders\PaymentTypeSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'cash-ars',
            'name' => 'Efectivo',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-012',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('id="invoicePaymentReferenceFields"', false)
            ->assertSee('id="mp_operation_number"', false)
            ->assertSee('id="mp_identification_code"', false)
            ->assertSee(__('invoice_payment.mp_operation_number'), false)
            ->assertSee(__('invoice_payment.mp_identification_code'), false);
    }

    public function test_one_mercadopago_operation_can_be_recorded_on_two_invoices_by_hand(): void
    {
        $this->seed([\Database\Seeders\PaymentTypeSeeder::class]);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'cash-ars',
            'name' => 'Efectivo',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'mp',
            'name' => 'Mercado Pago',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $firstInvoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-020',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 10000,
            'discount' => 0,
            'total_amount' => 10000,
            'balance' => 10000,
            'status' => 1,
        ]);

        $secondInvoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-021',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 5000,
            'discount' => 0,
            'total_amount' => 5000,
            'balance' => 5000,
            'status' => 1,
        ]);

        $sync = \App\Models\PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'mercadopago',
            'external_id' => '193270188806',
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 1500000,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 1500000,
            'charge_created_at' => now(),
            'last_synced_at' => now(),
            'raw_payload' => [
                'transaction_details' => [
                    'transaction_id' => 'LMORZP90G6K5ELJRNEGJ46',
                ],
            ],
        ]);

        $payload = [
            'date' => now()->toDateString(),
            'account_id' => $account->id,
            'type_id' => 12,
            'payment_sync_id' => $sync->id,
            'mp_operation_number' => '193270188806',
            'mp_identification_code' => 'LMORZP90G6K5ELJRNEGJ46',
        ];

        $this->actingAs($user)
            ->post(route('invoice.payments.store', $firstInvoice), $payload + ['amount' => 10000])
            ->assertRedirect(route('invoice.show', $firstInvoice->id))
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->post(route('invoice.payments.store', $secondInvoice), [
                'amount' => 5000,
                'date' => now()->toDateString(),
                'account_id' => $account->id,
                'type_id' => 12,
                'mp_operation_number' => '193270188806',
                'mp_identification_code' => 'LMORZP90G6K5ELJRNEGJ46',
            ])
            ->assertRedirect(route('invoice.show', $secondInvoice->id))
            ->assertSessionHas('success');

        $firstInvoice->refresh();
        $secondInvoice->refresh();

        $this->assertSame(0.0, (float) $firstInvoice->balance);
        $this->assertSame(0.0, (float) $secondInvoice->balance);
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $firstInvoice->id,
            'amount' => 10000,
            'source_provider' => 'mercadopago',
            'source_reference_id' => '193270188806',
        ]);
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $secondInvoice->id,
            'amount' => 5000,
            'source_provider' => 'mercadopago',
            'source_reference_id' => '193270188806:'.$secondInvoice->id,
        ]);

        $this->actingAs($user)
            ->get(route('invoice.show', $secondInvoice->id))
            ->assertOk()
            ->assertSee('193270188806', false)
            ->assertSee('LMORZP90G6K5ELJRNEGJ46', false);

        $thirdInvoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-022',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => 1,
        ]);

        $this->actingAs($user)
            ->from(route('invoice.show', $thirdInvoice->id))
            ->post(route('invoice.payments.store', $thirdInvoice), [
                'amount' => 100,
                'date' => now()->toDateString(),
                'account_id' => $account->id,
                'type_id' => 12,
                'mp_operation_number' => '193270188806',
                'mp_identification_code' => 'LMORZP90G6K5ELJRNEGJ46',
            ])
            ->assertRedirect(route('invoice.show', $thirdInvoice->id))
            ->assertSessionHasErrors('amount');
    }
}
