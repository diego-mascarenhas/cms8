<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\Country;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Service;
use App\Models\StripeSubscription;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientRosterApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_roster_lists_clients_with_consumption_login_and_renewal(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            CurrencySeeder::class,
            InvoiceTypeSeeder::class,
            ContactStatusSeeder::class,
            LanguageSeeder::class,
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        Country::query()->updateOrCreate(['id' => 32], ['name' => 'Argentina', 'code' => 'AR']);

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Norte Studio',
            'code' => 'cus_roster',
            'type_id' => 1,
            'status_id' => 1,
            'country' => 'ES',
            'responsible_id' => $user->id,
        ]);
        Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Proveedor Sur',
            'type_id' => 2,
            'status_id' => 1,
        ]);

        $member = User::factory()->create();
        $access = $member->createToken('app');
        $access->accessToken->forceFill(['last_used_at' => '2026-11-01 10:00:00'])->save();

        $leadId = \App\Models\ContactStatus::query()->where('name', 'Lead')->value('id');
        $contact = Contact::query()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'email' => 'ana@norte.test',
            'language' => 'es',
            'country' => 32,
            'creator_id' => $user->id,
            'status_id' => $leadId,
            'user_id' => $member->id,
        ]);
        $contact->enterprises()->attach($client->id, ['position' => 'Administrador']);

        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $client->id,
            'operation' => 'sell',
            'description' => 'Hosting',
            'status' => 1,
        ]);
        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $client->id,
            'operation' => 'sell',
            'description' => 'Dominio',
            'status' => 1,
        ]);
        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $client->id,
            'subscription_id' => 9,
            'operation' => 'sell',
            'description' => 'Espejo de suscripción',
            'status' => 1,
        ]);

        StripeSubscription::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'stripe_id' => 'sub_roster',
            'customer_id' => 'cus_roster',
            'status' => 'active',
            'plan_name' => 'Hosting anual',
            'price_currency' => 'eur',
            'amount_total' => 49,
            'current_period_end' => '2027-03-15 00:00:00',
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_roster_usage',
            'customer_id' => 'cus_roster',
            'billing_reason' => 'manual',
            'currency' => 'eur',
            'total' => 3.5,
            'invoice_created_at' => '2026-10-01 00:00:00',
            'raw_payload' => [
                'lines' => [
                    'data' => [
                        ['description' => 'Tokens'],
                    ],
                ],
            ],
        ]);

        $eur = \App\Models\Currency::query()->where('code', 'EUR')->firstOrFail();
        Invoice::query()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'operation' => 'sell',
            'number' => '0001',
            'date' => '2026-10-01',
            'gross_amount' => 10,
            'total_amount' => 10,
            'balance' => 10,
            'status' => 1,
            'type_id' => 1,
            'currency_id' => $eur->id,
        ]);

        $token = $user->createToken('roster')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Norte Studio')
            ->assertJsonPath('data.data.0.plan', 'Hosting anual')
            ->assertJsonPath('data.data.0.amount', '49,00 EUR')
            ->assertJsonPath('data.data.0.services_count', 2)
            ->assertJsonPath('data.data.0.renewal', '2027-03-15')
            ->assertJsonPath('data.data.0.consumption', 'Tokens')
            ->assertJsonPath('data.data.0.consumption_amount', '3,50 EUR')
            ->assertJsonPath('data.data.0.balance', '10,00')
            ->assertJsonPath('data.data.0.administrator.name', 'Ana')
            ->assertJsonPath('data.summary.clients', 1)
            ->assertJsonPath('data.summary.active', 0)
            ->assertJsonPath('data.summary.with_consumption', 1)
            ->assertJsonPath('data.summary.with_renewal', 1)
            ->assertJsonPath('data.data.0.contact.id', $contact->id)
            ->assertJsonPath('data.data.0.contact.email', 'ana@norte.test')
            ->assertJsonPath('data.data.0.contact.status.name', 'Lead')
            ->assertJsonPath('data.data.0.contact.sentiment', null)
            ->assertJsonPath('data.data.0.last_login', '2026-11-01T10:00:00+00:00');

        $other = Contact::query()->create([
            'team_id' => $team->id,
            'name' => 'Crolina',
            'surname' => 'Devoto',
            'email' => 'crolina@norte.test',
            'language' => 'es',
            'country' => 32,
            'creator_id' => $user->id,
            'status_id' => $leadId,
        ]);
        $other->enterprises()->attach($client->id, ['position' => 'Usuario']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster')
            ->assertOk()
            ->assertJsonPath('data.data.0.administrator.name', 'Ana')
            ->assertJsonPath('data.data.0.contact.id', $contact->id)
            ->assertJsonPath('data.data.0.contact.email', 'ana@norte.test');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?status=2')
            ->assertOk()
            ->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.summary.clients', 1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?status=1')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Norte Studio');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?filter=active')
            ->assertOk()
            ->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.summary.clients', 1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?filter=consumption')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Norte Studio')
            ->assertJsonPath('data.summary.with_consumption', 1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?filter=renewal&search=Norte')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Norte Studio');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?filter=renewal&search=Proveedor')
            ->assertOk()
            ->assertJsonPath('data.total', 0);
    }

    public function test_administrator_stays_on_their_own_client_when_they_are_also_a_team_client(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            ContactStatusSeeder::class,
            LanguageSeeder::class,
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        Country::query()->updateOrCreate(['id' => 32], ['name' => 'Argentina', 'code' => 'AR']);

        $north = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Norte Studio',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $south = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Sur Studio',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $otherCompanyAdmin = User::factory()->withPersonalTeam()->create();
        $otherCompanyAdmin->assignRole('admin');
        $team->users()->attach($otherCompanyAdmin, ['role' => 'client']);

        $leadId = \App\Models\ContactStatus::query()->where('name', 'Lead')->value('id');
        $gonzalo = Contact::query()->create([
            'team_id' => $team->id,
            'name' => 'Gonzalo',
            'surname' => 'Frery',
            'email' => 'gonzalo@norte.test',
            'language' => 'es',
            'country' => 32,
            'creator_id' => $user->id,
            'status_id' => $leadId,
            'user_id' => $otherCompanyAdmin->id,
            'current_enterprise_id' => $north->id,
        ]);
        $carolina = Contact::query()->create([
            'team_id' => $team->id,
            'name' => 'Crolina',
            'surname' => 'Devoto',
            'email' => 'crolina@norte.test',
            'language' => 'es',
            'country' => 32,
            'creator_id' => $user->id,
            'status_id' => $leadId,
        ]);
        $emilio = Contact::query()->create([
            'team_id' => $team->id,
            'name' => 'Emilio',
            'surname' => 'Arcioni',
            'email' => 'emilio@sur.test',
            'language' => 'es',
            'country' => 32,
            'creator_id' => $user->id,
            'status_id' => $leadId,
            'current_enterprise_id' => $south->id,
        ]);
        $gonzalo->enterprises()->attach($north->id, ['position' => 'Administrador']);
        $gonzalo->enterprises()->attach($south->id, ['position' => 'Usuario']);
        $carolina->enterprises()->attach($north->id, ['position' => 'Usuario']);
        $emilio->enterprises()->attach($south->id, ['position' => 'Administrador']);

        $token = $user->createToken('roster-admin')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?search=Norte')
            ->assertOk()
            ->assertJsonPath('data.data.0.administrator.name', 'Gonzalo Frery')
            ->assertJsonPath('data.data.0.contact.id', $gonzalo->id)
            ->assertJsonPath('data.data.0.contact.user.staff', false);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?search=Sur')
            ->assertOk()
            ->assertJsonPath('data.data.0.administrator.name', 'Emilio Arcioni')
            ->assertJsonPath('data.data.0.contact.id', $emilio->id);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?search=Devoto')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Norte Studio')
            ->assertJsonPath('data.data.0.contact.id', $carolina->id)
            ->assertJsonPath('data.data.0.contact.email', 'crolina@norte.test');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?search=crolina@norte.test')
            ->assertOk()
            ->assertJsonPath('data.data.0.contact.id', $carolina->id);
    }

    public function test_roster_can_include_every_type_and_search_by_contact_email(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            ContactStatusSeeder::class,
            LanguageSeeder::class,
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $alliance = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'DOA',
            'type_id' => 3,
            'status_id' => 2,
            'responsible_id' => $user->id,
        ]);
        $contact = Contact::query()->create([
            'team_id' => $team->id,
            'name' => 'Ines',
            'surname' => 'Escobar',
            'email' => 'iescobar@estudiodoa.com',
            'language' => 'es',
            'creator_id' => $user->id,
        ]);
        $contact->enterprises()->attach($alliance->id, ['position' => 'Administrador']);

        $token = $user->createToken('roster-admin')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?status=2&search=iescobar@estudiodoa.com')
            ->assertOk()
            ->assertJsonPath('data.total', 0);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?status=2&type=all&search=iescobar@estudiodoa.com')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $alliance->id)
            ->assertJsonPath('data.data.0.name', 'DOA')
            ->assertJsonPath('data.data.0.contact.email', 'iescobar@estudiodoa.com');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?status=2&type=all&search=Ines')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $alliance->id);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?status=2&type=all&search=Escobar')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $alliance->id);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises/roster?status=2&type=all&search=Ines Escobar')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $alliance->id);
    }
}
