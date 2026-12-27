<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\TeamUsageInvoice;
use App\Models\User;
use App\Services\Billing\StripeInvoiceDraftDiscardService;
use App\Services\Billing\TeamUsageInvoiceStripeGateway;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Role;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;
use Tests\TestCase;

class InvoiceDiscardDraftTest extends TestCase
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

    public function test_team_owner_sees_delete_draft_button_on_stripe_draft(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice();

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee(__('Delete draft'), false)
            ->assertSee(route('invoice.discard-draft', $invoice), false);
    }

    public function test_team_admin_sees_delete_draft_button(): void
    {
        [$owner, $invoice] = $this->createOwnerWithDraftInvoice();
        $team = $owner->currentTeam;

        $member = User::factory()->create();
        $team->users()->attach($member, ['role' => 'admin']);
        $member->forceFill(['current_team_id' => $team->id])->save();
        $member->assignRole('admin');

        $this->actingAs($member)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('Eliminar borrador', false);
    }

    public function test_editor_cannot_open_draft_invoice_show(): void
    {
        [$owner, $invoice] = $this->createOwnerWithDraftInvoice();
        $team = $owner->currentTeam;

        $member = User::factory()->create();
        $team->users()->attach($member, ['role' => 'editor']);
        $member->forceFill(['current_team_id' => $team->id])->save();

        $this->actingAs($member)
            ->get(route('invoice.show', $invoice->id))
            ->assertDeniedForBrowser();
    }

    public function test_team_owner_can_discard_stripe_draft_from_both_sides(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice('in_discard_me');
        $team = $user->currentTeam;
        $team->setSetting('stripe_secret', 'sk_test_example', [
            'type' => 'string',
            'group' => 'stripe',
            'is_encrypted' => false,
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_discard_me',
            'raw_payload' => ['status' => 'draft', 'livemode' => false],
        ]);

        $invoicesApi = Mockery::mock();
        $invoicesApi->shouldReceive('delete')
            ->once()
            ->with('in_discard_me')
            ->andReturn((object) ['id' => 'in_discard_me', 'deleted' => true]);

        $this->bindDiscardService($this->stripeClient($invoicesApi));

        $response = $this->actingAs($user)
            ->from(route('invoice.show', $invoice->id))
            ->post(route('invoice.discard-draft', $invoice));

        $response->assertRedirect(route('invoice.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseMissing('invoices', ['id' => $invoice->id]);
        $this->assertDatabaseMissing('invoice_syncs', [
            'external_id' => 'in_discard_me',
            'provider' => 'stripe',
        ]);
    }

    public function test_delete_draft_button_is_in_spanish_and_keeps_list_filters(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice();

        $this->actingAs($user)
            ->get(route('invoice.show', [
                'id' => $invoice->id,
                'summary_filter' => 'draft',
                'search' => 'acme',
            ]))
            ->assertOk()
            ->assertSee('Eliminar borrador', false)
            ->assertSee('id="discardDraftModal"', false)
            ->assertSee('¿Eliminar este borrador de Stripe en Humano y en Stripe? Esta acción no se puede deshacer.', false)
            ->assertSee('Cancelar', false)
            ->assertDontSee('return confirm(', false)
            ->assertSee('name="summary_filter"', false)
            ->assertSee('value="draft"', false)
            ->assertSee('name="search"', false)
            ->assertSee('value="acme"', false)
            ->assertSee('invoice/list?summary_filter=draft', false);
    }

    public function test_discard_returns_to_the_filtered_invoice_list(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice('in_back_to_list');
        $team = $user->currentTeam;
        $team->setSetting('stripe_secret', 'sk_test_example', [
            'type' => 'string',
            'group' => 'stripe',
            'is_encrypted' => false,
        ]);

        $invoicesApi = Mockery::mock();
        $invoicesApi->shouldReceive('delete')
            ->once()
            ->with('in_back_to_list')
            ->andReturn((object) ['id' => 'in_back_to_list', 'deleted' => true]);

        $this->bindDiscardService($this->stripeClient($invoicesApi));

        $this->actingAs($user)
            ->post(route('invoice.discard-draft', $invoice), [
                'summary_filter' => 'draft',
                'operation_filter' => 'sell',
                'search' => 'DRAFT-001',
            ])
            ->assertRedirect(route('invoice.index', [
                'summary_filter' => 'draft',
                'operation_filter' => 'sell',
                'search' => 'DRAFT-001',
            ]))
            ->assertSessionHas('success', __('Draft invoice deleted from Humano and Stripe.'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function subscriptionDeletionMessages(): array
    {
        return [
            'legacy phrase' => ["You can't delete invoices created by subscriptions."],
            'current stripe phrase' => ['This invoice was created by a subscription and cannot be deleted.'],
        ];
    }

    /**
     * @dataProvider subscriptionDeletionMessages
     */
    public function test_subscription_draft_is_voided_and_removed_locally(string $stripeMessage): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice('in_sub_draft');
        $team = $user->currentTeam;
        $team->setSetting('stripe_secret', 'sk_test_example', [
            'type' => 'string',
            'group' => 'stripe',
            'is_encrypted' => false,
        ]);

        $invoicesApi = Mockery::mock();
        $invoicesApi->shouldReceive('delete')
            ->once()
            ->with('in_sub_draft')
            ->andThrow(InvalidRequestException::factory(
                $stripeMessage,
                400,
            ));
        $invoicesApi->shouldNotReceive('retrieve');
        $invoicesApi->shouldNotReceive('finalizeInvoice');
        $invoicesApi->shouldNotReceive('voidInvoice');

        $this->bindDiscardService($this->stripeClient($invoicesApi));

        $this->actingAs($user)
            ->post(route('invoice.discard-draft', $invoice))
            ->assertRedirect(route('invoice.index'))
            ->assertSessionHas('success', __('Stripe does not allow deleting this draft, so it was archived in Humano.'));

        $this->assertSoftDeleted('invoices', ['id' => $invoice->id]);
    }

    public function test_archived_usage_draft_is_voided_when_stripe_cannot_delete_it(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice('in_usage_soft_delete');
        $team = $user->currentTeam;
        $team->setSetting('stripe_secret', 'sk_test_example', [
            'type' => 'string',
            'group' => 'stripe',
            'is_encrypted' => false,
        ]);

        $usage = TeamUsageInvoice::factory()->create([
            'team_id' => $team->id,
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'stripe_invoice_id' => 'in_usage_soft_delete',
            'billed_cents' => 41668,
            'currency' => 'USD',
        ]);

        $this->mock(TeamUsageInvoiceStripeGateway::class, function ($mock): void
        {
            $mock->shouldReceive('deleteDraftInvoice')
                ->once()
                ->with('in_usage_soft_delete')
                ->andThrow(InvalidRequestException::factory('No such invoice: in_usage_soft_delete', 404, null, null, null, 'resource_missing'));
        });

        $this->actingAs($user)
            ->post(route('invoice.discard-draft', $invoice))
            ->assertRedirect(route('invoice.index'))
            ->assertSessionHas('success', __('Stripe does not allow deleting this draft, so it was archived in Humano.'));

        $this->assertSoftDeleted('invoices', ['id' => $invoice->id]);
        $this->assertSame(TeamUsageInvoice::STATUS_VOID, $usage->fresh()->status);
    }

    public function test_team_admin_can_discard_draft(): void
    {
        [$owner, $invoice] = $this->createOwnerWithDraftInvoice('in_discard_admin');
        $team = $owner->currentTeam;
        $team->setSetting('stripe_secret', 'sk_test_example', [
            'type' => 'string',
            'group' => 'stripe',
            'is_encrypted' => false,
        ]);

        $member = User::factory()->create();
        $team->users()->attach($member, ['role' => 'admin']);
        $member->forceFill(['current_team_id' => $team->id])->save();
        $member->assignRole('admin');

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_discard_admin',
            'raw_payload' => ['status' => 'draft', 'livemode' => false],
        ]);

        $invoicesApi = Mockery::mock();
        $invoicesApi->shouldReceive('delete')
            ->once()
            ->with('in_discard_admin')
            ->andReturn((object) ['id' => 'in_discard_admin', 'deleted' => true]);

        $this->bindDiscardService($this->stripeClient($invoicesApi));

        $this->actingAs($member)
            ->from(route('invoice.show', $invoice->id))
            ->post(route('invoice.discard-draft', $invoice))
            ->assertRedirect(route('invoice.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('invoices', ['id' => $invoice->id]);
    }

    public function test_editor_cannot_discard_draft(): void
    {
        [$owner, $invoice] = $this->createOwnerWithDraftInvoice();
        $team = $owner->currentTeam;

        $member = User::factory()->create();
        $team->users()->attach($member, ['role' => 'editor']);
        $member->forceFill(['current_team_id' => $team->id])->save();

        $this->mock(TeamUsageInvoiceStripeGateway::class, function ($mock): void
        {
            $mock->shouldNotReceive('deleteDraftInvoice');
        });

        $this->actingAs($member)
            ->from(route('invoice.show', $invoice->id))
            ->post(route('invoice.discard-draft', $invoice))
            ->assertDeniedForBrowser();

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id]);
    }

    private function stripeClient(object $invoicesApi): StripeClient
    {
        $client = Mockery::mock(StripeClient::class)->makePartial();
        $client->shouldReceive('getService')->with('invoices')->andReturn($invoicesApi);

        return $client;
    }

    private function bindDiscardService(StripeClient $client): void
    {
        $this->app->instance(
            StripeInvoiceDraftDiscardService::class,
            Mockery::mock(StripeInvoiceDraftDiscardService::class, [
                app(TeamUsageInvoiceStripeGateway::class),
            ])->makePartial()->shouldAllowMockingProtectedMethods(),
        );

        $service = app(StripeInvoiceDraftDiscardService::class);
        $service->shouldReceive('makeClient')->once()->andReturn($client);
    }

    /**
     * @return array{0: User, 1: Invoice}
     */
    private function createOwnerWithDraftInvoice(string $stripeId = 'in_test_draft_show'): array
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
