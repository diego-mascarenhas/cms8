<?php

namespace Tests\Feature;

use App\Enums\ExternalProvider;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\ContactSyncMapping;
use App\Models\ExternalAccount;
use App\Models\User;
use App\Services\WebDavApiClient;
use App\Services\WebDavIntegrationService;
use App\Sync\Providers\WebDavContactSyncProvider;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WebDavContactSyncProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);
    }

    public function test_rebinds_mapping_when_contact_already_linked_to_another_external_id(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $account = ExternalAccount::query()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'provider' => ExternalProvider::WebDav,
            'provider_user_id' => 'sync@example.com',
            'access_token' => encrypt('secret'),
        ]);

        $contact = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Existing',
            'email' => 'existing@example.com',
            'phone' => '600000001',
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'status_id' => ContactStatus::query()->orderBy('id')->value('id'),
            'country' => 724,
            'language' => 'es',
        ]);

        ContactSyncMapping::query()->create([
            'external_account_id' => $account->id,
            'external_id' => 'old-uid-aaaa',
            'contact_id' => $contact->id,
            'last_synced_at' => now()->subDay(),
        ]);

        $api = Mockery::mock(WebDavApiClient::class);
        $api->shouldReceive('listContacts')
            ->once()
            ->with('sync@example.com')
            ->andReturn([
                [
                    'uid' => 'new-uid-bbbb',
                    'name' => 'Existing',
                    'email' => 'existing@example.com',
                    'phone' => '+34600000001',
                ],
            ]);

        $integration = Mockery::mock(WebDavIntegrationService::class);
        $integration->shouldReceive('davEmail')
            ->once()
            ->with(Mockery::type(ExternalAccount::class))
            ->andReturn('sync@example.com');

        $provider = new WebDavContactSyncProvider($integration, $api);
        $result = $provider->sync($account);

        $this->assertSame(1, $result['upserted_count']);
        $this->assertDatabaseCount('contact_sync_mappings', 1);
        $this->assertDatabaseHas('contact_sync_mappings', [
            'external_account_id' => $account->id,
            'contact_id' => $contact->id,
            'external_id' => 'new-uid-bbbb',
        ]);
        $this->assertDatabaseMissing('contact_sync_mappings', [
            'external_account_id' => $account->id,
            'external_id' => 'old-uid-aaaa',
        ]);
    }
}
