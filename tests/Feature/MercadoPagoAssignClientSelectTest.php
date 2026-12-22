<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\PaymentSync;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MercadoPagoAssignClientSelectTest extends TestCase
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
            PaymentTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_assign_page_uses_styled_stripe_client_selector(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 1,
            'name' => 'Cliente Selector Stripe',
            'code' => 'cus_selector_style',
            'email' => 'selector@example.com',
        ]);
        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-SEL-1',
            'date' => now()->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => 1,
        ]);

        $sync = PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'mercadopago',
            'external_id' => 'mp-selector-style',
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 10000,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 10000,
            'last_synced_at' => now(),
            'raw_payload' => [],
        ]);

        $page = $this->actingAs($user)
            ->get(route('payments.syncs.mercadopago.assign', $sync))
            ->assertOk()
            ->assertSee('id="enterprise_id"', false)
            ->assertSee('form-control select2', false)
            ->assertDontSee('id="enterprise_id_filter"', false)
            ->assertDontSee('class="form-select"', false)
            ->assertSee("window.jQuery('#enterprise_id').on('change'", false)
            ->assertSee('Cliente Selector Stripe (cus_selector_style) — selector@example.com', false);

        $document = new \DOMDocument;
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $filter = '//select[@id="enterprise_id" and contains(@class, "select2")]';
        $this->assertCount(1, $xpath->query($filter));
        $this->assertSame(
            __('payment_sync.mercadopago.enterprise_placeholder'),
            $xpath->evaluate('normalize-space('.$filter.'/option[@value=""])'),
        );
        $this->assertSame(
            (string) $enterprise->id,
            $xpath->evaluate('string('.$filter.'/option[contains(normalize-space(.), "Cliente Selector Stripe")]/@value)'),
        );
        $this->assertSame(1, substr_count($page->getContent(), 'assets/vendor/libs/select2/select2.js'));

        $this->actingAs($user)
            ->get(route('payments.syncs.mercadopago.assign', [
                'sync' => $sync,
                'enterprise_id' => $enterprise->id,
            ]))
            ->assertOk()
            ->assertSee('0005-SEL-1', false);

        $selected = $this->actingAs($user)
            ->get(route('payments.syncs.mercadopago.assign', [
                'sync' => $sync,
                'enterprise_id' => $enterprise->id,
            ]));
        $selectedDocument = new \DOMDocument;
        $selectedDocument->loadHTML($selected->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $selectedXpath = new \DOMXPath($selectedDocument);
        $this->assertSame(
            (string) $enterprise->id,
            $selectedXpath->evaluate('string(//select[@id="enterprise_id"]/option[@selected]/@value)'),
        );
    }

    /**
     * @return array{0: User, 1: \App\Models\Team}
     */
    private function makeAdminWithTeam(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        return [$user, $team];
    }
}
