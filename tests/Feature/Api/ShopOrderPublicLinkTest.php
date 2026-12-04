<?php

namespace Tests\Feature\Api;

use App\Models\Communication;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Currency;
use App\Models\Module;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShopOrderPublicLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CurrencySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);
    }

    public function test_a_public_link_hides_supplier_cost_and_stays_the_same(): void
    {
        [$user, $team, $token] = $this->adminWithShopModules();
        $contact = $this->contactFor($user, $team);
        $order = $this->orderFor($team, $contact);

        $first = $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('Origin', 'http://localhost:3007')
            ->postJson('/api/shop/orders/'.$order->id.'/public-link')
            ->assertOk()
            ->assertJsonPath('data.public_url', fn (string $url): bool => str_starts_with($url, 'http://localhost:3007/p/order/'));

        $publicToken = (string) $first->json('data.token');
        $this->assertSame(48, strlen($publicToken));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/'.$order->id.'/public-link')
            ->assertOk()
            ->assertJsonPath('data.token', $publicToken);

        $this->getJson('/api/shop/orders/public/'.$publicToken)
            ->assertOk()
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.business_name', 'Tango Supplier')
            ->assertJsonPath('data.items.0.name', 'NALGA')
            ->assertJsonPath('data.items.0.line_total', 100)
            ->assertJsonMissing(['supplier_name' => 'golomax'])
            ->assertJsonMissing(['supplier_price' => 10]);

        $this->getJson('/api/shop/orders/public/'.str_repeat('a', 48))
            ->assertNotFound();
    }

    public function test_the_email_uses_the_client_logo_when_the_business_has_one(): void
    {
        Queue::fake();
        [$user, $team, $token] = $this->adminWithShopModules();
        $this->senderFor($team);
        Storage::fake('public');
        $path = 'business/'.$team->id.'/logo.png';
        Storage::disk('public')->put($path, 'logo');
        $team->setSetting('business_config', [
            'business_name' => 'Tango Supplier',
            '_logo' => [
                'path' => $path,
                'original_name' => 'logo.png',
            ],
        ], [
            'type' => 'json',
            'group' => 'business-config',
        ]);

        $order = $this->orderFor($team->fresh(), $this->contactFor($user, $team));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('Origin', 'http://localhost:3007')
            ->postJson('/api/shop/orders/'.$order->id.'/email')
            ->assertOk()
            ->assertJsonPath('data.email', $order->contact->email);

        $message = (string) Communication::query()->firstOrFail()->message;
        $this->assertStringContainsString('/storage/'.$path, $message);
        $this->assertStringContainsString('http://localhost:3007/p/order/', $message);
        $this->assertStringNotContainsString('golomax', $message);
        $this->assertStringNotContainsString('logo-estimator-pluma.png', $message);
    }

    public function test_the_email_uses_the_app_logo_when_the_business_has_none(): void
    {
        Queue::fake();
        [$user, $team, $token] = $this->adminWithShopModules();
        $this->senderFor($team);
        $order = $this->orderFor($team, $this->contactFor($user, $team));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('Origin', 'http://localhost:3007')
            ->postJson('/api/shop/orders/'.$order->id.'/email', [
                'app_logo_url' => 'http://localhost:3007/logo-tango-supplier.svg',
            ])
            ->assertOk();

        $message = (string) Communication::query()->firstOrFail()->message;
        $this->assertStringContainsString('http://localhost:3007/logo-tango-supplier.svg', $message);
    }

    public function test_a_logged_in_teammate_does_not_count_as_a_visit_and_a_guest_can_accept(): void
    {
        [$user, $team, $token] = $this->adminWithShopModules();
        $order = $this->orderFor($team, $this->contactFor($user, $team));
        $publicToken = (string) $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/'.$order->id.'/public-link')
            ->assertOk()
            ->json('data.token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/shop/orders/public/'.$publicToken)
            ->assertOk()
            ->assertJsonPath('data.accepted_at', null);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/shop/orders/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.public_activity.opened_count', 0)
            ->assertJsonPath('data.public_activity.accepted_at', null);

        $this->flushHeaders();
        auth()->logout();
        auth('web')->logout();
        auth()->forgetGuards();
        $this->getJson('/api/shop/orders/public/'.$publicToken)->assertOk();
        $this->getJson('/api/shop/orders/public/'.$publicToken)->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/shop/orders/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.public_activity.opened_count', 1);

        $accepted = $this->postJson('/api/shop/orders/public/'.$publicToken.'/accept')
            ->assertOk()
            ->json('data.accepted_at');
        $this->assertNotEmpty($accepted);

        $this->postJson('/api/shop/orders/public/'.$publicToken.'/accept')
            ->assertOk()
            ->assertJsonPath('data.accepted_at', $accepted);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/shop/orders/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.public_activity.opened_count', 1)
            ->assertJsonPath('data.public_activity.accepted_at', $accepted);
    }

    public function test_email_requires_a_contact_address_and_a_sender(): void
    {
        [$user, $team, $token] = $this->adminWithShopModules();
        $contact = $this->contactFor($user, $team);
        $contact->forceFill(['email' => null])->save();
        $order = $this->orderFor($team, $contact->fresh());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/'.$order->id.'/email')
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'Este pedido no tiene email.');

        $contact->forceFill(['email' => 'ana@norte.test'])->save();
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/'.$order->id.'/email')
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'Configurá el remitente de email en Configuración antes de enviar.');
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: string}
     */
    private function adminWithShopModules(): array
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        foreach (['products', 'orders'] as $key)
        {
            Module::query()->firstOrCreate(
                ['key' => $key],
                [
                    'name' => ucfirst($key),
                    'icon' => 'shopping-cart',
                    'description' => $key,
                    'is_core' => false,
                    'status' => 1,
                ],
            );
        }

        $this->enableTeamModules($team, ['products', 'orders']);
        $team->setSetting('business_config', [
            'business_name' => 'Tango Supplier',
        ], [
            'type' => 'json',
            'group' => 'business-config',
        ]);

        return [$user->fresh(), $team->fresh(), $user->createToken('idoneo-shop-test')->plainTextToken];
    }

    private function senderFor(\App\Models\Team $team): void
    {
        $team->setSetting('mail_from_name', 'Tango Supplier');
        $team->setSetting('mail_from_address', 'pedidos@tango.test');
    }

    private function contactFor(User $user, \App\Models\Team $team): Contact
    {
        return Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'surname' => 'García',
            'email' => 'ana-'.$user->id.'@norte.test',
            'language' => 'es',
            'status_id' => ContactStatus::query()->where('name', 'Lead')->value('id'),
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
    }

    private function orderFor(\App\Models\Team $team, Contact $contact): Order
    {
        return Order::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'order_number' => 'PED-'.$team->id.'-'.$contact->id,
            'contact_id' => $contact->id,
            'total_amount' => 100,
            'currency_id' => Currency::query()->where('code', 'ARS')->value('id'),
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'metadata' => [
                'items' => [[
                    'name' => 'NALGA',
                    'quantity' => 2,
                    'unit_price' => 50,
                    'supplier_name' => 'golomax',
                    'supplier_price' => 10,
                ]],
            ],
        ]);
    }
}
