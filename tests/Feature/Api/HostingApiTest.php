<?php

namespace Tests\Feature\Api;

use App\Contracts\ControlPanelConnector;
use App\Enums\ServerStatus;
use App\Mail\HostingFailureMail;
use App\Models\Contact;
use App\Models\ContactEnterprise;
use App\Models\ContactStatus;
use App\Models\Country;
use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\Team;
use App\Models\User;
use App\Services\ControlPanel\ControlPanelManager;
use App\Services\Hosting\StripeHostingPlanGateway;
use App\Support\HostingAccountPresenter;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HostingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_lists_the_team_hosting_accounts(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::query()->create([
            'name' => 'Odin',
            'server_url' => 'odin.test',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $team->id,
        ]);
        $enterprise = $this->enterprise($team);
        $this->seed([ContactStatusSeeder::class, LanguageSeeder::class]);
        Country::query()->updateOrCreate(['id' => 724], ['name' => 'Spain', 'code' => 'ES']);
        $admin = Contact::query()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'surname' => 'Responsable',
            'email' => 'ana@cliente.test',
            'language' => 'es',
            'country' => 724,
            'creator_id' => $user->id,
            'status_id' => ContactStatus::query()->value('id') ?? 1,
            'current_enterprise_id' => $enterprise->id,
        ]);
        $admin->enterprises()->attach($enterprise->id, ['position' => ContactEnterprise::ROLES[0]]);
        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'category_id' => null,
            'operation' => 'sell',
            'description' => 'Hosting Lizama',
            'data' => [],
            'currency_id' => null,
            'price' => 11.99,
            'discount' => 0,
            'frequency' => 1,
            'responsible_id' => $user->id,
            'status' => 4,
        ]);
        Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'service_id' => $service->id,
            'username' => 'lizama',
            'plan' => 'revision_enthusiast',
            'site_type' => 'WordPress',
            'php_version' => '8.3',
            'suspended' => false,
        ]);

        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/hosting')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('stats.active', 1)
            ->assertJsonPath('nameservers.0', 'NS1.REVISIONALPHA.COM')
            ->assertJsonPath('nameservers.1', 'NS2.REVISIONALPHA.COM')
            ->assertJsonPath('data.data.0.domain', 'lizama.test')
            ->assertJsonPath('data.data.0.server', 'Odin')
            ->assertJsonPath('data.data.0.suspended', false)
            ->assertJsonPath('data.data.0.enterprise.id', $enterprise->id)
            ->assertJsonPath('data.data.0.enterprise.name', $enterprise->name)
            ->assertJsonPath('data.data.0.administrator.id', $admin->id)
            ->assertJsonPath('data.data.0.administrator.name', 'Ana Responsable');
    }

    public function test_hosting_list_matches_subscriptions_without_a_query_per_domain(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::query()->create([
            'name' => 'Odin',
            'server_url' => 'odin.test',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $team->id,
        ]);
        $enterprise = $this->enterprise($team);
        $enterprise->forceFill(['code' => 'cus_list_batch'])->save();

        foreach (['uno.test', 'dos.test', 'tres.test'] as $name)
        {
            Domain::query()->create([
                'domain' => $name,
                'server_id' => $server->id,
                'username' => substr($name, 0, 3),
                'plan' => 'revision_enthusiast',
                'suspended' => false,
            ]);
        }

        foreach (['uno.test', 'dos.test'] as $name)
        {
            ServiceSync::query()->create([
                'stripe_id' => 'sub_'.$name,
                'team_id' => $team->id,
                'customer_id' => 'cus_list_batch',
                'customer_name' => 'Cliente '.$name,
                'status' => 'active',
                'plan_name' => 'Hosting anual',
                'data' => ['metadata' => ['category' => 'hosting', 'domain' => $name], 'category' => 'hosting', 'domain' => $name],
            ]);
        }

        $token = $user->createToken('hosting')->plainTextToken;
        $syncQueries = 0;
        DB::listen(function ($query) use (&$syncQueries): void
        {
            if (str_contains($query->sql, 'from `service_syncs`') || str_contains($query->sql, 'from "service_syncs"'))
            {
                $syncQueries++;
            }
        });

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/hosting')
            ->assertOk()
            ->assertJsonPath('stats.total', 3);

        $rows = collect($response->json('data.data'))->keyBy('domain');

        $this->assertSame('Cliente uno.test', $rows['uno.test']['customer_name']);
        $this->assertSame($enterprise->id, $rows['dos.test']['enterprise']['id']);
        $this->assertNull($rows['tres.test']['enterprise']);
        $this->assertNull($rows['tres.test']['customer_name']);
        $this->assertSame(1, $syncQueries);
    }

    public function test_presenter_list_item_still_resolves_a_subscription_for_one_domain(): void
    {
        [, $team] = $this->adminTeam();
        $server = Server::query()->create([
            'name' => 'Odin',
            'server_url' => 'odin.test',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $team->id,
        ]);
        $domain = Domain::query()->create([
            'domain' => 'solo.test',
            'server_id' => $server->id,
            'username' => 'solo',
            'plan' => 'revision_enthusiast',
            'suspended' => false,
        ]);
        ServiceSync::query()->create([
            'stripe_id' => 'sub_solo',
            'team_id' => $team->id,
            'customer_name' => 'Cliente Solo',
            'status' => 'active',
            'plan_name' => 'Hosting anual',
            'data' => ['category' => 'hosting', 'domain' => 'solo.test'],
        ]);

        $item = HostingAccountPresenter::listItem($domain);

        $this->assertSame('Cliente Solo', $item['customer_name']);
    }

    public function test_stripe_plan_catalog_is_cached_per_team(): void
    {
        $team = Team::factory()->create();
        config(['cashier.secret' => 'sk_test_cache_catalog']);
        Cache::flush();

        $gateway = new class extends StripeHostingPlanGateway
        {
            public int $fetches = 0;

            protected function fetchCatalog(string $secret): array
            {
                $this->fetches++;

                return [[
                    'price_id' => 'price_1',
                    'product_name' => 'Hosting',
                    'plan' => 'enthusiast',
                    'currency' => 'eur',
                    'interval' => 'month',
                    'interval_count' => 1,
                    'unit_amount' => 1000,
                    'whm_package' => null,
                ]];
            }
        };

        $first = $gateway->catalog($team);
        $second = $gateway->catalog($team);

        $this->assertSame($first, $second);
        $this->assertSame('price_1', $first[0]['price_id']);
        $this->assertSame(1, $gateway->fetches);
    }

    public function test_admin_can_link_and_unlink_a_hosting_client(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::query()->create([
            'name' => 'Odin',
            'server_url' => 'odin.test',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $team->id,
        ]);
        $enterprise = $this->enterprise($team);
        $domain = Domain::query()->create([
            'domain' => 'sincliente.test',
            'server_id' => $server->id,
            'username' => 'sincliente',
            'plan' => 'revision_enthusiast',
            'suspended' => false,
        ]);
        $gateway = new class extends StripeHostingPlanGateway
        {
            public function catalog(Team $team): array
            {
                return [];
            }
        };
        $this->app->instance(StripeHostingPlanGateway::class, $gateway);

        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/hosting/'.$domain->id.'/client', ['enterprise_id' => $enterprise->id])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.enterprise.id', $enterprise->id)
            ->assertJsonPath('data.enterprise.name', $enterprise->name);

        $domain->refresh();
        $this->assertNotNull($domain->service_id);
        $this->assertSame($enterprise->id, Service::withoutGlobalScopes()->find($domain->service_id)?->enterprise_id);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/hosting/'.$domain->id.'/client', ['enterprise_id' => null])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.enterprise', null);

        $this->assertNull($domain->fresh()->service_id);
    }

    public function test_admin_provisions_a_flex_account_and_mailbox(): void
    {
        [$user, $team] = $this->adminTeam();
        Server::factory()->create([
            'team_id' => $team->id,
            'name' => 'Huggin',
            'server_url' => 'huginn.revisionalpha.cloud',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $odin = Server::factory()->create([
            'team_id' => $team->id,
            'name' => 'Odin',
            'server_url' => 'odin.revisionalpha.cloud',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $enterprise = $this->enterprise($team);
        $this->seed([ContactStatusSeeder::class, LanguageSeeder::class]);
        Country::query()->updateOrCreate(['id' => 724], ['name' => 'Spain', 'code' => 'ES']);
        $admin = Contact::query()->create([
            'team_id' => $team->id,
            'name' => 'Admin Cliente',
            'email' => 'admin@cliente.test',
            'language' => 'es',
            'country' => 724,
            'creator_id' => $user->id,
            'status_id' => ContactStatus::query()->value('id') ?? 1,
            'current_enterprise_id' => $enterprise->id,
        ]);
        $admin->enterprises()->attach($enterprise->id, ['position' => ContactEnterprise::ROLES[0]]);
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('createAccount')
            ->once()
            ->withArgs(function (Server $server, string $username, string $domain, string $plan, string $password, ?string $contactEmail) use ($odin): bool
            {
                return $server->is($odin)
                    && $username === 'cliente'
                    && $domain === 'cliente.test'
                    && $plan === 'revision_flex'
                    && $contactEmail === 'admin@cliente.test';
            })
            ->andReturn(['success' => true]);
        $connector->shouldReceive('ensureSpfRecord')->once()->andReturn(['success' => true]);
        $connector->shouldReceive('createEmailAccount')
            ->once()
            ->withArgs(fn (Server $server, Domain $domain, string $local): bool => $local === 'info')
            ->andReturn(['success' => true]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('forServer')->andReturn($connector);
        });

        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting', [
                'enterprise_id' => $enterprise->id,
                'domain' => 'Cliente.Test',
                'username' => 'cliente',
                'mailboxes' => ['info'],
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('plan', 'Flex')
            ->assertJsonPath('data.domain', 'cliente.test')
            ->assertJsonPath('data.username', 'cliente')
            ->assertJsonPath('data.mailboxes.0.email', 'info@cliente.test')
            ->assertJsonPath('data.mailboxes.0.created', true);

        $this->assertDatabaseHas('domains', [
            'domain' => 'cliente.test',
            'username' => 'cliente',
            'plan' => 'revision_flex',
            'server_id' => $odin->id,
        ]);
        $this->assertSame(
            'admin@cliente.test',
            Domain::query()->where('domain', 'cliente.test')->first()?->data['email'] ?? null,
        );
    }

    public function test_google_mail_replaces_mx_and_skips_local_mailboxes(): void
    {
        [$user, $team] = $this->adminTeam();
        Server::factory()->create([
            'team_id' => $team->id,
            'name' => 'Odin',
            'server_url' => 'odin.revisionalpha.cloud',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $enterprise = $this->enterprise($team);
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('createAccount')->once()->andReturn(['success' => true]);
        $connector->shouldReceive('ensureSpfRecord')->once()->andReturn(['success' => true]);
        $connector->shouldReceive('createEmailAccount')->never();
        $connector->shouldReceive('updateMxRecords')
            ->once()
            ->withArgs(function (Server $server, Domain $domain, array $records): bool
            {
                return $domain->domain === 'correo.test'
                    && ($records[0]['target'] ?? '') === 'aspmx.l.google.com'
                    && count($records) === 5;
            })
            ->andReturn(['success' => true]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('forServer')->andReturn($connector);
        });

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->postJson('/api/hosting', [
                'enterprise_id' => $enterprise->id,
                'domain' => 'correo.test',
                'username' => 'correo',
                'mailboxes' => ['info'],
                'mail_provider' => 'google',
            ])
            ->assertCreated()
            ->assertJsonPath('data.mailboxes', [])
            ->assertJsonPath('data.mail_dns_configured', true);

        $this->assertSame('aspmx.l.google.com', Domain::query()->where('domain', 'correo.test')->first()?->data['mx_records'][0]['target'] ?? null);
    }

    public function test_provision_does_not_store_the_domain_when_cpanel_rejects_it(): void
    {
        [$user, $team] = $this->adminTeam();
        Server::factory()->create([
            'team_id' => $team->id,
            'name' => 'Odin',
            'server_url' => 'odin.revisionalpha.cloud',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $enterprise = $this->enterprise($team);
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('createAccount')->once()->andReturn([
            'success' => false,
            'error' => 'Sorry, unable to use package revision_flex. Verify that the package exists and that you have not exceeded your reseller restrictions.',
        ]);
        $connector->shouldReceive('ensureSpfRecord')->never();
        $connector->shouldReceive('createEmailAccount')->never();
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('forServer')->andReturn($connector);
        });

        Mail::fake();

        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting', [
                'enterprise_id' => $enterprise->id,
                'domain' => 'rechazado.test',
                'username' => 'rechazado',
                'mailboxes' => [],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No pudimos crear el hosting. El plan todavía no está disponible en el servidor. Avisamos al equipo para resolverlo.');

        Mail::assertSent(HostingFailureMail::class, function (HostingFailureMail $mail): bool
        {
            return $mail->hasTo('webmaster@revisionalpha.cloud')
                && str_contains($mail->technical, 'unable to use package');
        });

        $this->assertDatabaseMissing('domains', ['domain' => 'rechazado.test']);
    }

    public function test_admin_opens_a_team_hosting_account(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::query()->create([
            'name' => 'Odin',
            'server_url' => 'https://odin.test:2083',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $team->id,
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'plan' => 'revision_flex',
            'site_type' => 'WordPress',
            'php_version' => '8.3',
            'suspended' => false,
            'data' => [
                'email' => 'info@lizama.test',
                'email_accounts' => [
                    ['email' => 'info@lizama.test'],
                ],
            ],
        ]);
        $otherTeam = Team::factory()->create();
        $otherServer = Server::query()->create([
            'name' => 'Ajeno',
            'server_url' => 'https://ajeno.test:2083',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $otherTeam->id,
        ]);
        $other = Domain::query()->create([
            'domain' => 'ajeno.test',
            'server_id' => $otherServer->id,
            'username' => 'ajeno',
        ]);

        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/hosting/'.$domain->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.domain', 'lizama.test')
            ->assertJsonPath('data.plan', 'revision_flex')
            ->assertJsonPath('data.site_type', 'WordPress')
            ->assertJsonPath('data.php_version', '8.3')
            ->assertJsonPath('data.contact_email', 'info@lizama.test')
            ->assertJsonPath('data.emails.0.email', 'info@lizama.test');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/hosting/'.$other->id)
            ->assertNotFound();
    }

    public function test_hosting_detail_links_the_client_and_subscription(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::query()->create([
            'name' => 'Odin',
            'server_url' => 'https://odin.test:2083',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $team->id,
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
        ]);
        $this->app->instance(StripeHostingPlanGateway::class, new class extends StripeHostingPlanGateway
        {
            public function catalog(Team $team): array
            {
                return [];
            }
        });
        $enterprise = $this->enterprise($team);
        $enterprise->forceFill(['code' => 'cus_lizama'])->save();
        $sync = ServiceSync::query()->create([
            'stripe_id' => 'sub_lizama_hosting',
            'team_id' => $team->id,
            'customer_id' => 'cus_lizama',
            'status' => 'active',
            'plan_name' => 'Hosting lizama.test',
            'amount_total' => 19.9,
            'price_currency' => 'eur',
            'plan_interval' => 'month',
            'plan_interval_count' => 1,
            'data' => [
                'category' => 'hosting',
                'domain' => 'lizama.test',
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->getJson('/api/hosting/'.$domain->id)
            ->assertOk()
            ->assertJsonPath('data.enterprise.id', $enterprise->id)
            ->assertJsonPath('data.subscription.id', $sync->id)
            ->assertJsonPath('data.subscription.name', 'Hosting lizama.test')
            ->assertJsonPath('data.subscription.amount', 19.9)
            ->assertJsonPath('data.subscription.currency', 'eur')
            ->assertJsonPath('data.subscription.interval', '1 mes')
            ->assertJsonPath('data.subscription.status', 'active');
    }

    public function test_hosting_client_follows_the_subscription_owner(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::query()->create([
            'name' => 'Odin',
            'server_url' => 'https://odin.test:2083',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $team->id,
        ]);
        $assigned = $this->enterprise($team);
        $assigned->forceFill(['name' => 'Revision Alpha'])->save();
        $owner = $this->enterprise($team);
        $owner->forceFill(['name' => 'Lizama Abogados', 'code' => 'cus_lizama'])->save();
        $sync = ServiceSync::query()->create([
            'stripe_id' => 'sub_lizama_owner',
            'team_id' => $team->id,
            'customer_id' => 'cus_lizama',
            'status' => 'active',
            'plan_name' => 'Hosting lizama.test',
            'data' => [
                'category' => 'hosting',
                'domain' => 'lizama.test',
            ],
        ]);
        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $assigned->id,
            'subscription_id' => $sync->id,
            'operation' => 'sell',
            'description' => 'Hosting lizama.test',
            'data' => [],
            'responsible_id' => $user->id,
            'status' => 4,
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'service_id' => $service->id,
        ]);
        $this->app->instance(StripeHostingPlanGateway::class, new class extends StripeHostingPlanGateway
        {
            public function catalog(Team $team): array
            {
                return [];
            }
        });

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->getJson('/api/hosting/'.$domain->id)
            ->assertOk()
            ->assertJsonPath('data.enterprise.id', $owner->id)
            ->assertJsonPath('data.enterprise.name', 'Lizama Abogados')
            ->assertJsonPath('data.subscription.id', $sync->id);
    }

    public function test_admin_changes_the_account_and_mailbox_passwords(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'suspended' => false,
        ]);
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('changeAccountPassword')
            ->once()
            ->withArgs(fn (Server $server, Domain $account, string $password): bool => $password === 'Nueva-Clave-12!')
            ->andReturn(['success' => true]);
        $connector->shouldReceive('changeEmailPassword')
            ->once()
            ->withArgs(fn (Server $server, Domain $account, string $email, string $password): bool => $email === 'info@lizama.test' && $password === 'Otra-Clave-12!')
            ->andReturn(['success' => true]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('forServer')->andReturn($connector);
        });

        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting/'.$domain->id.'/password', [
                'password' => 'Nueva-Clave-12!',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('password', 'Nueva-Clave-12!');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting/'.$domain->id.'/email-password', [
                'email' => 'info@lizama.test',
                'password' => 'Otra-Clave-12!',
            ])
            ->assertOk()
            ->assertJsonPath('password', 'Otra-Clave-12!');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting/'.$domain->id.'/email-password', [
                'email' => 'otro@otro.test',
                'password' => 'Otra-Clave-12!',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Esa cuenta no pertenece a este dominio.');
    }

    public function test_collaborator_cannot_list_hosting(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'editor']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/hosting')
            ->assertForbidden();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting', [
                'enterprise_id' => 1,
                'domain' => 'no.test',
                'username' => 'no',
                'mailboxes' => [],
            ])
            ->assertForbidden();
    }

    public function test_flex_hosting_cannot_change_plan(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::query()->create([
            'name' => 'Odin',
            'server_url' => 'https://odin.test:2083',
            'username' => 'revision',
            'control_panel' => 'cpanel',
            'success' => true,
            'status_id' => ServerStatus::Active,
            'team_id' => $team->id,
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'plan' => 'revision_flex',
        ]);
        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/hosting/'.$domain->id)
            ->assertOk()
            ->assertJsonPath('data.can_change_plan', false)
            ->assertJsonPath('data.plans', []);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting/'.$domain->id.'/plan', [
                'plan' => 'rs-s3',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Flex no cambia de plan.');
    }

    public function test_plan_downgrade_requires_the_usage_to_fit(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'plan' => 'rs-s7',
            'data' => [
                'account_disk' => [
                    'used_mb' => 125,
                    'limit_mb' => 1024000,
                    'unlimited' => false,
                    'usage_percent' => 1,
                ],
            ],
        ]);
        $packages = [
            ['name' => 'rs-s7', 'quota_mb' => 1024000, 'unlimited' => false],
            ['name' => 'rs-s1', 'quota_mb' => 100, 'unlimited' => false],
            ['name' => 'rs-s3', 'quota_mb' => 1024, 'unlimited' => false],
            ['name' => 'Beginner', 'quota_mb' => 500, 'unlimited' => false],
            ['name' => 'revision_flex', 'quota_mb' => null, 'unlimited' => true],
        ];
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('phpVersion')->andReturn(['version' => null]);
        $connector->shouldReceive('siteType')->andReturn(['site_type' => null]);
        $connector->shouldReceive('listPlans')->andReturn([
            'success' => true,
            'plans' => ['rs-s7', 'rs-s1', 'rs-s3', 'Beginner', 'revision_flex'],
            'packages' => $packages,
        ]);
        $connector->shouldReceive('changePlan')
            ->once()
            ->withArgs(fn (Server $called, Domain $account, string $plan): bool => $plan === 'rs-s3')
            ->andReturn(['success' => true]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('supports')->andReturn(true);
            $mock->shouldReceive('forServer')->andReturn($connector);
        });
        $gateway = new class extends StripeHostingPlanGateway
        {
            public function catalog(Team $team): array
            {
                return [
                    [
                        'price_id' => 'price_s7',
                        'product_name' => 'Hosting S7',
                        'plan' => 'rs-s7',
                        'currency' => 'eur',
                        'interval' => 'month',
                        'interval_count' => 1,
                        'unit_amount' => 1990,
                        'whm_package' => 'rs-s7',
                    ],
                    [
                        'price_id' => 'price_s1',
                        'product_name' => 'Hosting S1',
                        'plan' => 'rs-s1',
                        'currency' => 'eur',
                        'interval' => 'month',
                        'interval_count' => 1,
                        'unit_amount' => 490,
                        'whm_package' => 'rs-s1',
                    ],
                    [
                        'price_id' => 'price_s3',
                        'product_name' => 'Hosting S3',
                        'plan' => 'rs-s3',
                        'currency' => 'eur',
                        'interval' => 'month',
                        'interval_count' => 1,
                        'unit_amount' => 990,
                        'whm_package' => 'rs-s3',
                    ],
                ];
            }
        };
        $this->app->instance(StripeHostingPlanGateway::class, $gateway);

        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/hosting/'.$domain->id)
            ->assertOk()
            ->assertJsonPath('data.can_change_plan', true)
            ->assertJsonPath('data.plans.0.name', 'rs-s1')
            ->assertJsonPath('data.plans.0.allowed', false)
            ->assertJsonPath('data.plans.1.name', 'rs-s3')
            ->assertJsonPath('data.plans.1.allowed', true)
            ->assertJsonPath('data.plans.2.name', 'rs-s7')
            ->assertJsonPath('data.plans.3.name', 'revision_flex')
            ->assertJsonCount(4, 'data.plans');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting/'.$domain->id.'/plan', [
                'plan' => 'rs-s1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'El uso actual no entra en la capacidad de ese plan.');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting/'.$domain->id.'/plan', [
                'plan' => 'rs-s3',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.plan', 'rs-s3');

        $this->assertSame('rs-s3', $domain->fresh()->plan);
    }

    public function test_plan_change_updates_the_stripe_subscription(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'plan' => 'rs-s7',
            'data' => [
                'account_disk' => [
                    'used_mb' => 10,
                    'limit_mb' => 1024000,
                    'unlimited' => false,
                ],
            ],
        ]);
        $sync = ServiceSync::query()->create([
            'stripe_id' => 'sub_lizama',
            'team_id' => $team->id,
            'status' => 'active',
            'plan_name' => 'Hosting S7',
            'amount_total' => 19.9,
            'price_currency' => 'eur',
            'plan_interval' => 'month',
            'plan_interval_count' => 1,
            'data' => [
                'category' => 'hosting',
                'domain' => 'lizama.test',
                'metadata' => ['category' => 'hosting', 'domain' => 'lizama.test', 'plan' => 'rs-s7'],
            ],
        ]);
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('listPlans')->andReturn([
            'success' => true,
            'plans' => ['rs-s7', 'rs-s3'],
            'packages' => [
                ['name' => 'rs-s7', 'quota_mb' => 1024000, 'unlimited' => false],
                ['name' => 'rs-s3', 'quota_mb' => 10240, 'unlimited' => false],
            ],
        ]);
        $connector->shouldReceive('changePlan')->once()->andReturn(['success' => true]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('supports')->andReturn(true);
            $mock->shouldReceive('forServer')->andReturn($connector);
        });
        $gateway = new class extends StripeHostingPlanGateway
        {
            /** @var list<array{0: string, 1: string, 2: string}> */
            public array $swaps = [];

            /** @var array<string, string> */
            public array $metadata = [];

            public function catalog(Team $team): array
            {
                return [[
                    'price_id' => 'price_s3',
                    'product_name' => 'Hosting S3',
                    'plan' => 'rs-s3',
                    'currency' => 'eur',
                    'interval' => 'month',
                    'interval_count' => 1,
                    'unit_amount' => 990,
                    'whm_package' => 'rs-s3',
                ]];
            }

            public function currentItem(Team $team, string $subscriptionId): ?array
            {
                return [
                    'item_id' => 'si_current',
                    'price_id' => 'price_s7',
                    'currency' => 'eur',
                    'interval' => 'month',
                    'interval_count' => 1,
                ];
            }

            public function swap(Team $team, string $subscriptionId, string $itemId, string $priceId): void
            {
                $this->swaps[] = [$subscriptionId, $itemId, $priceId];
            }

            public function replaceMetadata(Team $team, string $subscriptionId, array $metadata): bool
            {
                $this->metadata = $metadata;

                return true;
            }
        };
        $this->app->instance(StripeHostingPlanGateway::class, $gateway);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->postJson('/api/hosting/'.$domain->id.'/plan', ['plan' => 'rs-s3'])
            ->assertOk()
            ->assertJsonPath('data.plan', 'rs-s3');

        $sync->refresh();
        $this->assertSame([['sub_lizama', 'si_current', 'price_s3']], $gateway->swaps);
        $this->assertSame('rs-s3', $gateway->metadata['plan']);
        $this->assertSame('hosting', $gateway->metadata['type']);
        $this->assertSame('lizama.test', $sync->data['domain']);
        $this->assertSame('9.90', $sync->amount_total);
    }

    public function test_mailbox_quota_can_only_increase(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'suspended' => false,
            'data' => [
                'email_accounts' => [[
                    'email' => 'info@lizama.test',
                    'diskused_mb' => 4.3,
                    'diskquota_mb' => 50,
                    'unlimited' => false,
                ]],
            ],
        ]);
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('changeEmailQuota')
            ->once()
            ->withArgs(fn (Server $called, Domain $account, string $email, int $quota): bool => $email === 'info@lizama.test' && $quota === 100)
            ->andReturn(['success' => true]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('forServer')->andReturn($connector);
        });

        $token = $user->createToken('hosting')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting/'.$domain->id.'/email-quota', [
                'email' => 'info@lizama.test',
                'quota_mb' => 40,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La nueva cuota tiene que ser mayor que la actual.');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/hosting/'.$domain->id.'/email-quota', [
                'email' => 'info@lizama.test',
                'quota_mb' => 100,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $saved = $domain->fresh()->getCachedEmailAccounts()[0];
        $this->assertSame(100, $saved['diskquota_mb']);
        $this->assertFalse($saved['unlimited']);
    }

    public function test_hosting_detail_detects_php_and_site_type_when_they_are_missing(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'site_type' => null,
            'php_version' => null,
        ]);
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('phpVersion')->once()->andReturn(['success' => true, 'version' => '8.2']);
        $connector->shouldReceive('siteType')->once()->andReturn(['success' => true, 'site_type' => 'WordPress']);
        $connector->shouldReceive('listPlans')->andReturn(['success' => true, 'plans' => [], 'packages' => []]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('supports')->andReturn(true);
            $mock->shouldReceive('forServer')->andReturn($connector);
        });

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->getJson('/api/hosting/'.$domain->id)
            ->assertOk()
            ->assertJsonPath('data.php_version', '8.2')
            ->assertJsonPath('data.site_type', 'WordPress');

        $saved = $domain->fresh();
        $this->assertSame('8.2', $saved->php_version);
        $this->assertSame('WordPress', $saved->site_type);
    }

    public function test_cpanel_session_returns_a_one_time_login_url(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'server_url' => 'cpanel.test',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'suspended' => false,
        ]);
        Http::fake([
            'https://cpanel.test:2087/json-api/create_user_session*' => Http::response([
                'metadata' => ['result' => 1, 'reason' => 'Created session'],
                'data' => [
                    'url' => 'https://cpanel.test:2083/cpsess123/login/?session=abc',
                    'service' => 'cpaneld',
                ],
            ]),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->postJson('/api/hosting/'.$domain->id.'/session', ['service' => 'cpanel'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('url', 'https://cpanel.test:2083/cpsess123/login/?session=abc');

        Http::assertSent(function ($request): bool
        {
            return str_contains($request->url(), '/json-api/create_user_session')
                && ($request['user'] ?? null) === 'lizama'
                && ($request['service'] ?? null) === 'cpaneld'
                && (int) ($request['api.version'] ?? 0) === 1;
        });
    }

    public function test_webmail_session_uses_the_webmail_service(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'server_url' => 'cpanel.test',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
        ]);
        Http::fake([
            'https://cpanel.test:2087/json-api/create_user_session*' => Http::response([
                'metadata' => ['result' => 1, 'reason' => 'Created session'],
                'data' => [
                    'url' => 'https://cpanel.test:2096/cpsess123/login/?session=mail',
                ],
            ]),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->postJson('/api/hosting/'.$domain->id.'/session', ['service' => 'webmail'])
            ->assertOk()
            ->assertJsonPath('url', 'https://cpanel.test:2096/cpsess123/login/?session=mail');

        Http::assertSent(fn ($request): bool => ($request['service'] ?? null) === 'webmaild');
    }

    public function test_session_rejects_a_login_url_for_another_host(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'server_url' => 'cpanel.test',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
        ]);
        Http::fake([
            'https://cpanel.test:2087/json-api/create_user_session*' => Http::response([
                'metadata' => ['result' => 1, 'reason' => 'Created session'],
                'data' => [
                    'url' => 'https://evil.test:2083/cpsess123/login/?session=abc',
                ],
            ]),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->postJson('/api/hosting/'.$domain->id.'/session', ['service' => 'cpanel'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonMissing(['url' => 'https://evil.test:2083/cpsess123/login/?session=abc']);
    }

    public function test_session_rejects_an_unknown_service_without_calling_whm(): void
    {
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
        ]);
        Http::fake();

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->postJson('/api/hosting/'.$domain->id.'/session', ['service' => 'whm'])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_mailbox_can_be_created(): void
    {
        Queue::fake();
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'suspended' => false,
            'data' => [],
        ]);
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('createEmailAccount')
            ->once()
            ->withArgs(fn (Server $called, Domain $account, string $local): bool => $local === 'info')
            ->andReturn(['success' => true]);
        $connector->shouldReceive('listEmailAccounts')->once()->andReturn([
            'success' => true,
            'emails' => [[
                'email' => 'info@lizama.test',
                'diskused_mb' => 0,
                'diskquota_mb' => 250,
                'unlimited' => false,
                'usage_percent' => 0,
            ]],
        ]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('supports')->andReturn(true);
            $mock->shouldReceive('forServer')->andReturn($connector);
        });

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->postJson('/api/hosting/'.$domain->id.'/emails', [
                'email' => 'Info',
                'password' => 'ClaveSegura1!',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('email', 'info@lizama.test');

        $this->assertSame('info@lizama.test', $domain->fresh()->data['email_accounts'][0]['email']);
        Queue::assertPushed(\App\Jobs\RefreshDomainDataJob::class);
    }

    public function test_spf_include_is_added_to_the_existing_record(): void
    {
        Queue::fake();
        [$user, $team] = $this->adminTeam();
        $server = Server::factory()->create([
            'team_id' => $team->id,
            'control_panel' => 'cpanel',
            'encrypted_token' => 'test-token',
            'data' => [
                'provisioning_spf' => 'v=spf1 include:spf.revisionalpha.com -all',
            ],
        ]);
        $domain = Domain::query()->create([
            'domain' => 'lizama.test',
            'server_id' => $server->id,
            'username' => 'lizama',
            'data' => [
                'public_spf_check' => [
                    'exists' => true,
                    'has_mailbaby' => false,
                    'record' => 'v=spf1 ip4:66.70.189.5 -all',
                ],
            ],
        ]);
        $merged = 'v=spf1 ip4:66.70.189.5 include:spf.revisionalpha.com -all';
        $connector = \Mockery::mock(ControlPanelConnector::class);
        $connector->shouldReceive('ensureSpfRecord')
            ->once()
            ->withArgs(function (Server $called, Domain $account, string $record) use ($server, $domain): bool
            {
                return $called->is($server)
                    && $account->is($domain)
                    && $record === 'v=spf1 include:spf.revisionalpha.com -all';
            })
            ->andReturn(['success' => true]);
        $connector->shouldReceive('getSpfRecords')->once()->andReturn([
            'success' => true,
            'records' => [[
                'line' => 12,
                'text' => $merged,
            ]],
        ]);
        $this->mock(ControlPanelManager::class, function ($mock) use ($connector)
        {
            $mock->shouldReceive('supports')->andReturn(true);
            $mock->shouldReceive('forServer')->andReturn($connector);
        });

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('hosting')->plainTextToken)
            ->postJson('/api/hosting/'.$domain->id.'/spf')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('record', $merged);

        $saved = $domain->fresh()->data['public_spf_check'];
        $this->assertTrue($saved['has_mailbaby']);
        $this->assertSame($merged, $saved['record']);
    }

    private function enterprise(Team $team): Enterprise
    {
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);

        return Enterprise::withoutEvents(fn () => Enterprise::factory()->forTeam($team->id)->create([
            'type_id' => 1,
            'status_id' => 1,
            'payment_type_id' => null,
            'invoice_type_id' => null,
        ]));
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function adminTeam(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return [$user, $team];
    }
}
