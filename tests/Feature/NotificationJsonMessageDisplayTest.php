<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Module;
use App\Models\Notification;
use App\Models\NotificationType;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NotificationJsonMessageDisplayTest extends TestCase
{
    use RefreshDatabase;

    private const INVOICE_JSON = '{"id":"55598","empresa":"Diaz Williams","id_contacto":"42760","username":"diaz.williams","hash":"4287a7b24bb3c663","tipo":"A","total_neto":"120911.67","saldo":"120911.67","simbolo":"$","fecha":"1733022000","vencimiento":"1733799600","comprobante":"A 00 00007113","link":"http://vysaa.revisionalpha.com/example"}';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);

        Module::query()->firstOrCreate(
            ['key' => 'tasks'],
            ['name' => 'Tasks', 'is_core' => false],
        );
    }

    public function test_show_page_renders_imported_invoice_json_as_text(): void
    {
        [$user, $notification] = $this->createRecipientNotification(self::INVOICE_JSON);

        $this->actingAs($user)
            ->get(route('notification.show', $notification))
            ->assertOk()
            ->assertSee('Empresa: Diaz Williams', false)
            ->assertSee('Comprobante: A 00 00007113', false)
            ->assertSee('Fecha: 01/12/2024', false)
            ->assertDontSee('{"id":"55598"', false)
            ->assertDontSee('4287a7b24bb3c663', false);
    }

    public function test_navbar_preview_renders_imported_invoice_json_as_text(): void
    {
        [$user] = $this->createRecipientNotification(self::INVOICE_JSON);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Aviso de Nueva Factura', false)
            ->assertSee('Empresa: Diaz Williams', false)
            ->assertDontSee('{"id":"55598"', false);
    }

    public function test_plain_notification_message_is_unchanged(): void
    {
        [$user, $notification] = $this->createRecipientNotification('Tienes una factura nueva');

        $this->actingAs($user)
            ->get(route('notification.show', $notification))
            ->assertOk()
            ->assertSee('Tienes una factura nueva', false);
    }

    /**
     * @return array{0: User, 1: Notification}
     */
    private function createRecipientNotification(string $message): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->enableModule('tasks');

        $contact = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'email' => $user->email,
            'name' => 'Test',
            'surname' => 'User',
            'phone' => '34600000001',
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'status_id' => 1,
            'country' => 724,
            'language' => 'es',
            'user_id' => $user->id,
        ]);

        $type = NotificationType::query()->create([
            'name' => 'Nueva factura',
            'is_active' => true,
        ]);

        $notification = Notification::query()->create([
            'team_id' => $team->id,
            'type_id' => $type->id,
            'contact_id' => $contact->id,
            'user_id' => $user->id,
            'subject' => 'Aviso de Nueva Factura',
            'message' => $message,
            'is_sent' => true,
            'sent_at' => now(),
            'is_read' => false,
        ]);

        return [$user, $notification];
    }
}
