<?php

namespace Tests\Feature\Api;

use App\Helpers\PhoneHelper;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Enterprise;
use App\Models\EnterpriseBillingAddress;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\ServiceSync;
use App\Models\StripeSubscription;
use App\Models\Team;
use App\Models\User;
use App\Services\Finance\StripeInvoicePdfRefresher;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTaxStatusTypeSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientProfileApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            EnterpriseTaxStatusTypeSeeder::class,
            CurrencySeeder::class,
            InvoiceTypeSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_profile_includes_headline_billing_subscription_and_invoice(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $eur = Currency::query()->where('code', 'EUR')->firstOrFail();
        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Norte Studio',
            'code' => 'cus_profile',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        EnterpriseBillingAddress::query()->create([
            'enterprise_id' => $client->id,
            'name' => 'Norte Studio SL',
            'identification_number' => 'B123',
            'status' => 1,
        ]);

        Invoice::query()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'operation' => 'sell',
            'number' => '0005-1',
            'date' => '2026-09-01',
            'gross_amount' => 40,
            'total_amount' => 40,
            'balance' => 10,
            'status' => 1,
            'type_id' => 1,
            'currency_id' => $eur->id,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_profile_hosted',
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_profile_hosted',
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/acct_profile/test',
        ]);

        StripeSubscription::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'stripe_id' => 'sub_profile',
            'customer_id' => $client->code,
            'status' => 'active',
            'collection_method' => 'charge_automatically',
            'plan_name' => 'Hosting anual',
            'plan_interval' => 'year',
            'plan_interval_count' => 1,
            'price_currency' => 'eur',
            'amount_total' => 49,
        ]);

        $token = $user->createToken('client-profile')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/'.$client->id.'/profile')
            ->assertOk()
            ->assertJsonPath('data.name', 'Norte Studio')
            ->assertJsonPath('data.headline.0.kicker', 'CAC')
            ->assertJsonPath('data.headline.0.tone', 'success')
            ->assertJsonPath('data.headline.1.kicker', 'LTV')
            ->assertJsonPath('data.headline.1.tone', 'info')
            ->assertJsonPath('data.headline.1.value', '30,00 €')
            ->assertJsonPath('data.headline.2.tone', 'warning')
            ->assertJsonPath('data.headline.2.value', '10.00 €')
            ->assertJsonPath('data.billing.0.name', 'Norte Studio SL')
            ->assertJsonPath('data.subscriptions.0.name', 'Hosting anual')
            ->assertJsonPath('data.invoices.0.number', '0005-1')
            ->assertJsonPath('data.invoices.0.dispute', null)
            ->assertJsonPath('data.invoices.0.url', 'https://invoice.stripe.com/i/acct_profile/test');
    }

    public function test_profile_uses_stripe_customer_when_the_company_has_no_billing_address(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        Country::query()->updateOrCreate(['id' => 32], ['name' => 'Argentina', 'code' => 'AR']);

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Alicia Luecero',
            'code' => 'cus_config',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        ServiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'stripe_id' => 'sub_config',
            'customer_id' => 'cus_config',
            'customer_name' => 'Alicia B. Lucero',
            'customer_email' => 'constelaciones.alicialucero@gmail.com',
            'customer_country' => 'AR',
            'status' => 'active',
            'raw_payload' => [
                'customer' => [
                    'phone' => '+5491156562935',
                    'tax_exempt' => 'exempt',
                ],
            ],
        ]);

        $token = $user->createToken('client-profile')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/'.$client->id.'/profile')
            ->assertOk()
            ->assertJsonPath('data.billing.0.name', 'Alicia B. Lucero')
            ->assertJsonPath('data.billing.0.email', 'constelaciones.alicialucero@gmail.com')
            ->assertJsonPath('data.billing.0.phone', PhoneHelper::formatForDisplayReadable('+5491156562935'))
            ->assertJsonPath('data.billing.0.country', 'Argentina')
            ->assertJsonPath('data.billing.0.tax_status', __('tax_status.Exempt from tax') === 'tax_status.Exempt from tax' ? 'Exento de impuestos' : __('tax_status.Exempt from tax'))
            ->assertJsonPath('data.billing.0.active', true);
    }

    public function test_usage_returns_period_stats_for_linked_customer_team(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Uso',
            'code' => 'cus_usage_link',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $customerTeam = Team::factory()->create([
            'user_id' => User::factory()->create()->id,
            'stripe_id' => 'cus_usage_link',
        ]);

        $token = $user->createToken('client-usage')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/'.$client->id.'/usage')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('linked', true)
            ->assertJsonPath('team_id', $customerTeam->id)
            ->assertJsonStructure([
                'data' => [
                    'period_start',
                    'period_end',
                    'totals',
                    'sources',
                    'whatsapp',
                    'mailer',
                    'storage',
                ],
            ]);
    }

    public function test_usage_honors_the_requested_period(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Uso Período',
            'code' => 'cus_usage_period',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        Team::factory()->create([
            'user_id' => User::factory()->create()->id,
            'stripe_id' => 'cus_usage_period',
        ]);

        $from = '2026-10-24T00:00:00+00:00';
        $to = '2026-11-24T00:00:00+00:00';

        $response = $this->withHeader('Authorization', 'Bearer '.$user->createToken('client-usage-period')->plainTextToken)
            ->getJson('/api/enterprises/'.$client->id.'/usage?from='.urlencode($from).'&to='.urlencode($to))
            ->assertOk();

        $this->assertSame(
            \Carbon\Carbon::parse($from)->timestamp,
            \Carbon\Carbon::parse((string) $response->json('data.period_start'))->timestamp,
        );
        $this->assertSame(
            \Carbon\Carbon::parse($to)->timestamp,
            \Carbon\Carbon::parse((string) $response->json('data.period_end'))->timestamp,
        );
    }

    public function test_usage_rejects_an_incomplete_period(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Uso Inválido',
            'code' => 'cus_usage_invalid',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('client-usage-invalid')->plainTextToken)
            ->getJson('/api/enterprises/'.$client->id.'/usage?from=2026-10-24')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);
    }

    public function test_usage_returns_404_when_client_has_no_linked_team(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Sin equipo',
            'code' => 'cus_orphan',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $token = $user->createToken('client-usage-missing')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/'.$client->id.'/usage')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('linked', false);
    }

    public function test_invoice_pdf_returns_a_fresh_stripe_url_for_that_company(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $eur = Currency::query()->where('code', 'EUR')->firstOrFail();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Norte Studio',
            'code' => 'cus_pdf',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $other = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Otra',
            'code' => 'cus_other',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $invoice = Invoice::query()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'operation' => 'sell',
            'number' => '0005-9',
            'date' => '2026-09-01',
            'gross_amount' => 10,
            'total_amount' => 10,
            'balance' => 0,
            'status' => 1,
            'type_id' => 1,
            'currency_id' => $eur->id,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_fresh',
        ]);

        $this->mock(StripeInvoicePdfRefresher::class, function ($mock) use ($invoice): void
        {
            $mock->shouldReceive('freshPdfUrl')
                ->once()
                ->withArgs(fn (Invoice $given): bool => $given->is($invoice))
                ->andReturn('https://pay.stripe.com/invoice/fresh.pdf');
        });

        $token = $user->createToken('invoice-pdf')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/'.$client->id.'/invoices/'.$invoice->id.'/pdf')
            ->assertOk()
            ->assertJsonPath('data.url', 'https://pay.stripe.com/invoice/fresh.pdf');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/'.$other->id.'/invoices/'.$invoice->id.'/pdf')
            ->assertNotFound();
    }

    public function test_profile_and_invoice_endpoints_omit_deleted_invoices(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $eur = Currency::query()->where('code', 'EUR')->firstOrFail();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Norte Studio',
            'code' => 'cus_deleted_api',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $live = Invoice::query()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'operation' => 'sell',
            'number' => '0005-LIVE',
            'date' => '2026-09-01',
            'gross_amount' => 10,
            'total_amount' => 10,
            'balance' => 0,
            'status' => 2,
            'type_id' => 1,
            'currency_id' => $eur->id,
        ]);

        $deleted = Invoice::query()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'operation' => 'sell',
            'number' => 'STR-OYFPLLPF',
            'date' => '2026-11-16',
            'gross_amount' => 416.68,
            'total_amount' => 416.68,
            'balance' => 416.68,
            'status' => 9,
            'type_id' => 1,
            'currency_id' => $eur->id,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_deleted_api',
        ]);
        $deleted->delete();

        $token = $user->createToken('deleted-invoice-api')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/'.$client->id.'/profile')
            ->assertOk()
            ->assertJsonPath('data.invoices.0.number', '0005-LIVE')
            ->assertJsonCount(1, 'data.invoices')
            ->assertJsonMissing(['number' => 'STR-OYFPLLPF']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/invoices?search=STR-OYFPLLPF')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/invoices/'.$deleted->id)
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/invoices/'.$live->id)
            ->assertOk()
            ->assertJsonPath('data.number', '0005-LIVE');

        $this->mock(StripeInvoicePdfRefresher::class, function ($mock): void
        {
            $mock->shouldReceive('freshPdfUrl')->never();
        });

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/'.$client->id.'/invoices/'.$deleted->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error', 'Factura no encontrada');
    }
}
