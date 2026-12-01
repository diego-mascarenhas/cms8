<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\Currency;
use App\Models\Notification;
use App\Models\NotificationType;
use App\Models\Order;
use App\Models\Team;
use App\Models\User;
use App\Services\AssistantToolsService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantOutreachSendToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CountrySeeder::class);
        $this->seed(LanguageSeeder::class);
        $this->seed(ContactStatusSeeder::class);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);

        NotificationType::query()->firstOrCreate(
            ['name' => 'General Message'],
            ['description' => 'General', 'status' => 1],
        );
    }

    public function test_send_tools_are_registered(): void
    {
        $names = array_map(
            fn (array $def) => (string) $def['name'],
            app(AssistantToolsService::class)->getDefinitions(),
        );

        foreach ([
            'send_contact_outreach',
            'send_client_access_link',
            'send_order_whatsapp_quote',
        ] as $tool)
        {
            $this->assertContains($tool, $names);
        }
    }

    public function test_send_contact_outreach_email_logs_interaction(): void
    {
        Queue::fake();
        $user = $this->createAdminWithTeam();
        $contact = Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => 'Ana',
            'surname' => 'Cliente',
            'email' => 'ana@example.com',
            'phone' => 34612345678,
        ]);

        $out = $this->assistantTools($user)->execute('send_contact_outreach', [
            'contact_id' => $contact->id,
            'channel' => 'email',
            'subject' => 'Recordatorio de pago',
            'message' => 'Hola Ana, te recordamos el saldo pendiente.',
        ]);

        $this->assertStringContainsString('Email sent to Ana Cliente', $out);
        $this->assertTrue(
            ContactInteraction::withoutGlobalScopes()
                ->where('contact_id', $contact->id)
                ->where('user_id', $user->id)
                ->exists(),
        );
        $this->assertTrue(
            Notification::withoutGlobalScopes()
                ->where('contact_id', $contact->id)
                ->where('subject', 'Recordatorio de pago')
                ->exists(),
        );
    }

    public function test_send_contact_outreach_whatsapp_uses_gateway(): void
    {
        $user = $this->createAdminWithTeam();
        config(['whatsapp.driver' => 'twilio']);
        config(['whatsapp.customer_service_window.enabled' => false]);
        $user->currentTeam->setSetting('whatsapp_driver', 'twilio', ['group' => 'chat']);

        $contact = Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => 'Ana',
            'surname' => 'WA',
            'email' => 'ana.wa@example.com',
            'phone' => 5491112345678,
        ]);

        $sent = [];
        $this->bindFakeWhatsAppGateway($sent);

        $out = $this->assistantTools($user)->execute('send_contact_outreach', [
            'contact_id' => $contact->id,
            'channel' => 'whatsapp',
            'message' => 'Hola Ana, te escribo por el pedido.',
        ]);

        $this->assertStringContainsString('Whatsapp sent to Ana WA', $out);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('5491112345678', (string) $sent[0]['to']);
        $this->assertStringContainsString('te escribo por el pedido', (string) $sent[0]['message']);
    }

    public function test_send_client_access_link_creates_user_and_sends_email(): void
    {
        Queue::fake();
        $user = $this->createAdminWithTeam();
        $contact = Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => 'Ana',
            'surname' => 'Portal',
            'email' => 'ana.portal@example.com',
            'phone' => 34699887766,
            'user_id' => null,
        ]);

        $out = $this->assistantTools($user)->execute('send_client_access_link', [
            'contact_id' => $contact->id,
            'channel' => 'email',
            'hours_valid' => 48,
        ]);

        $this->assertStringContainsString('Client access link sent by email', $out);
        $this->assertStringContainsString('login_url', $out);
        $this->assertStringContainsString('/login/token/', $out);

        $contact->refresh();
        $this->assertNotNull($contact->user_id);
        $client = User::query()->find($contact->user_id);
        $this->assertNotNull($client);
        $this->assertSame('ana.portal@example.com', $client->email);
        $this->assertTrue($client->hasRole('client'));
        $this->assertTrue(
            Notification::withoutGlobalScopes()
                ->where('contact_id', $contact->id)
                ->where('subject', 'Acceso a '.$user->currentTeam->name)
                ->exists(),
        );
    }

    public function test_send_order_whatsapp_quote_sends_summary(): void
    {
        $user = $this->createAdminWithTeam();
        config(['whatsapp.driver' => 'twilio']);
        config(['whatsapp.customer_service_window.enabled' => false]);
        $user->currentTeam->setSetting('whatsapp_driver', 'twilio', ['group' => 'chat']);

        $currencyId = Currency::query()->firstOrCreate(
            ['code' => 'ARS'],
            ['name' => 'Peso', 'symbol' => '$', 'status' => 1],
        )->id;

        $order = Order::withoutGlobalScopes()->create([
            'team_id' => $user->currentTeam->id,
            'store_id' => null,
            'order_number' => 'WA-AGENT-01',
            'contact_id' => null,
            'total_amount' => 13800,
            'currency_id' => $currencyId,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'notes' => null,
            'metadata' => [
                'phone' => '5491112345678',
                'items' => [
                    [
                        'product_id' => 1,
                        'name' => 'Bujía de iridio',
                        'quantity' => 2,
                        'unit_price' => 6900,
                        'line_total' => 13800,
                    ],
                ],
            ],
        ]);

        $sent = [];
        $this->bindFakeWhatsAppGateway($sent);

        $out = $this->assistantTools($user)->execute('send_order_whatsapp_quote', [
            'order_id' => $order->id,
        ]);

        $this->assertStringContainsString('Order quote sent by WhatsApp', $out);
        $this->assertStringContainsString('5491112345678', $out);
        $this->assertCount(1, $sent);
        $this->assertSame('5491112345678', $sent[0]['to']);
        $this->assertStringContainsString('Cotización actualizada', $sent[0]['message']);
        $this->assertStringContainsString('Bujía de iridio', $sent[0]['message']);
    }

    public function test_send_contact_outreach_requires_subject_for_email(): void
    {
        $user = $this->createAdminWithTeam();
        $contact = Contact::factory()->create([
            'team_id' => $user->currentTeam->id,
            'creator_id' => $user->id,
            'name' => 'Ana',
            'email' => 'ana.subject@example.com',
        ]);

        $out = $this->assistantTools($user)->execute('send_contact_outreach', [
            'contact_id' => $contact->id,
            'channel' => 'email',
            'message' => 'Sin asunto',
        ]);

        $this->assertStringContainsString('subject is required', $out);
    }

    /**
     * @param  array<int, array{to: string, message: string}>  $sent
     */
    private function bindFakeWhatsAppGateway(array &$sent): void
    {
        $this->app->instance(WhatsAppGateway::class, new class($sent) implements WhatsAppGateway
        {
            /**
             * @param  array<int, array{to: string, message: string}>  $sent
             */
            public function __construct(private array &$sent) {}

            public function sendMessage(string $to, string $message, ?array $metadata = null, ?int $userId = null): mixed
            {
                $this->sent[] = ['to' => $to, 'message' => $message];

                return 'ok';
            }

            public function sendMedia(string $to, string $mediaPath, ?string $caption = null): bool
            {
                return true;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function getQrUrl(): ?string
            {
                return null;
            }

            public function getConnectionStatus(): ?array
            {
                return ['status' => 'connected'];
            }
        });
    }

    private function assistantTools(User $user): AssistantToolsService
    {
        $this->actingAs($user);
        $service = app(AssistantToolsService::class);
        $service->clearRequestContext();
        $service->setRequestContext($user->id, $user->currentTeam->id, null);

        return $service;
    }

    private function createAdminWithTeam(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->current_team_id = $team->id;
        $user->save();
        $user->assignRole($role);

        return $user->refresh();
    }
}
