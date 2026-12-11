<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Enterprise;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\User;
use App\Services\Billing\ServiceSyncImporter;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ServiceSubscriptionSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_linked_service_takes_the_subscription_price_period_and_name(): void
    {
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $currency = Currency::query()->create([
            'code' => 'ARS',
            'name' => 'Peso',
            'symbol' => '$',
            'status' => true,
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Actibiz',
            'code' => 'cus_actibiz',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $sync = ServiceSync::query()->create([
            'stripe_id' => 'sub_hosting',
            'team_id' => $team->id,
            'customer_id' => 'cus_actibiz',
            'status' => 'active',
            'plan_name' => 'Hosting Beginner',
            'plan_interval' => 'month',
            'plan_interval_count' => 1,
            'price_currency' => 'ars',
            'amount_total' => 17233.28,
            'current_period_end' => '2026-11-30 00:00:00',
            'raw_payload' => [
                'description' => 'Hosting ACTIBIZ.COM.AR',
                'items' => ['data' => [['price' => ['product' => ['name' => 'Hosting Beginner']]]]],
            ],
        ]);

        $mirror = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'subscription_id' => $sync->id,
            'operation' => 'sell',
            'description' => 'Actualizado 12/2025',
            'data' => [],
            'currency_id' => $currency->id,
            'price' => 100,
            'discount' => 0,
            'frequency' => 12,
            'next_billing' => '2026-04-30',
            'status' => 1,
        ]);

        $extra = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'subscription_id' => $sync->id,
            'operation' => 'sell',
            'description' => 'Casilla extra',
            'data' => [],
            'currency_id' => $currency->id,
            'price' => 500,
            'discount' => 0,
            'frequency' => 1,
            'status' => 4,
        ]);

        app(ServiceSyncImporter::class)->syncLinkedServices($sync);

        $mirror->refresh();
        $extra->refresh();

        $this->assertSame('Hosting Beginner · ACTIBIZ.COM.AR', $mirror->description);
        $this->assertEquals(17233.28, (float) $mirror->price);
        $this->assertSame(1, (int) $mirror->frequency);
        $this->assertSame('2026-11-30', $mirror->next_billing->toDateString());
        $this->assertSame(4, (int) $mirror->status);
        $this->assertSame('Casilla extra', $extra->description);
        $this->assertEquals(500.0, (float) $extra->price);
    }
}
