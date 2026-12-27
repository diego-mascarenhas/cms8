<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\TeamUsageInvoice;
use App\Models\User;
use App\Services\Billing\StripeInvoiceDraftFinalizeService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Role;
use Stripe\Invoice as StripeInvoice;
use Stripe\StripeClient;
use Tests\TestCase;

class InvoiceFinalizeDraftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_team_owner_sees_create_invoice_button_on_stripe_draft(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice();

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('Crear factura', false)
            ->assertSee(route('invoice.finalize-draft', $invoice), false)
            ->assertSee('id="finalizeDraftModal"', false)
            ->assertSee('¿Crear esta factura a partir del borrador de Stripe? Stripe la emite y puede intentar el cobro.', false);
    }

    public function test_paid_invoice_hides_create_invoice_button(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice();
        $invoice->forceFill(['status' => 2, 'balance' => 0])->save();

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertDontSee('Crear factura', false)
            ->assertDontSee(route('invoice.finalize-draft', $invoice), false);
    }

    public function test_team_owner_can_create_invoice_from_stripe_draft(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice('in_finalize_me');
        $team = $user->currentTeam;
        $team->setSetting('stripe_secret', 'sk_test_example', [
            'type' => 'string',
            'group' => 'stripe',
            'is_encrypted' => false,
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_finalize_me',
            'status' => 'draft',
            'raw_payload' => ['id' => 'in_finalize_me', 'status' => 'draft', 'livemode' => false],
        ]);

        config(['cashier.secret' => 'sk_test_cashier']);

        $usage = TeamUsageInvoice::factory()->create([
            'team_id' => $team->id,
            'stripe_invoice_id' => 'in_finalize_me',
            'status' => TeamUsageInvoice::STATUS_DRAFT,
        ]);

        $draft = StripeInvoice::constructFrom($this->stripePayload('in_finalize_me', 'draft', null));
        $open = StripeInvoice::constructFrom($this->stripePayload('in_finalize_me', 'open', 'STR-FINAL-001'));
        $paid = StripeInvoice::constructFrom($this->stripePayload('in_finalize_me', 'paid', 'STR-FINAL-001', true));

        $invoicesApi = Mockery::mock();
        $invoicesApi->shouldReceive('retrieve')
            ->once()
            ->with('in_finalize_me', Mockery::type('array'))
            ->andReturn($draft);
        $invoicesApi->shouldReceive('finalizeInvoice')
            ->once()
            ->with('in_finalize_me')
            ->andReturn($open);
        $invoicesApi->shouldReceive('pay')
            ->once()
            ->with('in_finalize_me')
            ->andReturn($paid);

        $this->bindFinalizeService($this->stripeClient($invoicesApi));

        $this->actingAs($user)
            ->from(route('invoice.show', $invoice->id))
            ->post(route('invoice.finalize-draft', $invoice))
            ->assertRedirect(route('invoice.show', $invoice->id))
            ->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame(2, (int) $invoice->status);
        $this->assertSame('STR-FINAL-001', $invoice->number);
        $this->assertSame(TeamUsageInvoice::STATUS_PAID, $usage->fresh()->status);
        $this->assertDatabaseHas('invoice_syncs', [
            'external_id' => 'in_finalize_me',
            'status' => 'paid',
        ]);
    }

    public function test_editor_cannot_create_invoice_from_draft(): void
    {
        [$owner, $invoice] = $this->createOwnerWithDraftInvoice();
        $team = $owner->currentTeam;

        $member = User::factory()->create();
        $team->users()->attach($member, ['role' => 'editor']);
        $member->forceFill(['current_team_id' => $team->id])->save();

        $this->actingAs($member)
            ->from(route('invoice.show', $invoice->id))
            ->post(route('invoice.finalize-draft', $invoice))
            ->assertDeniedForBrowser();

        $this->assertSame(9, (int) $invoice->fresh()->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function stripePayload(string $id, string $status, ?string $number, bool $paid = false): array
    {
        return [
            'id' => $id,
            'object' => 'invoice',
            'status' => $status,
            'number' => $number,
            'paid' => $paid,
            'currency' => 'usd',
            'subtotal' => 10000,
            'total' => 10000,
            'amount_due' => $paid ? 0 : 10000,
            'amount_paid' => $paid ? 10000 : 0,
            'amount_remaining' => $paid ? 0 : 10000,
            'created' => now()->timestamp,
            'customer_name' => 'Acme SL',
            'customer_email' => 'billing@acme.test',
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/test',
            'invoice_pdf' => 'https://pay.stripe.com/invoice/test/pdf',
            'lines' => [
                'data' => [
                    [
                        'description' => 'Usage cycle',
                        'quantity' => 1,
                        'amount' => 10000,
                    ],
                ],
            ],
        ];
    }

    private function stripeClient(object $invoicesApi): StripeClient
    {
        $client = Mockery::mock(StripeClient::class)->makePartial();
        $client->shouldReceive('getService')->with('invoices')->andReturn($invoicesApi);

        return $client;
    }

    private function bindFinalizeService(StripeClient $client): void
    {
        $this->app->instance(
            StripeInvoiceDraftFinalizeService::class,
            Mockery::mock(StripeInvoiceDraftFinalizeService::class, [
                app(\App\Services\Billing\StripeInvoiceDraftDiscardService::class),
                app(\App\Services\Billing\StripeInvoiceSyncUpserter::class),
                app(\App\Services\Billing\StripeInvoiceCoreImportService::class),
            ])->makePartial()->shouldAllowMockingProtectedMethods(),
        );

        $service = app(StripeInvoiceDraftFinalizeService::class);
        $service->shouldReceive('makeClient')->once()->andReturn($client);
    }

    /**
     * @return array{0: User, 1: Invoice}
     */
    private function createOwnerWithDraftInvoice(string $stripeId = 'in_test_draft_finalize'): array
    {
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
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'DRAFT-001',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => 9,
            'source_provider' => 'stripe',
            'source_reference_id' => $stripeId,
        ]);

        return [$user, $invoice];
    }
}
