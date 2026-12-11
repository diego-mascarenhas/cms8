<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\User;
use App\Services\ControlPanel\CpanelConnector;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DomainEmailAccountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_store_email_account_creates_pop_via_cpanel(): void
    {
        Http::fake([
            'https://cpanel.test:2087/json-api/cpanel*' => Http::response([
                'result' => [
                    'status' => 1,
                    'data' => null,
                ],
            ]),
        ]);

        \Illuminate\Support\Facades\Queue::fake();

        [$user, $domain] = $this->createDomainWithServer();

        $response = $this->actingAs($user)->post(route('domain.emails.store', $domain->id), [
            'email' => 'info',
            'password' => 'SecurePass123!',
        ]);

        $response->assertRedirect(route('domain.show', $domain->id));
        $response->assertSessionHas('success');

        $domain->refresh();
        $this->assertTrue(collect($domain->data['email_accounts'] ?? [])->contains(
            fn (array $account): bool => ($account['email'] ?? null) === 'info@example.test',
        ));

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RefreshDomainDataJob::class);

        Http::assertSent(function ($request)
        {
            return str_contains($request->url(), '/json-api/cpanel')
                && ($request['cpanel_jsonapi_func'] ?? null) === 'add_pop'
                && ($request['email'] ?? null) === 'info'
                && ($request['domain'] ?? null) === 'example.test';
        });

        $this->actingAs($user)
            ->get(route('domain.show', $domain->id))
            ->assertOk()
            ->assertSee('info@example.test', false)
            ->assertDontSee('No hay cuentas de correo en este dominio.', false);
    }

    public function test_account_capacity_reads_the_live_quota_instead_of_the_stored_snapshot(): void
    {
        Http::fake([
            'https://cpanel.test:2087/json-api/cpanel*' => Http::response([
                'result' => [
                    'status' => 1,
                    'data' => [
                        'megabytes_used' => 1534,
                        'megabyte_limit' => 5000,
                        'under_megabyte_limit' => 1,
                    ],
                ],
            ]),
        ]);

        [, $domain] = $this->createDomainWithServer([
            'data' => [
                'disk_used' => '1435M',
                'disk_limit' => '5000M',
                'account_disk' => [
                    'used_mb' => 1435,
                    'limit_mb' => 5000,
                    'unlimited' => false,
                    'usage_percent' => 29,
                ],
            ],
        ]);

        $usage = app(CpanelConnector::class)->getAccountDiskUsage($domain->server, $domain);

        $this->assertTrue($usage['success']);
        $this->assertSame(1534.0, $usage['used_mb']);
        $this->assertSame(5000.0, $usage['limit_mb']);
        $this->assertSame(31, $usage['usage_percent']);
    }

    public function test_store_email_account_requires_strong_password(): void
    {
        [$user, $domain] = $this->createDomainWithServer();

        $response = $this->actingAs($user)->from(route('domain.show', $domain->id))->post(route('domain.emails.store', $domain->id), [
            'form_context' => 'create_email',
            'email' => 'info',
            'password' => 'weak',
        ]);

        $response->assertRedirect(route('domain.show', $domain->id));
        $response->assertSessionHasErrors(['password']);

        $this->actingAs($user)
            ->followingRedirects()
            ->from(route('domain.show', $domain->id))
            ->post(route('domain.emails.store', $domain->id), [
                'form_context' => 'create_email',
                'email' => '',
                'password' => '',
            ])
            ->assertOk()
            ->assertSee('Indica el nombre de la cuenta de correo.', false)
            ->assertSee('Indica la contraseña de la cuenta.', false)
            ->assertSee('is-invalid', false);
    }

    public function test_store_email_account_shows_laravel_password_rules_under_input(): void
    {
        [$user, $domain] = $this->createDomainWithServer();

        $this->actingAs($user)
            ->from(route('domain.show', $domain->id))
            ->followingRedirects()
            ->post(route('domain.emails.store', $domain->id), [
                'form_context' => 'create_email',
                'email' => 'info',
                'password' => 'weakpassword',
            ])
            ->assertOk()
            ->assertSee('create_email_password', false)
            ->assertSee('is-invalid', false)
            ->assertSee('mayúsculas y minúsculas', false);
    }

    public function test_update_email_password_calls_passwd_pop(): void
    {
        Http::fake([
            'https://cpanel.test:2087/json-api/cpanel*' => Http::response([
                'result' => [
                    'status' => 1,
                ],
            ]),
        ]);

        [$user, $domain] = $this->createDomainWithServer();

        $response = $this->actingAs($user)->post(route('domain.email-password', $domain->id), [
            'email' => 'info@example.test',
            'password' => 'NewSecure123!',
            'notify_channel' => 'none',
        ]);

        $response->assertRedirect(route('domain.show', $domain->id));
        $response->assertSessionHas('success');

        Http::assertSent(function ($request)
        {
            return str_contains($request->url(), '/json-api/cpanel')
                && ($request['cpanel_jsonapi_func'] ?? null) === 'passwd_pop'
                && ($request['email'] ?? null) === 'info'
                && ($request['domain'] ?? null) === 'example.test';
        });
    }

    public function test_domain_show_displays_email_accounts_with_capacity(): void
    {
        Http::fake();

        [$user, $domain] = $this->createDomainWithServer([
            'data' => [
                'email_accounts' => [
                    [
                        'email' => 'info@example.test',
                        'diskused_mb' => 25.5,
                        'diskquota_mb' => 100.0,
                        'usage_percent' => 26,
                        'unlimited' => false,
                    ],
                ],
                'account_disk' => [
                    'used_mb' => 0.3,
                    'limit_mb' => 2048.0,
                    'unlimited' => false,
                    'usage_percent' => 0,
                ],
                'last_refreshed' => now()->toIso8601String(),
                'nameservers' => ['nsg1.namebrightdns.com', 'nsg2.namebrightdns.com'],
            ],
        ]);

        $response = $this->actingAs($user)->get(route('domain.show', $domain->id));

        $response->assertOk();
        $response->assertSee('Detalle del dominio');
        $response->assertSee('Configuración DNS');
        $response->assertSee('Servidores DNS requeridos');
        $response->assertSee('NS1.REVISIONALPHA.COM');
        $response->assertSee('NS2.REVISIONALPHA.COM');
        $response->assertSee('DNS actuales (públicos)');
        $response->assertSee('nsg1.namebrightdns.com');
        $response->assertSee('ti-alert-triangle', false);
        $response->assertDontSee('Los DNS no coinciden', false);
        $response->assertSee('Dominio');
        $response->assertSee('Capacidad');
        $response->assertSee('Servidor');
        $response->assertSee('Sitio');
        $response->assertSee('Plan de hosting');
        $response->assertSee('class="form-select select2"', false);
        $response->assertSee('id="plan"', false);
        $response->assertSee('Dominio:');
        $response->assertSee('Usuario cPanel:');
        $response->assertSee('Tipo de sitio:');
        $response->assertSee('Versión PHP:');
        $response->assertSee('Estado SSL:');
        $response->assertSee('Observaciones:');
        $response->assertSee('Notas:');
        $response->assertSee('Cuentas de correo');
        $response->assertSee('info@example.test');
        $response->assertSee('Crear email');
        $response->assertSee('25.5 / 100 MB');
        $response->assertDontSee('Domain Details');
        $response->assertDontSee('Change Plan');
        $response->assertDontSee('Status Flags');
        Http::assertNothingSent();
    }

    public function test_domain_show_hides_dns_suggestions_when_public_records_are_correct(): void
    {
        Http::fake();

        [$user, $domain] = $this->createDomainWithServer([
            'data' => [
                'nameservers' => ['ns1.revisionalpha.com', 'ns2.revisionalpha.com'],
                'public_spf_check' => [
                    'exists' => true,
                    'has_mailbaby' => true,
                    'record' => 'v=spf1 include:spf.revisionalpha.com -all',
                ],
                'last_refreshed' => now()->toIso8601String(),
            ],
        ]);

        $response = $this->actingAs($user)->get(route('domain.show', $domain->id));

        $response->assertOk();
        $response->assertSee('DNS actuales (públicos)');
        $response->assertSee('ns1.revisionalpha.com');
        $response->assertSee('SPF público (DNS)');
        $response->assertDontSee('Servidores DNS requeridos');
        $response->assertDontSee('SPF recomendado');
        $response->assertDontSee('Configura estos NS en el registrador del dominio');
    }

    public function test_domain_show_links_to_the_enterprise_that_owns_the_hosting(): void
    {
        Http::fake();
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);

        [$user, $domain] = $this->createDomainWithServer([
            'domain' => 'cleanupbuenosaires.com',
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $user->currentTeam->id,
            'name' => 'Clean Up',
            'code' => 'cus_cleanup',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        ServiceSync::query()->create([
            'team_id' => $user->currentTeam->id,
            'provider' => 'stripe',
            'stripe_id' => 'sub_cleanup_hosting',
            'customer_id' => $enterprise->code,
            'status' => 'active',
            'plan_name' => 'Actualizado 12/2025',
            'plan_interval' => 'month',
            'price_currency' => 'eur',
            'amount_total' => 21.99,
            'raw_payload' => [
                'description' => 'Hosting CLEANUPBUENOSAIRES.COM',
            ],
        ]);

        $response = $this->actingAs($user)->get(route('domain.show', $domain->id));

        $response->assertOk();
        $response->assertSee(
            '<a href="'.route('client.show', $enterprise->id).'" class="btn btn-outline-primary waves-effect waves-light">',
            false,
        );
        $response->assertSee('Empresa');
    }

    public function test_domain_show_links_to_enterprise_from_associated_service(): void
    {
        Http::fake();
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);

        [$user, $domain] = $this->createDomainWithServer([
            'domain' => 'asociado.test',
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $user->currentTeam->id,
            'name' => 'Cliente Asociado',
            'code' => 'cus_asociado',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $category = Category::query()->firstOrCreate(
            ['name' => 'Hosting'],
            ['description' => 'Hosting', 'status' => 1],
        );

        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Hosting asociado.test',
            'price' => 1,
            'discount' => 0,
            'frequency' => 1,
            'responsible_id' => $user->id,
            'status' => 4,
        ]);

        $domain->forceFill(['service_id' => $service->id])->save();

        $response = $this->actingAs($user)->get(route('domain.show', $domain->id));

        $response->assertOk();
        $response->assertSee(route('client.show', $enterprise->id), false);
        $response->assertSee('Empresa');
        $response->assertSee('Plan de hosting');
        $response->assertSee('Suspender');
        $response->assertSee(route('domain.refresh', $domain->id), false);
        $response->assertSee(route('domain.toggle-suspension', $domain->id), false);
        $response->assertDontSee(
            '<div class="d-flex align-content-center flex-wrap gap-2 mt-3 mt-md-0">'."\n".
            '        <form action="'.route('domain.refresh', $domain->id).'"',
            false,
        );
    }

    /**
     * @param  array<string, mixed>  $domainAttributes
     * @return array{0: User, 1: Domain}
     */
    private function createDomainWithServer(array $domainAttributes = []): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $server = Server::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'WHM',
            'server_url' => 'cpanel.test',
            'username' => 'democpanel',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'secret-password',
            'success' => true,
            'status_id' => 1,
            'data' => ['auth_mode' => 'cpanel_user'],
        ]);

        $domain = Domain::factory()->create(array_merge([
            'domain' => 'example.test',
            'server_id' => $server->id,
            'username' => 'siteuser',
            'suspended' => false,
        ], $domainAttributes));

        return [$user, $domain];
    }
}
