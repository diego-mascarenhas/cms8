<?php

namespace Tests\Feature\Api;

use App\Contracts\WhatsAppGateway;
use App\Enums\GrowhitDepartmentKey;
use App\Jobs\RunGrowhitAgent;
use App\Models\Attendance;
use App\Models\Brand;
use App\Models\CalendarEvent;
use App\Models\Category;
use App\Models\Contact;
use App\Models\ContactSentimentHistory;
use App\Models\ContactStatus;
use App\Models\Conversation;
use App\Models\Email;
use App\Models\Enterprise;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\List60;
use App\Models\List60Status;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\Module;
use App\Models\Order;
use App\Models\Product;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\TaskStatus;
use App\Models\TeamSnapshot;
use App\Models\Ticket;
use App\Models\TokenUsageLog;
use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitMailerService;
use App\Services\InboxReplyTargetService;
use App\Services\Mail\MailerNewsGenerationService;
use App\Services\PaidAds\PaidAdVideoGenerationService;
use App\Services\PaidAds\PaidAdVideoScriptService;
use App\Services\UserResolverService;
use App\Support\WhatsAppDriver;
use Database\Seeders\ContactSentimentSeeder;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseDepartmentSeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\List60StatusesSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\TextResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitGameApiTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return $user;
    }

    public function test_guests_and_non_managers_cannot_read_or_store_company_data(): void
    {
        $this->getJson('/api/growhit-game')->assertUnauthorized();
        $this->patchJson('/api/growhit-game/tasks/1/status')->assertUnauthorized();
        $this->putJson('/api/growhit-game/simulation')->assertUnauthorized();
        $user = $this->manager();
        $member = User::factory()->create(['current_team_id' => $user->current_team_id]);
        $member->assignRole('admin');
        $user->currentTeam->users()->attach($member->id, ['role' => 'employee']);
        $this->withToken($member->createToken('game-test')->plainTextToken);
        $this->getJson('/api/growhit-game')->assertOk()->assertJsonPath('team.id', $user->current_team_id);
        $this->patchJson('/api/growhit-game/tasks/1/status')->assertForbidden();
        $this->putJson('/api/growhit-game/simulation')->assertForbidden();
    }

    public function test_operations_require_the_same_player_team_and_configured_whatsapp_line(): void
    {
        $base = '/api/growhit-game/operations/';
        $this->getJson($base.'contacts')->assertUnauthorized();
        $user = $this->manager();
        $team = $user->currentTeam;
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $this->getJson($base.'sections/opportunities'.$query)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($base.'projects'.$query)->assertOk()->assertJsonPath('team.id', $team->id);
        $this->getJson($base.'sections/unknown'.$query)->assertNotFound();
        $this->getJson($base.'contacts?gameUser='.$user->id.'&gameTeam=9999')->assertConflict();
        $this->getJson($base.'tickets?gameUser=9999&gameTeam='.$team->id)->assertConflict();
        $module = Module::query()->firstOrCreate(['key' => 'mailer'], ['name' => 'Mailer']);
        $team->modules()->detach($module->id);
        $this->getJson($base.'emails'.$query)->assertOk();
        $this->assertFalse($team->modules()->whereKey($module->id)->exists());
        $this->getJson($base.'whatsapp'.$query)->assertStatus(424);
        $this->postJson($base.'whatsapp/send'.$query, ['confirmed' => true, 'to' => '12345678', 'message' => 'Test'])->assertStatus(424);
        $employee = $this->teammate($user, 'employee');
        Auth::forgetGuards();
        $this->withToken($employee->createToken('game-test')->plainTextToken)
            ->getJson($base.'contacts?gameUser='.$employee->id.'&gameTeam='.$team->id)->assertForbidden();
    }

    public function test_staff_can_read_team_commercial_lists_and_matching_counters_without_management_permissions(): void
    {
        $this->seed([
            ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class,
            EnterpriseTypeSeeder::class, EnterpriseStatusSeeder::class, ProjectStatusSeeder::class, List60StatusesSeeder::class,
        ]);
        $owner = $this->manager();
        $other = $this->manager();
        $member = $this->teammate($owner, 'employee');
        $member->removeRole('admin');
        foreach ([$owner, $other] as $manager)
        {
            $team = ['team_id' => $manager->current_team_id];
            $assigned = $team + ['responsible_id' => $manager->id];
            $company = Enterprise::query()->create($team + ['name' => 'Studio', 'type_id' => 1, 'status_id' => 1]);
            $lead = Contact::factory()->create($assigned + [
                'name' => 'Ana', 'surname' => 'Gil', 'current_enterprise_id' => $company->id,
                'status_id' => ContactStatus::query()->where('name', 'Lead')->firstOrFail()->id,
            ]);
            Contact::factory()->create($assigned + [
                'surname' => 'Gil', 'status_id' => ContactStatus::query()->where('name', 'Cliente')->firstOrFail()->id,
            ]);
            List60::query()->create([
                'contact_id' => $lead->id,
                'type_id' => 1,
                'date_next' => today()->addDays(3),
                'notes' => 'Follow up',
                'responsible_id' => $manager->id,
                'status_id' => List60Status::query()->where('name', 'Sin contactar')->firstOrFail()->id,
            ]);
            Project::query()->create($assigned + [
                'name' => 'Launch', 'enterprise_id' => $company->id, 'status_id' => 1,
            ]);
            Project::query()->create($assigned + [
                'name' => 'Closed invoice', 'enterprise_id' => $company->id, 'status_id' => 12,
            ]);
            Project::query()->create($assigned + [
                'name' => 'Rejected', 'enterprise_id' => $company->id, 'status_id' => 13,
            ]);
            Project::query()->create($assigned + [
                'name' => 'Gifted', 'enterprise_id' => $company->id, 'status_id' => 14,
            ]);
            Order::factory()->create($team + ['order_number' => 'P-'.$manager->id, 'contact_id' => $lead->id]);
            if ($manager->is($owner))
            {
                $ownerLeadId = $lead->id;
            }
        }

        Auth::forgetGuards();
        $this->withToken($member->createToken('game-test')->plainTextToken);
        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('metrics.leads', 1)->assertJsonPath('metrics.opportunities', 1)
            ->assertJsonPath('metrics.projects', 1)->assertJsonPath('metrics.orders', 1);
        $base = '/api/growhit-game/operations/';
        $scope = '?gameUser='.$member->id.'&gameTeam='.$owner->current_team_id;
        $this->getJson($base.'leads'.$scope.'&search=Gil')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.display_name', 'Ana Gil')
            ->assertJsonPath('data.0.enterprise', 'Studio')->assertJsonPath('data.0.id', $ownerLeadId)
            ->assertJsonMissingPath('data.0.email');
        $this->getJson($base.'sections/opportunities'.$scope)->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.name', 'Ana Gil')
            ->assertJsonPath('data.0.status', 'Sin contactar')
            ->assertJsonPath('data.0.responsible', $owner->name);
        $this->getJson($base.'projects'.$scope)->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.name', 'Launch');
        $this->getJson($base.'orders'.$scope)->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.order_number', 'P-'.$owner->id)
            ->assertJsonPath('data.0.contact.name', 'Ana Gil')->assertJsonMissingPath('data.0.metadata');
        $this->getJson($base.'leads?gameUser='.$member->id.'&gameTeam='.$other->current_team_id)->assertConflict();
        $this->getJson($base.'projects?gameUser='.$owner->id.'&gameTeam='.$owner->current_team_id)->assertConflict();
        $this->getJson($base.'contacts'.$scope)->assertForbidden();
        $this->postJson($base.'warehouse/orders/1'.$scope, ['confirmed' => true])->assertForbidden();
    }

    public function test_staff_can_store_a_lead_with_basic_contact_data(): void
    {
        $this->seed([ContactStatusSeeder::class, ContactSentimentSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        $owner = $this->manager();
        $member = $this->teammate($owner, 'collaborator');
        $member->removeRole('admin');
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);
        $member->assignRole('collaborator');
        Auth::forgetGuards();
        $this->withToken($member->createToken('game-test')->plainTextToken);
        $scope = '?gameUser='.$member->id.'&gameTeam='.$owner->current_team_id;
        $leadStatusId = (int) ContactStatus::query()->where('name', 'Lead')->value('id');

        $module = Module::query()->firstOrCreate(
            ['key' => 'contacts'],
            ['name' => 'Contacts', 'description' => 'Contacts', 'is_core' => 1, 'status' => 1, 'order' => 0],
        );
        $firstCategory = Category::factory()->create([
            'team_id' => $owner->current_team_id,
            'module_id' => $module->id,
            'name' => 'Web',
        ]);
        $secondCategory = Category::factory()->create([
            'team_id' => $owner->current_team_id,
            'module_id' => $module->id,
            'name' => 'Referido',
        ]);

        $this->getJson('/api/growhit-game/operations/leads/options'.$scope)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['id' => 724, 'name' => 'España'])
            ->assertJsonFragment(['id' => $firstCategory->id, 'name' => 'Web']);

        $this->postJson('/api/growhit-game/operations/leads'.$scope, [
            'confirmed' => true,
            'name' => 'Luis',
            'surname' => 'Nuevo',
            'email' => 'Luis@Example.test',
            'phone' => '+34 600 111 222',
            'country' => 724,
            'category_ids' => [$firstCategory->id, $secondCategory->id],
        ])->assertCreated()->assertJsonPath('success', true)->assertJsonPath('data.email', 'luis@example.test');

        $this->assertDatabaseHas('contacts', [
            'team_id' => $owner->current_team_id,
            'name' => 'Luis',
            'surname' => 'Nuevo',
            'email' => 'luis@example.test',
            'phone' => 34600111222,
            'country' => 724,
            'status_id' => $leadStatusId,
            'creator_id' => $member->id,
        ]);
        $lead = Contact::query()->where('email', 'luis@example.test')->first();
        $this->assertNotNull($lead);
        $this->assertEqualsCanonicalizing(
            [$firstCategory->id, $secondCategory->id],
            $lead->categories()->pluck('categories.id')->all(),
        );
        $this->assertDatabaseHas('game_experiences', [
            'team_id' => $owner->current_team_id,
            'user_id' => $member->id,
            'action' => 'lead_created',
        ]);
        ContactSentimentHistory::query()->create([
            'contact_id' => $lead->id,
            'sentiment_id' => 4,
            'intent_id' => 1,
            'notes' => 'Quiere comprar',
        ]);
        Storage::fake('public');
        Storage::disk('public')->put('whatsapp/avatars/'.$owner->current_team_id.'/34600111222.jpg', 'photo');
        $this->getJson('/api/growhit-game/operations/leads'.$scope.'&search=Luis')->assertOk()
            ->assertJsonPath('data.0.display_name', 'Luis Nuevo')
            ->assertJsonPath('data.0.sentiment.name', 'Positivo')
            ->assertJsonPath('data.0.sentiment.emoji', '🙂')
            ->assertJsonPath('data.0.intent.name', 'Comprar')
            ->assertJsonPath('data.0.intent.emoji', '🛒');
        $this->assertNotEmpty($this->getJson('/api/growhit-game/operations/leads'.$scope.'&search=Luis')->json('data.0.whatsapp_avatar_url'));
        $this->postJson('/api/growhit-game/operations/leads'.$scope, [
            'name' => 'Sin confirmar',
            'email' => 'noconfirm@example.test',
        ])->assertUnprocessable();
    }

    public function test_client_membership_cannot_read_game_commercial_lists_even_with_global_admin_role(): void
    {
        $owner = $this->manager();
        $client = $this->teammate($owner, 'client');
        Auth::forgetGuards();
        $this->withToken($client->createToken('game-test')->plainTextToken);
        $scope = '?gameUser='.$client->id.'&gameTeam='.$owner->current_team_id;
        foreach (['leads', 'sections/opportunities', 'projects', 'orders'] as $path)
        {
            $this->getJson('/api/growhit-game/operations/'.$path.$scope)->assertForbidden();
        }
    }

    public function test_warehouse_filters_by_team_brand_category_and_distinguishes_untracked_stock(): void
    {
        $user = $this->manager();
        $team = ['team_id' => $user->current_team_id];
        $brand = Brand::factory()->create($team);
        $product = Product::factory()->create($team + ['brand_id' => $brand->id, 'manage_stock' => true, 'stock_quantity' => 0]);
        Product::factory()->create($team + ['category_id' => $product->category_id]);
        Product::factory()->create($team + ['brand_id' => $brand->id]);
        $url = '/api/growhit-game/operations/warehouse/stock?gameUser='.$user->id.'&gameTeam='.$user->current_team_id;
        $this->getJson($url.'&brand='.$brand->id.'&category='.$product->category_id)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('products.0.brand', $brand->name)
            ->assertJsonPath('products.0.stock.0.quantity', 0)->assertJsonCount(2, 'categories');
        $this->getJson($url.'&brand=0')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('products.0.stock.0.quantity', null);
        $this->getJson($url.'&gameTeam=90000')->assertConflict();
    }

    public function test_warehouse_advances_only_confirmed_checked_current_orders_and_preserves_the_shop_data(): void
    {
        $user = $this->manager();
        $metadata = ['source' => 'shop_manual', 'items' => [['name' => 'Box', 'quantity' => 2]]];
        $order = Order::factory()->create(['team_id' => $user->current_team_id, 'order_number' => 'P-001', 'metadata' => $metadata]);
        $other = User::factory()->withPersonalTeam()->create();
        $foreign = Order::factory()->create(['team_id' => $other->ownedTeams()->firstOrFail()->id, 'order_number' => 'P-002']);
        $base = '/api/growhit-game/operations/warehouse/orders';
        $scope = '?gameUser='.$user->id.'&gameTeam='.$user->current_team_id;
        $url = $base.'/'.$order->id.$scope;
        $revision = $this->getJson($base.$scope)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('orders.0.next', 'packing')->json('orders.0.revision');
        $data = ['revision' => $revision, 'next' => 'packing', 'confirmed' => true];
        $this->postJson($url, ['confirmed' => false] + $data)->assertUnprocessable();
        $this->postJson($base.'/'.$foreign->id.$scope, $data)->assertNotFound();
        $this->postJson($url, ['next' => 'delivered'] + $data)->assertConflict();
        $packing = $this->postJson($url, $data)->assertOk()->assertJsonPath('stage', 'packing')->json();
        $this->postJson($url, $data)->assertConflict();
        $ready = ['revision' => $packing['revision'], 'next' => 'ready', 'confirmed' => true];
        $this->postJson($url, $ready + ['checked' => [1]])->assertUnprocessable();
        $result = $this->postJson($url, $ready + ['checked' => [0]])->assertOk()->assertJsonPath('stage', 'ready')->json();
        $this->assertSame('processing', $order->fresh()->delivery_status);
        foreach (['dispatched', 'delivered'] as $next)
        {
            $result = $this->postJson($url, ['confirmed' => true, 'revision' => $result['revision'], 'next' => $next])
                ->assertOk()->assertJsonPath('stage', $next)->json();
        }
        $this->assertSame($metadata, $order->fresh()->metadata);
        $this->getJson($base.$scope)->assertJsonPath('total', 0);
        $this->getJson($base.$scope.'&filter=delivered')->assertJsonPath('orders.0.next', null);
    }

    public function test_warehouse_resets_preparation_after_a_line_change_and_blocks_cancelled_payments(): void
    {
        $user = $this->manager();
        $order = Order::factory()->create([
            'team_id' => $user->current_team_id, 'order_number' => 'P-003',
            'metadata' => ['items' => [['name' => 'Cup', 'quantity' => 1]]],
        ]);
        $base = '/api/growhit-game/operations/warehouse/orders';
        $scope = '?gameUser='.$user->id.'&gameTeam='.$user->current_team_id;
        $url = $base.'/'.$order->id.$scope;
        $revision = $this->getJson($base.$scope)->assertOk()->json('orders.0.revision');
        $packing = $this->postJson($url, ['confirmed' => true, 'revision' => $revision, 'next' => 'packing'])->assertOk()->json();
        $metadata = $order->fresh()->metadata;
        $metadata['items'][0]['quantity'] = 3;
        $order->update(['metadata' => $metadata]);
        $this->postJson($url, ['confirmed' => true, 'revision' => $packing['revision'], 'next' => 'ready', 'checked' => [0]])->assertConflict();
        $updated = $this->getJson($base.$scope)->assertJsonPath('orders.0.stage', 'processing')->json('orders.0');
        $order->update(['payment_status' => 'cancelled']);
        $this->postJson($url, ['confirmed' => true, 'revision' => $updated['revision'], 'next' => 'packing'])->assertConflict();
        $this->getJson($base.$scope)->assertJsonCount(0, 'orders');
    }

    public function test_marketing_prepares_or_imports_a_mailer_draft_without_sending(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $url = '/api/growhit-game/operations/mailer?gameUser='.$user->id.'&gameTeam='.$team->id;
        $this->postJson($url, ['source' => 'import', 'url' => 'https://mailer.idoneo.dev/messages/9'])->assertUnprocessable();
        $existing = Message::query()->create([
            'name' => 'Novedades de abril', 'type_id' => 1, 'text' => 'Cuerpo', 'team_id' => $team->id, 'status_id' => 0,
        ]);
        $this->postJson($url, [
            'confirmed' => true, 'source' => 'import', 'url' => 'https://mailer.idoneo.dev/messages/'.$existing->id.'/edit',
        ])->assertOk()->assertJsonPath('id', $existing->id)
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('url', app(GrowhitMailerService::class)->editorUrl($existing->id));
        $this->assertFalse($existing->refresh()->status_id);
        $this->mock(MailerNewsGenerationService::class, function ($mock): void
        {
            $mock->shouldReceive('generate')->once()->andReturn([
                'name' => 'Turnos de demo', 'text' => 'Agendá 20 minutos.', 'html' => '<p>Agendá</p>', 'css' => '',
            ]);
        });
        $created = $this->postJson($url, [
            'confirmed' => true, 'source' => 'create', 'goal_type' => 'newsletter', 'tone' => 'close',
            'goal' => 'Conseguir turnos para una demo esta semana.',
            'cta' => 'Agendar una demo',
            'audience' => 'Dueños de pymes que anotan pedidos a mano.',
            'offer' => 'Auditoría gratuita de 20 minutos para ordenar WhatsApp.',
        ])->assertCreated()->json();
        $this->assertSame('Turnos de demo', $created['name']);
        $this->assertSame('draft', $created['status']);
        $this->assertDatabaseHas('messages', [
            'id' => $created['id'], 'team_id' => $team->id, 'status_id' => 0, 'name' => 'Turnos de demo',
        ]);
        $this->assertSame(0, Message::query()->where('id', $created['id'])->whereNotNull('started_at')->count());
        $foreign = User::factory()->withPersonalTeam()->create();
        $otherTeam = $foreign->ownedTeams()->firstOrFail();
        $other = Message::withoutGlobalScope('team')->create([
            'name' => 'Ajeno', 'type_id' => 1, 'text' => 'No', 'team_id' => $otherTeam->id, 'status_id' => 0,
        ]);
        $this->postJson($url, ['confirmed' => true, 'source' => 'import', 'url' => (string) $other->id])->assertNotFound();
        $parser = app(GrowhitMailerService::class);
        $this->assertSame(42, $parser->parseMessageId('https://simplemailer.online/messages/42'));
        $this->assertSame(7, $parser->parseMessageId('7'));
        $this->assertNull($parser->parseMessageId('https://play.growhit.net/ads/spots/foo'));
    }

    public function test_hidden_modules_remain_usable_without_changing_the_team_menu(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $operations = [
            'mailer' => ['emails', 'mailer'],
            'paid_ads' => ['ads', 'sections/integrations'],
            'tickets' => ['tickets'],
            'orders' => ['orders'],
            'products' => ['products'],
        ];
        foreach ($operations as $key => $paths)
        {
            $module = Module::query()->firstOrCreate(['key' => $key], ['name' => $key]);
            $team->modules()->syncWithoutDetaching([$module->id => ['status' => 0]]);
            foreach ($paths as $path)
            {
                $this->getJson('/api/growhit-game/operations/'.$path.$query)->assertOk()->assertJsonStructure(['data']);
            }
            $this->assertDatabaseHas('module_team', ['team_id' => $team->id, 'module_id' => $module->id, 'status' => 0]);
        }
    }

    public function test_enabled_operations_return_lists_without_importing_or_publishing(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        foreach (['mailer', 'paid_ads', 'products', 'orders'] as $key)
        {
            $module = Module::query()->firstOrCreate(['key' => $key], ['name' => $key]);
            $team->modules()->syncWithoutDetaching([$module->id => ['status' => 1]]);
        }
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id.'&page=1&per_page=20';
        foreach (['ads', 'emails', 'mailer', 'contacts', 'orders', 'products', 'services', 'invoices', 'payments', 'hosting',
            'sections/meetings', 'sections/campaigns', 'sections/surveys', 'sections/servers', 'sections/funnels',
            'sections/automations', 'sections/integrations', 'sections/landing', 'sections/posts', 'sections/media', 'sections/multimedia'] as $key)
        {
            $response = $this->getJson('/api/growhit-game/operations/'.$key.$query);
            $this->assertSame(200, $response->status(), $key.': '.substr($response->getContent(), 0, 350));
            $response->assertJsonStructure(['data']);
        }
    }

    public function test_suggestions_debit_the_requesting_players_team_without_sending_or_awarding_xp(): void
    {
        config(['services.stripe.growhit_credits.monthly_free' => 0]);
        $user = $this->manager();
        $team = $user->currentTeam;
        $team->setSetting(WhatsAppDriver::SETTING_KEY, WhatsAppDriver::TWILIO);
        $team->setSetting('whatsapp_from', '34999000111');
        $gateway = $this->createMock(WhatsAppGateway::class);
        $gateway->expects($this->never())->method('sendMessage');
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $this->app->instance(UserResolverService::class, $this->createMock(UserResolverService::class));
        $wallet = app(AiWallet::class);
        $wallet->configure($team->id, 'prepaid', 0, $user->id, 'start');
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $url = '/api/growhit-game/operations/whatsapp/suggest'.$query;
        $body = ['to' => '34600111222', 'confirmed' => true, 'draft' => 'Hola', 'actor_id' => 999];
        $this->postJson($url, $body)->assertForbidden();
        Conversation::query()->create([
            'from' => $body['to'], 'to' => '34999000111', 'channel' => 'whatsapp',
            'body' => '¿Abren hoy?', 'message_sid' => 'game-inbound', 'direction' => 'inbound', 'status' => 'received',
        ]);
        $this->postJson($url, $body)->assertStatus(402);
        $wallet->purchase($team->id, 100, 'cs_game_suggest');
        AnonymousAgent::fake([function (string $prompt): TextResponse
        {
            $this->assertStringContainsString('¿Abren hoy?', $prompt);
            $this->assertStringContainsString('Hola', $prompt);

            return new TextResponse('¿Para qué horario?', new Usage(1000, 100), new Meta('openai', 'gpt-4o-mini'));
        }]);
        $this->postJson($url, $body)->assertOk()->assertExactJson(['suggestion' => '¿Para qué horario?']);
        $log = TokenUsageLog::query()->where('service', 'GameReplySuggestion')->sole();
        $this->assertSame($user->id, $log->billed_usage['actor_id']);
        $this->assertDatabaseHas('token_wallet_entries', ['actor_id' => $user->id, 'team_id' => $team->id, 'reference' => 'tokens:'.$log->id]);
        $this->assertLessThan(100, $wallet->summary($team->id)['balance']);
        $this->assertDatabaseCount('game_experiences', 0);
    }

    public function test_email_reply_and_suggestion_use_only_a_visible_original_and_credit_the_sender(): void
    {
        config(['mail.default' => 'array']);
        $user = $this->manager();
        $team = $user->currentTeam;
        $peer = $this->teammate($user);
        $box = Mailbox::factory()->create([
            'team_id' => $team->id,
            'username' => 'equipo@example.org',
            'signature' => "Saludos,\nAna",
        ]);
        $private = Mailbox::factory()->create(['team_id' => $team->id, 'user_id' => $peer->id]);
        $mail = Email::factory()->create([
            'team_id' => $team->id, 'mailbox_id' => $box->id,
            'from_address' => 'Ana <ana@example.org>', 'subject' => 'Consulta',
            'message_id' => '<original@example.org>', 'message_date' => now()->subMinute(),
            'body_text' => '¿Tienen stock?',
        ]);
        $hidden = Email::factory()->create(['team_id' => $team->id, 'mailbox_id' => $private->id]);
        $base = '/api/growhit-game/operations/emails';
        $query = "?gameUser={$user->id}&gameTeam={$team->id}";
        $body = ['confirmed' => true, 'message' => 'Gracias'];
        $reply = "{$base}/{$mail->id}/response{$query}";
        $this->getJson($base.$query)->assertOk()->assertJsonPath('data.0.reply_address', 'ana@example.org');
        $this->postJson("{$base}/{$hidden->id}/response{$query}", $body)->assertNotFound();
        $this->postJson("{$base}/{$hidden->id}/suggest{$query}", ['confirmed' => true])->assertNotFound();
        $this->postJson($reply, ['to' => 'other@example.org'] + $body)->assertUnprocessable();
        $this->postJson($reply, ['message' => ' '] + $body)->assertUnprocessable();
        AnonymousAgent::fake([function (string $prompt): TextResponse
        {
            $this->assertStringContainsString('¿Tienen stock?', $prompt);
            $this->assertStringContainsString('Ana <ana@example.org>', $prompt);
            $this->assertStringContainsString('equipo@example.org', $prompt);
            $this->assertStringContainsString('Saludos,', $prompt);
            $this->assertStringContainsString('remitente', $prompt);

            return new TextResponse('Lo consulto.', new Usage(200, 20), new Meta('openai', 'gpt-4o-mini'));
        }]);
        $this->postJson("{$base}/{$mail->id}/suggest{$query}", ['confirmed' => true])
            ->assertOk()->assertJsonPath('suggestion', 'Lo consulto.');
        $this->assertDatabaseCount('game_experiences', 0);
        $this->assertSame($user->id, TokenUsageLog::query()->where('service', 'GameReplySuggestion')->sole()->billed_usage['actor_id']);
        $outgoing = [];
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$outgoing): void
        {
            $outgoing[] = $event->message;
        });
        $this->postJson($reply, $body)->assertOk()->assertJsonPath('success', true);
        $this->assertCount(1, $outgoing);
        $this->assertSame('ana@example.org', $outgoing[0]->getTo()[0]->getAddress());
        $this->assertSame('Re: Consulta', $outgoing[0]->getSubject());
        $this->assertSame('<original@example.org>', $outgoing[0]->getHeaders()->get('In-Reply-To')->getBodyAsString());
        $this->assertStringContainsString('Gracias', (string) $outgoing[0]->getHtmlBody());
        $this->assertStringContainsString('Saludos,', (string) $outgoing[0]->getHtmlBody());
        $this->assertDatabaseHas('game_experiences', [
            'user_id' => $user->id, 'team_id' => $team->id, 'action' => 'email_reply', 'subject' => 'email:'.$mail->id, 'xp' => 15,
        ]);
    }

    public function test_ticket_suggestions_exclude_internal_notes_and_do_not_publish(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $ticket = Ticket::factory()->open()->create(['team_id' => $team->id, 'user_id' => $user->id]);
        $ticket->responses()->create(['user_id' => $user->id, 'is_internal_note' => true, 'message' => 'Private note']);
        $ticket->responses()->create(['user_id' => $user->id, 'is_internal_note' => false, 'message' => 'Visible message']);
        AnonymousAgent::fake([function (string $prompt): TextResponse
        {
            $this->assertStringNotContainsString('Private note', $prompt);
            $this->assertStringContainsString('Visible message', $prompt);

            return new TextResponse('Hola', new Usage(500, 50), new Meta('openai', 'gpt-4o-mini'));
        }]);
        $url = "/api/growhit-game/operations/tickets/{$ticket->id}/suggest?gameUser={$user->id}&gameTeam={$team->id}";
        $this->postJson($url, ['confirmed' => true])->assertOk()->assertJsonPath('suggestion', 'Hola');
        $this->assertSame(2, $ticket->responses()->count());
        $ticket->update(['status' => 'closed']);
        $this->postJson($url, ['confirmed' => true])->assertConflict();
    }

    public function test_whatsapp_replies_require_a_team_thread_and_explicit_confirmation(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $team->setSetting(WhatsAppDriver::SETTING_KEY, WhatsAppDriver::TWILIO);
        $team->setSetting('whatsapp_from', '34999000111');
        $gateway = $this->createMock(WhatsAppGateway::class);
        $gateway->expects($this->once())->method('sendMessage')->with('34600111222', 'Reply', null, $user->id)->willReturn('ok');
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $thread = Conversation::query()->create([
            'from' => '34600111222', 'to' => '34999000111', 'channel' => 'whatsapp',
            'body' => 'Hello', 'message_sid' => 'growhit-inbound', 'direction' => 'inbound', 'status' => 'received',
        ]);
        $url = '/api/growhit-game/operations/whatsapp';
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $this->getJson($url.$query)->assertOk()->assertJsonPath('contacts.0.last_message', 'Hello');
        $this->assertSame('received', $thread->refresh()->status);
        $this->postJson($url.'/open/34600111222'.$query, ['confirmed' => true])->assertOk()->assertJsonPath('messages.0.body', 'Hello');
        $this->assertSame('read', $thread->refresh()->status);
        $this->app->instance(UserResolverService::class, $this->createMock(UserResolverService::class));
        $send = $url.'/send'.$query;
        $body = ['to' => '34600111222', 'message' => 'Reply', 'confirmed' => true];
        $this->postJson($send, ['confirmed' => false] + $body)->assertUnprocessable();
        $this->postJson($send, ['message' => '/accesos'] + $body)->assertUnprocessable();
        $this->postJson($send, ['to' => '34600333444'] + $body)->assertForbidden();
        $this->postJson($send, $body)->assertOk()->assertJsonPath('success', true);
        $targets = $this->createMock(InboxReplyTargetService::class);
        $targets->method('forWhatsAppThread')->willReturn(['channel' => 'web', 'session_key' => 'web', 'phone' => null]);
        $this->app->instance(InboxReplyTargetService::class, $targets);
        $this->postJson($send, $body)->assertConflict();
    }

    public function test_whatsapp_thread_includes_the_same_spanish_line_without_the_country_code(): void
    {
        $user = $this->manager();
        $team = $user->currentTeam;
        $team->setSetting(WhatsAppDriver::SETTING_KEY, WhatsAppDriver::TWILIO);
        $team->setSetting('whatsapp_from', '34999000111');
        Conversation::query()->create([
            'from' => '600111222',
            'to' => '34999000111',
            'channel' => 'whatsapp',
            'body' => 'Hola Leticia',
            'message_sid' => 'short-inbound',
            'direction' => 'inbound',
            'status' => 'received',
        ]);
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;

        $this->postJson('/api/growhit-game/operations/whatsapp/open/34600111222'.$query, ['confirmed' => true])
            ->assertOk()
            ->assertJsonPath('messages.0.body', 'Hola Leticia')
            ->assertJsonPath('reply_target.channel', 'whatsapp');
    }

    public function test_ticket_replies_require_confirmation_and_cannot_cross_teams(): void
    {
        Mail::fake();
        $other = $this->manager();
        $outside = Ticket::factory()->open()->create(['team_id' => $other->current_team_id, 'user_id' => $other->id]);
        $user = $this->manager();
        $team = $user->currentTeam;
        $module = Module::query()->firstOrCreate(['key' => 'tickets'], ['name' => 'Tickets']);
        $team->modules()->syncWithoutDetaching([$module->id => ['status' => 0]]);
        $ticket = Ticket::factory()->open()->create(['team_id' => $team->id, 'user_id' => $user->id]);
        $url = '/api/growhit-game/operations/tickets';
        $query = '?gameUser='.$user->id.'&gameTeam='.$team->id;
        $this->getJson($url.$query)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ticket->id);
        $this->getJson($url.'/'.$outside->id.$query)->assertNotFound();
        $reply = $url.'/'.$ticket->id.'/response'.$query;
        $this->postJson($reply, ['message' => 'Test'])->assertUnprocessable();
        $this->postJson($reply, ['message' => 'Note', 'confirmed' => true, 'is_internal_note' => true])->assertUnprocessable();
        $this->assertCount(0, $ticket->responses()->get());
        $this->postJson($reply, ['message' => 'Test', 'confirmed' => true])->assertOk()->assertJsonPath('success', true);
        $this->assertSame('Test', $ticket->responses()->firstOrFail()->message);
        $this->assertFalse($team->fresh()->hasModule('tickets'));
        $ticket->update(['status' => 'closed']);
        $this->postJson($reply, ['message' => 'Late answer', 'confirmed' => true])->assertConflict();
        $this->assertSame(1, $ticket->responses()->count());
    }

    public function test_login_and_logout_with_the_existing_cms_session_api(): void
    {
        $user = $this->manager();
        $this->withoutHeader('Authorization');
        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('userId', $user->id)
            ->assertJsonPath('team.id', $user->current_team_id);
        $this->postJson('/api/auth/logout')->assertOk();
        Auth::forgetGuards();
        $this->getJson('/api/growhit-game')->assertUnauthorized();
    }

    public function test_company_data_and_game_saves_are_scoped_to_the_active_team_and_player(): void
    {
        $other = $this->manager();
        $user = $this->manager();
        $department = EnterpriseDepartment::query()->create(['name' => 'Studio', 'color' => '#bbbbbb']);
        foreach ([$other, $user] as $actor)
        {
            EnterpriseOrganization::query()->create([
                'team_id' => $actor->current_team_id,
                'department_id' => $department->id,
                'name' => 'Planning '.$actor->id,
                'description' => 'Planning',
                'responsible_id' => $actor->id,
                'time_allocation' => '8 hs semanales',
            ]);
        }
        TeamSnapshot::query()->create([
            'team_id' => $user->current_team_id, 'type' => TeamSnapshot::TYPE_GROWHIT_SIMULATION,
            'key' => 'player:'.$other->id, 'payload' => ['private' => true], 'captured_at' => now(),
        ]);
        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('revision', 0)->assertJsonPath('saved', null)
            ->assertJsonCount(1, 'processes')->assertJsonPath('processes.0.name', 'Planning '.$user->id)
            ->assertJsonPath('people.0.id', $user->id)->assertJsonMissingPath('people.0.email')
            ->assertJsonPath('metrics.leads', 0)
            ->assertJsonPath('metrics.clients', 0)
            ->assertJsonPath('metrics.opportunities', 0)
            ->assertJsonPath('metrics.projects', 0)
            ->assertJsonPath('metrics.orders', 0);
        $body = [
            'teamId' => $user->current_team_id, 'userId' => $user->id, 'revision' => 0,
            'company' => ['areas' => [['name' => 'Lab', 'color' => '#111111']], 'people' => [], 'clients' => [], 'positions' => []],
        ];
        $url = '/api/growhit-game/simulation';
        $this->putJson($url, [])->assertUnprocessable();
        $invalid = $body;
        $invalid['company']['positions'][] = ['name' => 'Design', 'area' => 0, 'person' => 4, 'hours' => 4];
        $this->putJson($url, $invalid)->assertUnprocessable()->assertJsonValidationErrors('company.positions');
        $this->putJson($url, ['teamId' => $other->current_team_id] + $body)->assertConflict();
        $this->putJson($url, ['userId' => $other->id] + $body)->assertConflict();
        $revision = $this->putJson($url, $body)->assertOk()->json('revision');
        $this->putJson($url, $body)->assertConflict();
        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('saved.areas.0.name', 'Lab')->assertJsonPath('revision', $revision)
            ->assertJsonPath('departments.0.name', 'Studio');

        $this->assertSame(2, EnterpriseOrganization::query()->count());
    }

    private function teammate(User $owner, string $role = 'admin'): User
    {
        $peer = User::factory()->create(['current_team_id' => $owner->current_team_id]);
        $peer->assignRole('admin');
        $owner->currentTeam->users()->attach($peer->id, ['role' => $role]);

        return $peer;
    }

    public function test_avatars_are_shared_by_staff_but_only_the_current_player_can_save_or_reset_their_own(): void
    {
        $url = '/api/growhit-game/avatars';
        $this->getJson($url)->assertUnauthorized();
        $this->putJson($url)->assertUnauthorized();
        $owner = $this->manager();
        $member = $this->teammate($owner, 'employee');
        $member->removeRole('admin');
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $memberScope = ['userId' => $member->id] + $scope;
        $preset = ['hair' => '#00aAbB', 'shirt' => '#012345', 'style' => 'original', 'accessory' => 'none'];
        $custom = ['pixels' => str_repeat('fA01', 384), 'style' => 'bun', 'accessory' => 'headphones'] + $preset;
        $ownerRow = ['userId' => $owner->id, 'avatar' => $preset];
        $memberRow = ['userId' => $member->id, 'avatar' => $custom];
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertExactJson(['avatars' => []]);
        $this->putJson($url, $scope + ['avatar' => $preset])->assertOk()->assertExactJson(['avatars' => [$ownerRow]]);
        $this->putJson($url, $memberScope + ['avatar' => $custom])->assertConflict();
        $this->getJson('/api/growhit-game')->assertOk()->assertJsonMissingPath('avatars')
            ->assertJsonMissingPath('people.0.avatar')->assertJsonPath('saved', null);

        Auth::forgetGuards();
        $this->withToken($member->createToken('game-test')->plainTextToken);
        $this->putJson($url, $scope + ['avatar' => null])->assertConflict();
        $this->putJson($url, $memberScope + ['avatar' => $preset])->assertOk();
        $this->putJson($url, $memberScope + ['avatar' => $custom])->assertOk()
            ->assertExactJson(['avatars' => [$ownerRow, $memberRow]]);
        $this->assertSame(2, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_GROWHIT_AVATAR)->count());
        $this->getJson($url.'?'.http_build_query($memberScope))->assertOk()->assertExactJson(['avatars' => [$ownerRow, $memberRow]]);
        $this->putJson($url, $memberScope + ['avatar' => null])->assertOk()->assertExactJson(['avatars' => [$ownerRow]]);
        $this->getJson($url.'?'.http_build_query($memberScope))->assertOk()->assertExactJson(['avatars' => [$ownerRow]]);
    }

    public function test_avatar_reads_use_only_the_latest_active_team_members_and_reject_stale_scopes(): void
    {
        $url = '/api/growhit-game/avatars';
        $other = $this->manager();
        $owner = $this->manager();
        $member = $this->teammate($owner, 'collaborator');
        $client = $this->teammate($owner, 'client');
        $removed = $this->teammate($owner);
        $owner->currentTeam->users()->detach($removed->id);
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $avatar = ['hair' => '#001122', 'shirt' => '#112233', 'style' => 'long', 'accessory' => 'glasses'];
        $old = ['style' => 'bald'] + $avatar;
        $this->freezeTime();
        foreach ([
            [$owner, $member, $old], [$owner, $member, $avatar],
            [$owner, $client, $old], [$owner, $removed, $old],
            [$owner, $owner, $old], [$owner, $owner, null], [$other, $owner, $old],
        ] as [$teamOwner, $player, $value])
        {
            TeamSnapshot::query()->create([
                'team_id' => $teamOwner->current_team_id, 'type' => TeamSnapshot::TYPE_GROWHIT_AVATAR,
                'key' => 'player:'.$player->id, 'payload' => ['avatar' => $value], 'captured_at' => now(),
            ]);
        }
        foreach ([['teamId' => $other->current_team_id], ['userId' => $member->id]] as $stale)
        {
            $this->getJson($url.'?'.http_build_query($stale + $scope))->assertConflict();
            $this->putJson($url, $stale + $scope + ['avatar' => $old])->assertConflict();
        }
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()
            ->assertExactJson(['avatars' => [['userId' => $member->id, 'avatar' => $avatar]]]);
        foreach ([$client, $removed] as $denied)
        {
            Auth::forgetGuards();
            $this->withToken($denied->createToken('game-test')->plainTextToken);
            $identity = ['userId' => $denied->id] + $scope;
            $this->getJson($url.'?'.http_build_query($identity))->assertForbidden();
            $this->putJson($url, $identity + ['avatar' => $avatar])->assertForbidden();
        }
    }

    public function test_avatar_validation_rejects_unknown_fields_missing_data_and_malformed_sprites(): void
    {
        $url = '/api/growhit-game/avatars';
        $owner = $this->manager();
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $avatar = ['hair' => '#012345', 'shirt' => '#abcdef', 'style' => 'short', 'accessory' => 'cap'];
        $this->getJson($url.'?'.http_build_query($scope).'&peerId=3')->assertUnprocessable();
        $this->putJson($url, $scope)->assertUnprocessable();
        $this->putJson($url, $scope + ['avatar' => $avatar, 'image' => null])->assertUnprocessable();
        foreach (['', [], ['hair' => '#abcdef'], 'data:image/png;base64,AAAA'] as $invalid)
        {
            $this->putJson($url, $scope + ['avatar' => $invalid])->assertUnprocessable();
        }
        foreach ([
            ['image' => 'data:image/png;base64,AAAA'], ['hair' => '123456'], ['shirt' => '#abcdef00'],
            ['style' => 'other'], ['accessory' => 'other'], ['pixels' => null], ['pixels' => ''],
            ['pixels' => str_repeat('0', 1535)], ['pixels' => str_repeat('0', 1537)],
            ['pixels' => '#'.str_repeat('0', 1535)], ['pixels' => str_repeat('g', 1536)],
            ['pixels' => str_repeat('0', 1536)."\n"],
        ] as $invalid)
        {
            $this->putJson($url, $scope + ['avatar' => $invalid + $avatar])->assertUnprocessable();
        }
        $this->assertSame(0, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_GROWHIT_AVATAR)->count());
    }

    public function test_simulation_preserves_supported_area_icons_and_keeps_avatars_separate(): void
    {
        $owner = $this->manager();
        $url = '/api/growhit-game/simulation';
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id, 'revision' => 0];
        $area = ['name' => 'Design', 'color' => '#abcdef', 'icon' => 'briefcase'];
        $company = ['areas' => [$area], 'people' => [], 'clients' => [], 'positions' => []];
        $invalid = $company;
        $invalid['areas'][0]['icon'] = 'unknown';
        $this->putJson($url, $scope + ['company' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('company.areas.0.icon');
        $invalid = $company;
        $invalid['people'][] = ['name' => 'Player', 'avatar' => ['pixels' => 'abc']];
        $this->putJson($url, $scope + ['company' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('company.people.0.avatar');
        $this->putJson($url, $scope + ['company' => $company])->assertOk();
        $this->getJson('/api/growhit-game')->assertOk()->assertJsonPath('saved.areas.0', $area);
    }

    public function test_presence_is_self_reported_scoped_and_expires(): void
    {
        $url = '/api/growhit-game/presence';
        $this->getJson($url)->assertUnauthorized();
        $owner = $this->manager();
        $peer = $this->teammate($owner);
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $this->patchJson($url, $scope + ['presence' => 'meeting'])->assertOk()
            ->assertJsonFragment(['id' => $owner->id, 'presence' => 'meeting']);
        $this->patchJson($url, $scope + ['presence' => 'office'])->assertOk()
            ->assertJsonFragment(['id' => $owner->id, 'presence' => 'office']);
        $this->patchJson($url, $scope + ['presence' => 'desk'])->assertUnprocessable();
        $this->patchJson($url, ['teamId' => 9999, 'presence' => 'office'] + $scope)->assertConflict();
        $this->patchJson($url, ['userId' => $peer->id, 'presence' => 'mobile'] + $scope)->assertConflict();
        $this->patchJson($url, ['presence' => 'mobile'] + $scope)->assertOk()
            ->assertJsonFragment(['id' => $owner->id, 'presence' => 'mobile']);
        Auth::forgetGuards();
        $this->withToken($peer->createToken('game-test')->plainTextToken);
        $query = $url.'?teamId='.$owner->current_team_id.'&userId='.$peer->id;
        $this->getJson($query)->assertOk()->assertJsonFragment(['id' => $owner->id, 'presence' => 'mobile']);
        $this->travel(91)->seconds();
        $this->getJson($query)->assertOk()->assertJsonFragment(['id' => $owner->id, 'presence' => 'unknown']);
    }

    public function test_staff_can_read_office_presence_and_clients_cannot(): void
    {
        $owner = $this->manager();
        $member = $this->teammate($owner, 'collaborator');
        $member->removeRole('admin');
        $client = $this->teammate($owner, 'client');
        $url = '/api/growhit-game/presence';
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $member->id];

        Auth::forgetGuards();
        $this->withToken($member->createToken('game-test')->plainTextToken);
        $this->patchJson($url, ['userId' => $owner->id, 'presence' => 'office'] + $scope)->assertConflict();
        $this->patchJson($url, $scope + ['presence' => 'office'])->assertOk()
            ->assertJsonFragment(['id' => $member->id, 'presence' => 'office']);
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()
            ->assertJsonFragment(['id' => $member->id, 'presence' => 'office']);

        Auth::forgetGuards();
        $this->withToken($owner->createToken('game-test')->plainTextToken);
        $this->getJson($url.'?'.http_build_query(['userId' => $owner->id] + $scope))->assertOk()
            ->assertJsonFragment(['id' => $member->id, 'presence' => 'office']);

        Auth::forgetGuards();
        $this->withToken($client->createToken('game-test')->plainTextToken);
        $this->patchJson($url, ['userId' => $client->id, 'presence' => 'office'] + $scope)->assertForbidden();
        $this->getJson($url.'?'.http_build_query(['userId' => $client->id] + $scope))->assertForbidden();
    }

    public function test_workday_uses_only_the_current_players_schedule_and_excludes_breaks(): void
    {
        $owner = $this->manager();
        $peer = $this->teammate($owner, 'collaborator');
        config(['organization.revision_alpha_team_id' => $owner->current_team_id]);
        $owner->forceFill(['name' => 'Diego'])->save();
        $peer->forceFill(['name' => 'Leticia'])->save();
        $url = '/api/growhit-game/presence?teamId='.$owner->current_team_id.'&userId=';
        $this->travelTo(now('Europe/Madrid')->setDate(2026, 12, 16)->setTime(13, 30));
        $this->getJson($url.$owner->id)->assertOk()->assertJsonPath('workday.state', 'paused')
            ->assertJsonPath('workday.totalSeconds', 19800)->assertJsonPath('workday.remainingSeconds', 7200)
            ->assertJsonPath('workday.activeSeconds', 0)->assertJsonMissingPath('people.0.workday');
        $this->travel(1)->hour();
        $this->getJson($url.$owner->id)->assertOk()->assertJsonPath('workday.remainingSeconds', 5400);
        $this->travel(2)->hours();
        $this->getJson($url.$owner->id)->assertOk()->assertJsonPath('workday.state', 'finished')
            ->assertJsonPath('workday.remainingSeconds', 0);

        Auth::forgetGuards();
        $this->withToken($peer->createToken('game-test')->plainTextToken);
        $this->patchJson($url.$peer->id, ['presence' => 'office'])->assertOk()->assertJsonPath('workday.state', 'upcoming')
            ->assertJsonPath('workday.remainingSeconds', 18000);
        $this->travel(3)->hours();
        $this->getJson($url.$peer->id)->assertOk()->assertJsonPath('workday.remainingSeconds', 14400);
    }

    public function test_workday_uses_the_players_timezone_and_weekend_schedule(): void
    {
        $owner = $this->manager();
        $owner->forceFill(['name' => 'Germán'])->save();
        config(['organization.revision_alpha_team_id' => $owner->current_team_id, 'calendar.wall_clock_timezone' => 'Europe/Madrid']);
        $this->travelTo(now('Europe/Madrid')->setDate(2026, 12, 19)->setTime(16, 0));
        $url = '/api/growhit-game/presence?teamId='.$owner->current_team_id.'&userId='.$owner->id;
        $this->getJson($url)->assertOk()->assertJsonPath('zone', 'Europe/Madrid')
            ->assertJsonPath('workday.state', 'active')->assertJsonPath('workday.remainingSeconds', 18000);
        config(['organization.revision_alpha_team_id' => 0]);
        $this->getJson($url)->assertOk()->assertJsonPath('workday.state', 'off');
    }

    public function test_workday_respects_local_weekdays_attendance_pauses_and_a_new_day(): void
    {
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        $owner = $this->manager();
        config(['organization.revision_alpha_team_id' => 0, 'calendar.wall_clock_timezone' => 'Europe/Madrid']);
        $this->travelTo(now('Europe/Madrid')->setDate(2026, 12, 16)->setTime(11, 0));
        $scope = ['team_id' => $owner->current_team_id, 'user_id' => $owner->id];
        $url = '/api/growhit-game/presence?teamId='.$owner->current_team_id.'&userId='.$owner->id;
        $this->getJson($url)->assertOk()->assertJsonPath('workday.remainingSeconds', 21600);
        Attendance::query()->create($scope + [
            'start_at' => now()->utc()->subMinutes(90), 'paused_at' => now()->utc()->subMinutes(20), 'paused_seconds' => 600,
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('workday.state', 'paused')
            ->assertJsonPath('workday.remainingSeconds', 25200);
        $person = Contact::factory()->create($scope);
        $person->weeklyAvailability()->create(['team_id' => $owner->current_team_id, 'wednesday' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('workday.state', 'off');
        $this->travelTo(now('Europe/Madrid')->addDay()->setTime(9, 0));
        $this->getJson($url)->assertOk()->assertJsonPath('workday.state', 'active')
            ->assertJsonPath('workday.remainingSeconds', 28800);
    }

    public function test_presence_uses_timed_team_events_and_excludes_private_guest_data(): void
    {
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        $this->travelTo(now()->utc()->setTime(10, 0));
        $other = $this->manager();
        $owner = $this->manager();
        $peer = $this->teammate($owner);
        $team = ['team_id' => $owner->current_team_id];
        $person = Contact::factory()->create($team + ['user_id' => $owner->id]);
        $linked = Contact::factory()->create($team + ['email' => $peer->email]);
        $guest = Contact::factory()->create($team + ['name' => 'Ana', 'surname' => 'Gil']);
        $outside = Contact::factory()->create(['team_id' => $other->current_team_id]);
        $person->absences()->create($team + ['absence_date' => today(), 'reason' => 'Private']);
        $event = $team + ['title' => 'Planning', 'start' => now()->subMinutes(10), 'end' => now()->addMinutes(20), 'all_day' => false, 'notes' => 'Private'];
        CalendarEvent::query()->create($event)->guests()->sync([$person->id, $linked->id, $guest->id, $outside->id]);
        foreach ([['all_day' => true], ['end' => now()], ['team_id' => $other->current_team_id]] as $change)
        {
            CalendarEvent::query()->create($change + $event)->guests()->attach($person->id);
        }
        $url = '/api/growhit-game/presence?teamId='.$owner->current_team_id.'&userId='.$owner->id;
        $response = $this->getJson($url)->assertOk()->assertJsonCount(1, 'meetings')
            ->assertJsonPath('workday.state', 'off')
            ->assertJsonPath('meetings.0.title', 'Planning')->assertJsonPath('meetings.0.guests', ['Ana Gil'])
            ->assertJsonFragment(['id' => $owner->id, 'presence' => 'away'])
            ->assertDontSee('Private')->assertDontSee($guest->email);
        $this->assertEqualsCanonicalizing([$owner->id, $peer->id], $response->json('meetings.0.members'));
        $this->travel(20)->minutes();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'meetings');
    }

    public function test_simulated_schedule_only_changes_the_private_save(): void
    {
        $owner = $this->manager();
        $url = '/api/growhit-game/simulation';
        $body = ['userId' => $owner->id, 'teamId' => $owner->current_team_id, 'revision' => 0, 'company' => [
            'areas' => [['name' => 'Lab']], 'clients' => [], 'positions' => [],
            'people' => [['name' => 'Alex', 'presence' => 'mobile']],
            'packing' => ['packing', 'processing', 'delivered'],
            'agenda' => [['title' => 'Plan', 'start' => 540, 'end' => 600, 'members' => [0], 'guests' => []]],
            'cafe' => [[
                'id' => 1, 'version' => 1, 'name' => 'Ideas', 'description' => '', 'archived' => false,
                'messages' => [['author' => 'Alex', 'senderId' => 1, 'text' => 'Private', 'at' => now()->toISOString()]],
            ]],
        ]];
        foreach (['end' => 540, 'members' => [2]] as $key => $value)
        {
            $invalid = $body;
            $invalid['company']['agenda'][0][$key] = $value;
            $this->putJson($url, $invalid)->assertUnprocessable();
        }
        $this->putJson($url, $body)->assertOk();
        $this->getJson('/api/growhit-game')->assertJsonPath('saved.agenda.0.title', 'Plan')
            ->assertJsonPath('saved.packing.0', 'packing')
            ->assertJsonPath('saved.cafe.0.messages.0.text', 'Private');
        $this->getJson('/api/growhit-game/cafe?teamId='.$owner->current_team_id.'&userId='.$owner->id)
            ->assertOk()->assertJsonCount(0, 'topics');
        $this->assertSame(0, CalendarEvent::query()->count());
    }

    public function test_cafe_topics_are_shared_with_players_but_separate_from_private_games_and_other_teams(): void
    {
        $url = '/api/growhit-game/cafe';
        $this->getJson($url)->assertUnauthorized();
        $outsider = $this->manager();
        $owner = $this->manager();
        $peer = $this->teammate($owner);
        $employee = $this->teammate($owner, 'employee');
        $scope = $url.'?teamId='.$owner->current_team_id.'&userId=';
        $create = ['action' => 'create', 'name' => 'Ideas', 'description' => 'Share proposals'];
        $this->postJson($scope.$peer->id, $create)->assertConflict();
        $this->postJson($scope.$owner->id, ['action' => 'create', 'name' => '  '])->assertUnprocessable();
        $topic = $this->postJson($scope.$owner->id, $create)->assertOk()->assertJsonPath('version', 1)->json('id');
        $this->postJson($scope.$owner->id, ['name' => 'IDEAS'] + $create)->assertUnprocessable();
        $this->getJson('/api/growhit-game')->assertJsonPath('saved', null);
        Auth::forgetGuards();
        $this->withToken($peer->createToken('game-test')->plainTextToken);
        $this->getJson($scope.$peer->id)->assertJsonPath('topics.0.name', 'Ideas');
        $target = ['topicId' => $topic, 'version' => 1];
        $message = ['action' => 'message', 'text' => 'Hello', 'senderId' => $owner->id];
        $this->postJson($scope.$peer->id, $target + $message)->assertOk()->assertJsonPath('messages.0.senderId', $peer->id);
        $this->postJson($scope.$peer->id, $target + ['action' => 'edit', 'name' => 'Lab'])
            ->assertOk()->assertJsonPath('version', 2)->assertJsonPath('messages.0.text', 'Hello');
        $this->postJson($scope.$peer->id, $target + ['action' => 'archive'])->assertConflict();
        $target['version'] = 2;
        $this->postJson($scope.$peer->id, $target + ['action' => 'archive'])->assertOk()->assertJsonPath('archived', true);
        $target['version'] = 3;
        $this->postJson($scope.$peer->id, $target + $message)->assertConflict();
        $this->postJson($scope.$peer->id, $target + ['action' => 'reopen'])->assertOk()->assertJsonPath('archived', false);
        $this->getJson($scope.$peer->id.'&topicId='.$topic)->assertJsonPath('topics.0.messages.0.text', 'Hello');
        Auth::forgetGuards();
        $this->withToken($employee->createToken('game-test')->plainTextToken);
        $this->getJson($scope.$employee->id)->assertOk()->assertJsonPath('topics.0.name', 'Lab');
        $this->postJson($scope.$employee->id, ['topicId' => $topic, 'version' => 4, 'action' => 'message', 'text' => 'From staff'])
            ->assertOk()->assertJsonPath('messages.1.senderId', $employee->id);
        $this->postJson($scope.$employee->id, ['topicId' => $topic, 'version' => 4, 'action' => 'edit', 'name' => 'Hack'])
            ->assertForbidden();
        Auth::forgetGuards();
        $other = $url.'?teamId='.$outsider->current_team_id.'&userId='.$outsider->id;
        $this->withToken($outsider->createToken('game-test')->plainTextToken)->getJson($other)->assertJsonCount(0, 'topics');
        $this->getJson($other.'&topicId='.$topic)->assertNotFound();
        $this->postJson($other, $target + $message)->assertNotFound();
    }

    public function test_chat_is_private_and_only_marks_displayed_incoming_messages_as_read(): void
    {
        $url = '/api/growhit-game/chat';
        $owner = $this->manager();
        $peer = $this->teammate($owner);
        $third = $this->teammate($owner);
        $body = ['teamId' => $owner->current_team_id, 'userId' => $owner->id, 'peerId' => $peer->id];
        $this->postJson($url.'?'.http_build_query($body), ['text' => 'First'])->assertOk();
        $this->postJson($url, $body + ['text' => 'Second'])->assertOk();
        $this->getJson('/api/growhit-game')->assertJsonPath('saved', null)->assertJsonMissing(['text' => 'First']);

        Auth::forgetGuards();
        $this->withToken($third->createToken('game-test')->plainTextToken);
        $other = ['teamId' => $owner->current_team_id, 'userId' => $third->id, 'peerId' => $peer->id];
        $this->getJson($url.'?'.http_build_query($other))->assertOk()->assertJsonCount(0, 'messages')
            ->assertJsonMissing(['text' => 'Second']);

        Auth::forgetGuards();
        $this->withToken($peer->createToken('game-test')->plainTextToken);
        $reply = ['teamId' => $owner->current_team_id, 'userId' => $peer->id, 'peerId' => $owner->id];
        $this->getJson($url.'?'.http_build_query($reply))->assertOk()->assertJsonPath('messages.0.senderId', $owner->id)
            ->assertJsonPath('messages.1.text', 'Second')->assertJsonFragment(['unread' => 2]);
        $this->patchJson($url.'?'.http_build_query($reply), ['through' => 1])->assertOk();
        $this->postJson($url, $reply + ['text' => 'Answer'])->assertOk();
        $this->getJson($url.'?'.http_build_query($reply))->assertJsonFragment(['unread' => 1])
            ->assertJsonPath('messages.0.read', true)->assertJsonPath('messages.1.read', false)
            ->assertJsonPath('messages.2.senderId', $peer->id);
        $this->assertSame(1, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_GROWHIT_CHAT)->count());
    }

    public function test_game_departments_are_real_team_rows_and_shared_edits_only_override_the_local_catalog(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $other = $this->manager();
        $owner = $this->manager();
        $member = $this->teammate($owner, 'employee');
        $shared = EnterpriseDepartment::query()->create(['name' => 'Studio', 'color' => '#123456']);
        $url = '/api/growhit-game/departments';
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id, 'confirmed' => true];
        $create = $scope + ['name' => '  New   department ', 'color' => '#00aa22', 'icon' => 'building'];
        $id = $this->postJson($url, ['departmentId' => null] + $create)->assertOk()
            ->assertJsonStructure(['team', 'people', 'processes', 'projects', 'tasks', 'saved', 'revision'])
            ->assertJsonPath('permissions.manageDepartments', true)
            ->assertJsonPath('departments.0.name', 'New department')->assertJsonPath('departments.0.icon', 'building')
            ->assertJsonMissingPath('departments.0.team_id')->json('departmentId');
        $this->assertDatabaseHas('enterprise_departments', [
            'id' => $id, 'team_id' => $owner->current_team_id, 'name' => 'New department', 'color' => '#00aa22', 'icon' => 'building',
        ]);
        $this->assertTrue(validator(['id' => $id], ['id' => EnterpriseDepartment::visibleIdRule()])->passes());
        $this->postJson($url, ['name' => 'new DEPARTMENT'] + $create)->assertJsonValidationErrors('name');
        $this->postJson($url, ['name' => 'studio', 'departmentId' => $id] + $create)->assertJsonValidationErrors('name');

        foreach ([$id => 'Engineering', $shared->id => 'Creative'] as $departmentId => $name)
        {
            $this->postJson('/api/growhit-game/assignments', $scope + [
                'action' => 'position', 'departmentId' => $departmentId, 'responsibleId' => $member->id,
                'title' => 'Director', 'hours' => 8,
            ])->assertOk()->assertJsonFragment(['department_id' => $departmentId]);
            $details = ['name' => $name, 'color' => '#ABC123', 'icon' => 'code'];
            $this->postJson($url, $scope + ['departmentId' => $departmentId] + $details)->assertOk()
                ->assertJsonPath('departmentId', $departmentId)->assertJsonFragment(['id' => $departmentId] + $details);
            $this->postJson('/api/growhit-game/agents', $scope + [
                'action' => 'start', 'version' => 0, 'departmentId' => $departmentId,
                'peerId' => $member->id, 'text' => 'Prepare a plan',
            ])->assertOk()->assertJsonPath('department', $name);
        }
        Queue::assertPushed(RunGrowhitAgent::class, 2);
        $this->postJson($url, ['name' => 'Creative'] + $create)->assertJsonValidationErrors('name');
        $this->assertDatabaseHas('enterprise_departments', ['id' => $id, 'team_id' => $owner->current_team_id, 'name' => 'Engineering']);
        $this->assertDatabaseHas('enterprise_departments', ['id' => $shared->id, 'team_id' => null, 'name' => 'Studio', 'color' => '#123456', 'icon' => null]);
        $this->getJson('/api/growhit-game')->assertOk()->assertJsonPath('departments.0.name', 'Creative')
            ->assertJsonPath('departments.1.name', 'Engineering')->assertJsonPath('revision', 0);

        Auth::forgetGuards();
        $this->withToken($member->createToken('game-test')->plainTextToken)
            ->getJson('/api/growhit-game/member')->assertOk()->assertJsonCount(2, 'positions')
            ->assertJsonFragment(['department' => 'Creative'])->assertJsonFragment(['department' => 'Engineering']);
        $this->postJson($url, ['userId' => $member->id] + $create)->assertForbidden();

        Auth::forgetGuards();
        $this->withToken($other->createToken('game-test')->plainTextToken)
            ->getJson('/api/growhit-game')->assertOk()->assertJsonCount(1, 'departments')
            ->assertJsonPath('departments.0.name', 'Studio')->assertJsonPath('departments.0.color', '#123456')
            ->assertJsonMissingPath('departments.0.icon');
        $this->assertTrue(validator(['id' => $shared->id], ['id' => EnterpriseDepartment::visibleIdRule()])->passes());
    }

    public function test_default_departments_are_repeatable_and_respect_existing_team_areas(): void
    {
        $other = $this->manager();
        $owner = $this->manager();
        $local = EnterpriseDepartment::query()->create([
            'team_id' => $owner->current_team_id, 'name' => 'MARKETING', 'color' => '#abcdef',
        ]);
        $this->seed(EnterpriseDepartmentSeeder::class);
        $this->seed(EnterpriseDepartmentSeeder::class);
        $global = EnterpriseDepartment::query()->whereNull('team_id')->where('name', 'Marketing')->sole();
        $url = '/api/growhit-game';
        $response = $this->getJson($url)->assertOk();
        $this->assertSame([$local->id], collect($response->json('departments'))
            ->filter(fn (array $area): bool => strtolower($area['name']) === 'marketing')->pluck('id')->all());
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id, 'confirmed' => true];
        $this->postJson($url.'/departments', $scope + ['departmentId' => $local->id, 'enabled' => false])
            ->assertOk()->assertJsonPath('disabledDepartments.0.id', $local->id)->assertJsonMissing(['name' => 'Marketing']);
        $this->postJson($url.'/departments', $scope + ['name' => 'Marketing', 'color' => '#333333', 'icon' => 'building'])
            ->assertJsonValidationErrors('name');
        $this->postJson($url.'/departments', $scope + ['departmentId' => $local->id, 'enabled' => true])
            ->assertOk()->assertJsonCount(0, 'disabledDepartments')->assertJsonFragment(['name' => 'MARKETING']);

        Auth::forgetGuards();
        $this->withToken($other->createToken('game-test')->plainTextToken);
        $catalog = collect($this->getJson($url)->assertOk()->json('departments'));
        $keys = [
            'Dirección' => 'direction',
            'Administración' => 'administration',
            'Comercial' => 'commercial',
            'Producción' => 'operations',
            'Marketing' => 'marketing',
        ];
        foreach ($keys as $name => $key)
        {
            $area = $catalog->sole('name', $name);
            $this->assertTrue($area['shared']);
            $this->assertSame($key, $area['key']);
        }
        $this->assertSame($global->id, $catalog->sole('name', 'Marketing')['id']);
        $this->assertSame(GrowhitDepartmentKey::Marketing, $global->fresh()->key);
        $this->postJson($url.'/departments', [
            'teamId' => $other->current_team_id, 'userId' => $other->id, 'confirmed' => true,
            'departmentId' => $local->id, 'enabled' => false,
        ])->assertNotFound();
    }

    public function test_disabling_a_shared_area_hides_its_positions_and_agent_only_for_that_team_until_reenabled(): void
    {
        Queue::fake();
        $other = $this->manager();
        $owner = $this->manager();
        $member = $this->teammate($owner, 'employee');
        $area = EnterpriseDepartment::query()->create(['name' => 'Marketing', 'color' => '#ff8bb2']);
        $url = '/api/growhit-game';
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id, 'confirmed' => true, 'departmentId' => $area->id];
        $details = ['name' => 'Marketing digital', 'icon' => 'megaphone', 'color' => '#112233'];
        $this->postJson($url.'/departments', $scope + $details)->assertOk();
        $position = ['action' => 'position', 'responsibleId' => $member->id, 'title' => 'Editor', 'hours' => 4];
        $id = $this->postJson($url.'/assignments', $scope + $position)->assertOk()->json('processes.0.id');
        $brief = ['action' => 'start', 'version' => 0, 'text' => 'Prepare a launch plan'];
        $this->postJson($url.'/agents', $scope + $brief)->assertOk();
        $this->postJson($url.'/departments', $scope + ['enabled' => false])->assertOk()
            ->assertJsonCount(0, 'departments')->assertJsonCount(0, 'processes')
            ->assertJsonPath('disabledDepartments.0.name', $details['name']);
        $agentFeed = $url.'/agents?teamId='.$owner->current_team_id.'&userId='.$owner->id;
        $this->getJson($agentFeed)->assertOk()->assertJsonCount(0, 'runs');
        $this->postJson($url.'/agents', $scope + $brief)->assertNotFound();
        $this->postJson($url.'/assignments', $scope + $position)->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'departments');

        Auth::forgetGuards();
        $this->withToken($member->createToken('game-test')->plainTextToken);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'disabledDepartments')->assertJsonCount(0, 'processes');
        $this->getJson($url.'/member')->assertOk()->assertJsonCount(0, 'positions');
        $this->postJson($url.'/departments', ['userId' => $member->id, 'enabled' => true] + $scope)->assertForbidden();
        Auth::forgetGuards();
        $this->withToken($other->createToken('game-test')->plainTextToken);
        $this->getJson($url)->assertOk()->assertJsonPath('departments.0.name', 'Marketing')->assertJsonCount(0, 'disabledDepartments');
        Auth::forgetGuards();
        $this->withToken($owner->createToken('game-test')->plainTextToken);
        $this->postJson($url.'/departments', $scope + ['enabled' => true])->assertOk()
            ->assertJsonFragment($details)->assertJsonPath('processes.0.id', $id)
            ->assertJsonPath('processes.0.responsible_id', $member->id)->assertJsonCount(0, 'disabledDepartments');
        $this->getJson($agentFeed)->assertOk()->assertJsonCount(1, 'runs');
    }

    public function test_game_department_ids_are_not_visible_or_assignable_outside_their_team(): void
    {
        $owner = $this->manager();
        $other = $this->manager();
        $url = '/api/growhit-game/departments';
        $create = ['name' => 'Engineering', 'color' => '#123456', 'icon' => 'code'];
        $id = EnterpriseDepartment::query()->create(['team_id' => $owner->current_team_id] + $create)->id;
        $this->assertNull(EnterpriseDepartment::query()->find($id));
        $this->getJson('/api/growhit-game')->assertOk()->assertJsonCount(0, 'departments');
        $this->assertNull(EnterpriseDepartment::query()->find($id));
        $this->assertFalse(validator(['id' => $id], ['id' => EnterpriseDepartment::visibleIdRule()])->passes());
        $otherScope = ['teamId' => $other->current_team_id, 'userId' => $other->id, 'confirmed' => true, 'departmentId' => $id];
        $this->postJson($url, $otherScope + $create)->assertNotFound();
        $this->postJson('/api/growhit-game/assignments', $otherScope + [
            'action' => 'position', 'responsibleId' => $other->id, 'title' => 'Director', 'hours' => 8,
        ])->assertNotFound();
        $this->postJson('/api/growhit-game/agents', $otherScope + [
            'action' => 'start', 'version' => 0, 'text' => 'Prepare a plan',
        ])->assertNotFound();
        $this->postJson($url, ['departmentId' => null] + $otherScope + $create)->assertOk();
        $this->assertDatabaseCount('enterprise_departments', 2);
    }

    public function test_game_department_writes_require_matching_identity_confirmation_and_valid_details(): void
    {
        $url = '/api/growhit-game/departments';
        $this->postJson($url)->assertUnauthorized();
        $owner = $this->manager();
        $data = [
            'teamId' => $owner->current_team_id, 'userId' => $owner->id, 'confirmed' => true,
            'name' => 'Studio', 'color' => '#123456', 'icon' => 'settings',
        ];
        $this->postJson($url, ['userId' => 9999] + $data)->assertConflict();
        $this->postJson($url, ['teamId' => 9999] + $data)->assertConflict();
        $this->postJson($url, ['departmentId' => 9999] + $data)->assertNotFound();
        $this->postJson($url, ['enabled' => false] + $data)->assertJsonValidationErrors(['departmentId', 'name']);
        $this->postJson($url, ['enabled' => 'false', 'departmentId' => 1] + $data)->assertJsonValidationErrors('enabled');
        $this->postJson($url, [
            'confirmed' => false, 'departmentId' => 0, 'name' => '   ', 'color' => '#abc', 'icon' => 'unknown',
        ] + $data)->assertUnprocessable()->assertJsonValidationErrors(['confirmed', 'departmentId', 'name', 'color', 'icon']);
        $this->postJson($url, ['name' => str_repeat('a', 81), 'confirmed' => 'yes'] + $data)
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'confirmed']);
        $this->assertDatabaseCount('enterprise_departments', 0);
        $this->assertSame(0, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_GROWHIT_DEPARTMENT)->count());
        $this->postJson($url, ['name' => str_repeat('a', 80)] + $data)->assertOk();
    }

    public function test_managers_can_link_staff_to_empty_departments_and_assign_standalone_tasks(): void
    {
        $this->seed(TaskStatusSeeder::class);
        $outside = $this->manager();
        $owner = $this->manager();
        $person = $this->teammate($owner, 'collaborator');
        $person->syncRoles([Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web'])]);
        $client = $this->teammate($owner, 'client');
        $department = EnterpriseDepartment::query()->create(['name' => 'Design', 'color' => '#453899']);
        $url = '/api/growhit-game/assignments';
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id, 'confirmed' => true];
        $position = $scope + ['action' => 'position', 'departmentId' => $department->id, 'title' => 'Designer',
            'hours' => 8, 'responsibleId' => $person->id];
        $this->postJson($url, ['confirmed' => false] + $position)->assertUnprocessable();
        $this->postJson($url, ['teamId' => $outside->current_team_id] + $position)->assertConflict();
        foreach ([$outside, $client] as $invalid)
        {
            $this->postJson($url, ['responsibleId' => $invalid->id] + $position)->assertForbidden();
        }
        $id = $this->postJson($url, $position)->assertOk()->assertJsonPath('processes.0.responsible_id', $person->id)
            ->assertJsonPath('processes.0.department_id', $department->id)->json('processes.0.id');
        $this->postJson($url, $position)->assertConflict();
        $change = $scope + ['action' => 'replace', 'recordId' => $id, 'previousId' => $person->id, 'responsibleId' => $owner->id];
        $this->postJson($url, $change)->assertOk()->assertJsonPath('processes.0.responsible_id', $owner->id);
        $this->postJson($url, $change)->assertConflict();
        $this->postJson($url, ['title' => 'Reviewer'] + $position)->assertOk();
        $task = $scope + ['action' => 'task', 'title' => 'Review', 'responsibleId' => $person->id,
            'hours' => 1.5, 'due' => today()->addDay()->toDateString()];
        $this->postJson($url, ['responsibleId' => $outside->id] + $task)->assertForbidden();
        $this->postJson($url, $task)->assertOk()->assertJsonPath('tasks.0.responsible_id', $person->id)
            ->assertJsonPath('tasks.0.standalone', true)->assertJsonPath('tasks.0.status', 'TO_DO');
        $this->postJson($url, ['responsibleId' => $owner->id] + $task)->assertOk();
        $technical = EnterpriseDepartment::query()->create(['name' => 'Tecnica', 'color' => '#64dec4']);
        $move = $scope + ['action' => 'move', 'recordId' => $id, 'previousId' => $owner->id, 'departmentId' => $technical->id];
        $this->postJson($url, ['departmentId' => $department->id] + $move)->assertConflict();
        $this->postJson($url, ['previousId' => $person->id] + $move)->assertConflict();
        $moved = collect($this->postJson($url, $move)->assertOk()->json('processes'))->firstWhere('id', $id);
        $this->assertSame($technical->id, $moved['department_id']);
        $this->assertSame($owner->id, $moved['responsible_id']);
        $this->postJson($url, $move)->assertConflict();
        $chat = '/api/growhit-game/chat';
        $this->postJson($chat, $scope + ['peerId' => $person->id, 'text' => 'Hi'])->assertOk();
        Auth::forgetGuards();
        $this->withToken($person->createToken('game-test')->plainTextToken);
        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonFragment(['name' => 'Reviewer'])
            ->assertJsonFragment(['name' => 'Design'])
            ->assertJsonPath('permissions.roles', false)
            ->assertJsonPath('permissions.manageDepartments', false)
            ->assertJsonCount(2, 'processes');
        $this->getJson('/api/growhit-game/member')->assertOk()->assertJsonCount(1, 'tasks')
            ->assertJsonCount(1, 'positions')->assertJsonPath('positions.0.name', 'Reviewer')
            ->assertJsonPath('positions.0.department', 'Design')
            ->assertJsonPath('tasks.0.title', 'Review')->assertJsonMissingPath('clients')->assertJsonMissingPath('finance');
        $this->getJson('/api/growhit-game/operations/inbox?gameUser='.$person->id.'&gameTeam='.$owner->current_team_id)->assertForbidden();
        $this->postJson($url, ['userId' => $person->id] + $task)->assertForbidden();
        $identity = ['userId' => $person->id, 'teamId' => $owner->current_team_id, 'peerId' => $owner->id];
        $this->getJson($chat.'?'.http_build_query($identity))->assertOk()->assertJsonPath('messages.0.text', 'Hi');
        $this->postJson($chat, $identity + ['text' => 'Reply'])->assertOk();
        Auth::forgetGuards();
        $this->withToken($client->createToken('game-test')->plainTextToken);
        $this->getJson('/api/growhit-game')->assertForbidden();
        $this->getJson('/api/growhit-game/member')->assertForbidden();
        $this->postJson($chat, ['userId' => $client->id, 'text' => 'Hello'] + $identity)->assertForbidden();
    }

    public function test_collaborator_without_current_team_can_open_the_office(): void
    {
        $owner = $this->manager();
        $person = User::factory()->create(['current_team_id' => null]);
        $person->assignRole(Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']));
        $owner->currentTeam->users()->attach($person->id, ['role' => 'collaborator']);
        $area = EnterpriseDepartment::query()->create(['name' => 'Ops', 'color' => '#112233']);
        EnterpriseOrganization::query()->create([
            'team_id' => $owner->current_team_id,
            'department_id' => $area->id,
            'name' => 'QA',
            'description' => 'QA',
            'responsible_id' => $person->id,
            'time_allocation' => '8 hs semanales',
            'order' => 1,
        ]);

        Auth::forgetGuards();
        $this->withToken($person->createToken('game-test')->plainTextToken);

        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('team.id', $owner->current_team_id)
            ->assertJsonPath('userId', $person->id)
            ->assertJsonPath('processes.0.name', 'QA')
            ->assertJsonPath('departments.0.name', 'Ops');

        $this->assertSame($owner->current_team_id, $person->fresh()->current_team_id);
    }

    public function test_department_agent_asks_only_the_linked_peer_and_finishes_after_their_reply(): void
    {
        AnonymousAgent::fake(['¿A qué público?', 'Propuesta para comercios.']);
        $owner = $this->manager();
        $peer = $this->teammate($owner, 'collaborator');
        $other = $this->teammate($owner, 'collaborator');
        $area = EnterpriseDepartment::query()->create(['name' => 'Marketing', 'color' => '#123456']);
        EnterpriseOrganization::query()->create([
            'team_id' => $owner->current_team_id, 'department_id' => $area->id, 'responsible_id' => $peer->id,
            'name' => 'Design', 'description' => 'Design', 'time_allocation' => '8 h semanales', 'order' => 1,
        ]);
        $url = '/api/growhit-game/agents';
        $scope = ['userId' => $owner->id, 'teamId' => $owner->current_team_id];
        $brief = $scope + ['action' => 'start', 'departmentId' => $area->id, 'version' => 0, 'confirmed' => true,
            'peerId' => $peer->id, 'text' => 'Prepare a launch plan'];
        $this->postJson($url, ['teamId' => 9999] + $brief)->assertConflict();
        $this->postJson($url, ['confirmed' => false] + $brief)->assertUnprocessable();
        $this->postJson($url, ['peerId' => $other->id] + $brief)->assertForbidden();
        $this->postJson($url, $brief)->assertOk()->assertJsonPath('state', 'queued');
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertJsonPath('runs.0.state', 'waiting');
        $this->postJson($url, $brief)->assertConflict();
        $answer = ['action' => 'answer', 'departmentId' => $area->id, 'version' => 1, 'confirmed' => true, 'text' => 'Comercios'];
        $this->postJson($url, $scope + $answer)->assertForbidden();
        Auth::forgetGuards();
        $this->withToken($other->createToken('game-test')->plainTextToken);
        $scope['userId'] = $other->id;
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertJsonCount(0, 'runs');
        $this->postJson($url, $scope + $answer)->assertForbidden();
        Auth::forgetGuards();
        $this->withToken($peer->createToken('game-test')->plainTextToken);
        $scope['userId'] = $peer->id;
        $this->postJson($url, $scope + $brief)->assertForbidden();
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertJsonPath('runs.0.question', '¿A qué público?');
        $this->postJson($url, $scope + $answer)->assertOk();
        $this->postJson($url, $scope + $answer)->assertConflict();
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertJsonPath('runs.0.state', 'done')
            ->assertJsonPath('runs.0.result', 'Propuesta para comercios.');
        EnterpriseOrganization::query()->where('responsible_id', $peer->id)->update(['responsible_id' => $other->id]);
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertJsonCount(0, 'runs');
    }

    private function storyboard(string $title): array
    {
        return [
            'headline' => $title,
            'body' => 'Conocé la propuesta.',
            'scenes' => array_map(fn (int $i): array => [
                'caption' => 'Escena '.$i, 'visual' => 'Oficina con luz natural', 'spoken' => 'Descubrí el producto.',
            ], [1, 2, 3]),
        ];
    }

    public function test_marketing_waits_for_the_author_to_approve_the_exact_storyboard_before_rendering_once(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $owner = $this->manager();
        $teamId = $owner->current_team_id;
        $area = EnterpriseDepartment::query()->create(['name' => 'Marketing digital', 'color' => '#123456']);
        $url = '/api/growhit-game/agents';
        $scope = ['teamId' => $teamId, 'userId' => $owner->id];
        $base = $scope + ['departmentId' => $area->id, 'confirmed' => true];
        $brief = 'Prepará un vídeo publicitario para comercios.';
        $board = $this->storyboard('Comercios');
        $this->mock(PaidAdVideoScriptService::class)->shouldReceive('suggest')->once()
            ->withArgs(fn ($team, $context): bool => $team->id === $teamId && $context['goal'] === $brief)
            ->andReturn($board);
        $videos = $this->mock(PaidAdVideoGenerationService::class);
        $this->postJson($url, $base + ['action' => 'start', 'version' => 0, 'text' => $brief])
            ->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('stage', 'storyboard')
            ->assertJsonPath('avatarId', $owner->id);
        Queue::pushed(RunGrowhitAgent::class)->first()->handle();
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('runs.0.state', 'waiting')->assertJsonPath('runs.0.stage', 'review')
            ->assertJsonPath('runs.0.peerId', $owner->id)->assertJsonPath('runs.0.storyboard', $board)
            ->assertJsonPath('runs.0.question', fn (string $question): bool => str_contains($question, 'Escena 3') && str_contains($question, 'APROBAR VIDEO'));
        $reply = $base + ['action' => 'answer', 'version' => 1];
        $this->postJson($url, $reply + ['text' => 'Me gusta'])->assertUnprocessable();
        $this->postJson($url, ['confirmed' => false, 'text' => 'APROBAR VIDEO'] + $reply)->assertUnprocessable();
        Queue::assertPushed(RunGrowhitAgent::class, 1);
        $this->postJson($url, $reply + ['text' => 'APROBAR VIDEO'])->assertOk()
            ->assertJsonPath('state', 'queued')->assertJsonPath('stage', 'production');
        $jobs = Queue::pushed(RunGrowhitAgent::class);
        $this->assertCount(2, $jobs);
        $this->assertSame('database-meetings', $jobs->last()->connection);
        $this->assertGreaterThan($jobs->last()->timeout, config('queue.connections.database-meetings.retry_after'));
        $this->postJson($url, $reply + ['text' => 'APROBAR VIDEO'])->assertConflict();
        $asset = ['url' => 'https://example.test/approved.mp4', 'media' => 'video'];
        $videos->shouldReceive('render')->once()->withArgs(function ($id, $videoId, $payload) use ($teamId, $board): bool
        {
            $current = TeamSnapshot::query()->forTeam($teamId)->ofType(TeamSnapshot::TYPE_GROWHIT_AGENT)->firstOrFail()->payload;

            return $id === $teamId && $current['videoId'] === $videoId && $payload === $board && $current['state'] === 'working';
        });
        $videos->shouldReceive('status')->once()->andReturn(['status' => 'ready', 'asset' => $asset]);
        $jobs->last()->handle();
        $jobs->last()->handle();
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('runs.0.state', 'done')->assertJsonPath('runs.0.approvedBy', $owner->id)
            ->assertJsonPath('runs.0.video.url', $asset['url']);
    }

    public function test_storyboard_author_can_explicitly_animate_selected_scenes_only(): void
    {
        config(['queue.default' => 'database', 'ai.providers.xai.key' => null]);
        Queue::fake();
        $owner = $this->manager();
        $area = EnterpriseDepartment::query()->create(['name' => 'Marketing', 'color' => '#123456']);
        $url = '/api/growhit-game/agents';
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $base = $scope + ['departmentId' => $area->id, 'confirmed' => true];
        $board = $this->storyboard('Producto');
        $this->mock(PaidAdVideoScriptService::class)->shouldReceive('suggest')->once()->andReturn($board);
        $this->postJson($url, $base + ['action' => 'start', 'version' => 0, 'text' => 'Prepará un spot publicitario'])->assertOk();
        Queue::pushed(RunGrowhitAgent::class)->first()->handle();
        $reply = $base + ['action' => 'answer', 'version' => 1];
        $approval = 'APROBAR VIDEO CON MOVIMIENTO: 1,3';
        $this->postJson($url, $reply + ['text' => $approval])->assertUnprocessable();

        config(['ai.providers.xai.key' => 'test-key']);
        $this->getJson($url.'?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('runs.0.question', fn (string $text): bool => str_contains($text, $approval));
        foreach (['4', '1, 1', '1,', ''] as $selection)
        {
            $this->postJson($url, $reply + ['text' => 'APROBAR VIDEO CON MOVIMIENTO: '.$selection])->assertUnprocessable();
        }
        Queue::assertPushed(RunGrowhitAgent::class, 1);
        $board['scenes'][0]['motion'] = true;
        $board['scenes'][2]['motion'] = true;
        $this->postJson($url, $reply + ['text' => $approval])->assertOk()
            ->assertJsonPath('stage', 'production')->assertJsonPath('storyboard', $board);
        Queue::assertPushed(RunGrowhitAgent::class, 2);
    }

    public function test_storyboard_feedback_is_opt_in_scoped_and_cannot_start_video_production(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $owner = $this->manager();
        $peer = $this->teammate($owner, 'collaborator');
        $other = $this->teammate($owner, 'employee');
        $area = EnterpriseDepartment::query()->create(['name' => 'Marketing', 'color' => '#123456']);
        $url = '/api/growhit-game/agents';
        $base = ['teamId' => $owner->current_team_id, 'departmentId' => $area->id, 'confirmed' => true];
        $reply = $base + ['action' => 'answer'];
        $as = function (User $user) use ($url, $base): string
        {
            Auth::forgetGuards();
            $this->withToken($user->createToken('game-test')->plainTextToken);

            return $url.'?'.http_build_query(['userId' => $user->id, 'teamId' => $base['teamId']]);
        };
        $this->mock(PaidAdVideoScriptService::class)->shouldReceive('suggest')->twice()
            ->andReturn($this->storyboard('Primera'), $this->storyboard('Revisada'));
        $this->mock(PaidAdVideoGenerationService::class)->shouldNotReceive('render');
        $this->postJson($url, $base + ['userId' => $owner->id, 'action' => 'start', 'version' => 0, 'text' => 'Creá un reel publicitario.'])->assertOk();
        Queue::pushed(RunGrowhitAgent::class)->first()->handle();
        $this->getJson($as($peer))->assertJsonCount(0, 'runs');
        $this->postJson($url, $reply + ['userId' => $peer->id, 'version' => 1, 'text' => 'A FAVOR'])->assertForbidden();
        $as($owner);
        $this->postJson($url, $reply + ['userId' => $owner->id, 'version' => 1, 'text' => 'PEDIR VOTOS'])
            ->assertOk()->assertJsonPath('shared', true)->assertJsonPath('version', 2)->assertJsonPath('state', 'waiting');
        $this->getJson($as($peer))->assertOk()->assertJsonPath('runs.0.peerId', $peer->id)
            ->assertJsonPath('runs.0.avatarId', $owner->id)->assertJsonPath('runs.0.brief', 'Revisión de storyboard')
            ->assertJsonPath('runs.0.bubble', fn (string $value): bool => str_contains($value, 'voto'));
        $vote = $reply + ['userId' => $peer->id, 'version' => 2];
        $this->postJson($url, $vote + ['text' => 'APROBAR VIDEO'])->assertForbidden();
        $this->postJson($url, $vote + ['text' => 'APROBAR VIDEO CON MOVIMIENTO: 1'])->assertForbidden();
        $this->postJson($url, $vote + ['text' => 'EN CONTRA'])->assertOk();
        $this->postJson($url, $vote + ['text' => 'A FAVOR'])->assertOk();
        $this->postJson($url, $vote + ['text' => 'Mejoraría el cierre'])->assertJsonCount(1, 'feedback')
            ->assertJsonPath('feedback.0.vote', 'yes')->assertJsonPath('feedback.0.comment', 'Mejoraría el cierre');
        $this->getJson($as($other))->assertJsonCount(0, 'runs.0.feedback');
        $this->postJson($url, $reply + ['userId' => $other->id, 'version' => 2, 'text' => 'EN CONTRA'])->assertOk();
        $this->getJson($as($owner))->assertJsonCount(2, 'runs.0.feedback');
        Queue::assertPushed(RunGrowhitAgent::class, 1);
        $this->postJson($url, $reply + ['userId' => $owner->id, 'version' => 2, 'text' => 'CAMBIOS: Mejorá el cierre'])
            ->assertOk()->assertJsonPath('stage', 'storyboard')->assertJsonPath('state', 'queued');
        Queue::pushed(RunGrowhitAgent::class)->last()->handle();
        $this->postJson($url, $reply + ['userId' => $owner->id, 'version' => 2, 'text' => 'APROBAR VIDEO'])->assertConflict();
        $this->getJson($as($owner))->assertJsonPath('runs.0.storyboard.headline', 'Revisada')
            ->assertJsonPath('runs.0.shared', false)->assertJsonCount(0, 'runs.0.feedback');
        $this->getJson($as($peer))->assertJsonCount(0, 'runs');
        Queue::assertPushed(RunGrowhitAgent::class, 2);
    }

    public function test_an_approved_video_can_be_cancelled_in_queue_and_missing_assets_never_count_as_done(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();
        $owner = $this->manager();
        $area = EnterpriseDepartment::query()->create(['name' => 'Marketing', 'color' => '#123456']);
        $url = '/api/growhit-game/agents';
        $scope = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $base = $scope + ['departmentId' => $area->id, 'confirmed' => true];
        $this->mock(PaidAdVideoScriptService::class)->shouldReceive('suggest')->twice()
            ->andReturn($this->storyboard('Promoción'));
        $videos = $this->mock(PaidAdVideoGenerationService::class);
        $videos->shouldReceive('render')->once();
        $videos->shouldReceive('status')->once()->andReturn(['status' => 'failed', 'asset' => null]);
        foreach ([0, 3] as $version)
        {
            $this->postJson($url, $base + ['action' => 'start', 'version' => $version, 'text' => 'Prepará un spot publicitario'])->assertOk();
            Queue::pushed(RunGrowhitAgent::class)->last()->handle();
            $this->postJson($url, $base + ['action' => 'answer', 'version' => $version + 1, 'text' => 'APROBAR VIDEO'])->assertOk();
            $job = Queue::pushed(RunGrowhitAgent::class)->last();
            $this->assertSame('redis-meetings', $job->connection);
            if ($version === 0)
            {
                $this->postJson($url, $base + ['action' => 'cancel', 'version' => 2])->assertOk();
            }
            $job->handle();
            $this->getJson($url.'?'.http_build_query($scope))->assertOk()
                ->assertJsonPath('runs.0.state', $version === 0 ? 'cancelled' : 'failed')
                ->assertJsonMissingPath('runs.0.video')->assertJsonMissingPath('runs.0.result');
        }
    }

    public function test_cancelled_department_agent_cannot_overwrite_a_later_brief(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        AnonymousAgent::fake(['Draft']);
        $owner = $this->manager();
        $area = EnterpriseDepartment::query()->create(['name' => 'Sales', 'color' => '#123456']);
        $scope = ['userId' => $owner->id, 'teamId' => $owner->current_team_id];
        $url = '/api/growhit-game/agents';
        $base = $scope + ['departmentId' => $area->id, 'confirmed' => true];
        $this->postJson($url, $base + ['action' => 'start', 'text' => 'First', 'version' => 0])->assertOk();
        $this->postJson($url, $base + ['action' => 'cancel', 'version' => 1])->assertOk();
        $this->postJson($url, $base + ['action' => 'start', 'text' => 'Second', 'version' => 2])->assertOk();
        $jobs = Queue::pushed(RunGrowhitAgent::class);
        $this->assertCount(2, $jobs);
        $jobs->first()->handle();
        $this->getJson($url.'?'.http_build_query($scope))->assertJsonPath('runs.0.state', 'queued');
        $jobs->last()->handle();
        $this->getJson($url.'?'.http_build_query($scope))->assertJsonPath('runs.0.result', 'Draft')
            ->assertJsonPath('runs.0.brief', 'Second');
    }

    public function test_reception_lists_the_five_latest_open_team_tickets_without_changing_them(): void
    {
        $outside = $this->manager();
        $owner = $this->manager();
        $team = $owner->currentTeam;
        $person = $this->teammate($owner, 'client');
        $fields = ['team_id' => $team->id, 'user_id' => $person->id];
        $tickets = Ticket::factory()->open()->count(6)->create($fields);
        $latest = $tickets->last();
        Ticket::factory()->closed()->create($fields);
        Ticket::factory()->create($fields + ['status' => 'in_progress']);
        Ticket::factory()->create($fields + ['status' => 'waiting_client']);
        Ticket::factory()->open()->create(['team_id' => $outside->current_team_id, 'user_id' => $outside->id]);
        $url = '/api/growhit-game/operations/inbox?gameTeam='.$team->id.'&gameUser='.$owner->id;

        $this->getJson($url)->assertOk()->assertJsonCount(5, 'tickets')
            ->assertJsonPath('tickets.0.id', $latest->id)->assertJsonPath('tickets.4.id', $tickets[1]->id)
            ->assertJsonPath('tickets.0.from', $person->name)->assertJsonPath('tickets.0.preview', $latest->subject)
            ->assertJsonMissingPath('tickets.0.description')->assertJsonMissingPath('tickets.0.unread');
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        Contact::factory()->create($fields + ['name' => 'Ana', 'surname' => 'Gil']);
        $this->getJson($url)->assertOk()->assertJsonPath('tickets.0.contactName', 'Ana Gil')
            ->assertJsonMissingPath('tickets.0.email')->assertJsonMissingPath('tickets.0.user_id');
        $this->assertSame('open', $latest->refresh()->status);
        $latest->update(['status' => 'in_progress']);
        $this->getJson($url)->assertOk()->assertJsonPath('tickets.0.id', $tickets[4]->id);

        Auth::forgetGuards();
        $this->withToken($owner->createToken('Revision Alpha Portal')->plainTextToken);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'tickets');
    }

    public function test_incoming_previews_only_show_visible_inbound_messages_without_marking_read(): void
    {
        $owner = $this->manager();
        $team = $owner->currentTeam;
        $peer = $this->teammate($owner);
        $query = '?gameTeam='.$team->id.'&gameUser='.$owner->id;
        $url = '/api/growhit-game/operations/inbox';
        $this->getJson($url.$query)->assertOk()->assertExactJson(['emails' => null, 'whatsapp' => null, 'tickets' => []]);
        $team->setSetting(WhatsAppDriver::SETTING_KEY, WhatsAppDriver::TWILIO);
        $team->setSetting('whatsapp_from', '34999000111');
        $box = Mailbox::factory()->create(['team_id' => $team->id]);
        $private = Mailbox::factory()->create(['team_id' => $team->id, 'user_id' => $peer->id]);
        $mail = Email::factory()->unread()->create(['mailbox_id' => $box->id, 'team_id' => $team->id, 'subject' => 'Brief', 'from_address' => 'Sales <SALES@example.org>']);
        Email::factory()->create(['mailbox_id' => $private->id, 'team_id' => $team->id, 'subject' => 'Hidden']);
        $fields = ['channel' => 'whatsapp', 'direction' => 'inbound', 'from' => '34600111222',
            'to' => '34999000111', 'status' => 'received', 'body' => 'Hello', 'message_sid' => 'inbound'];
        $message = Conversation::query()->create($fields);
        Conversation::query()->create(['to' => '34999000222', 'message_sid' => 'other'] + $fields);
        Conversation::query()->create(['direction' => 'outbound', 'message_sid' => 'outbound'] + $fields);
        $this->getJson($url.$query)->assertOk()->assertJsonCount(1, 'emails')->assertJsonCount(1, 'whatsapp')
            ->assertJsonPath('emails.0.preview', 'Brief')->assertJsonPath('whatsapp.0.preview', 'Hello')
            ->assertJsonMissingPath('emails.0.body')->assertJsonPath('whatsapp.0.unread', true);
        $this->seed([ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        $contact = ['phone' => '600111222', 'email' => 'sales@example.org'];
        Contact::factory()->create($contact + ['team_id' => User::factory()->withPersonalTeam()->create()->ownedTeams()->firstOrFail()->id]);
        $this->getJson($url.$query)->assertOk()->assertJsonMissingPath('emails.0.contactName')->assertJsonMissingPath('whatsapp.0.contactName');
        Contact::factory()->create($contact + ['team_id' => $team->id, 'name' => 'Ana', 'surname' => 'Gil']);
        $this->getJson($url.$query)->assertOk()
            ->assertJsonPath('emails.0.contactName', 'Ana Gil')->assertJsonPath('emails.0.from', 'Sales <SALES@example.org>')
            ->assertJsonPath('whatsapp.0.contactName', 'Ana Gil')->assertJsonPath('whatsapp.0.from', '+34600111222');
        $this->getJson('/api/growhit-game/operations/emails'.$query)->assertOk()->assertJsonCount(1, 'data');
        $this->assertFalse($mail->refresh()->seen);
        $this->assertSame('received', $message->refresh()->status);
        $this->getJson($url.'?gameTeam=9999&gameUser='.$owner->id)->assertConflict();
    }

    public function test_chat_rejects_unavailable_players_invalid_messages_and_stale_sessions(): void
    {
        $url = '/api/growhit-game/chat';
        $this->getJson($url)->assertUnauthorized();
        $outside = $this->manager();
        $owner = $this->manager();
        $employee = $this->teammate($owner, 'employee');
        $peer = $this->teammate($owner);
        $identity = ['teamId' => $owner->current_team_id, 'userId' => $owner->id];
        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonFragment(['id' => $peer->id, 'canChat' => true])
            ->assertJsonFragment(['id' => $employee->id, 'canChat' => true]);
        $this->getJson($url.'?'.http_build_query($identity))->assertOk()->assertJsonCount(2, 'contacts')
            ->assertJsonFragment(['id' => $peer->id])->assertJsonMissingPath('contacts.0.email');
        foreach ([$outside, $owner, $this->teammate($owner, 'client')] as $invalid)
        {
            $this->postJson($url, $identity + ['peerId' => $invalid->id, 'text' => 'Hello'])->assertForbidden();
        }
        $body = $identity + ['peerId' => $peer->id];
        $this->postJson($url, $body + ['text' => '  '])->assertUnprocessable();
        $this->postJson($url, $body + ['text' => str_repeat('a', 1001)])->assertUnprocessable();
        $this->postJson($url, ['userId' => $peer->id, 'text' => 'Hello'] + $body)->assertConflict();
        $this->postJson($url, ['teamId' => $outside->current_team_id, 'text' => 'Hello'] + $body)->assertConflict();
        $this->patchJson($url, $body)->assertUnprocessable();
        $this->assertSame(0, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_GROWHIT_CHAT)->count());
    }

    public function test_catalog_and_tasks_include_unused_departments_and_standalone_work_only_for_the_active_team(): void
    {
        $this->seed(TaskStatusSeeder::class);
        $other = $this->manager();
        $user = $this->manager();
        $department = EnterpriseDepartment::query()->create(['name' => 'Without processes', 'color' => '#456abc']);
        $status = TaskStatus::query()->where('name', 'TO_DO')->firstOrFail();
        $done = TaskStatus::query()->where('name', 'DONE')->firstOrFail();
        $board = TaskBoard::query()->create(['name' => 'General', 'team_id' => $user->current_team_id, 'is_default' => false, 'order' => 0]);
        $fields = [
            'title' => 'Standalone', 'status_id' => $status->id, 'order' => 1,
            'start_date' => today(), 'due_date' => today()->addDay(),
        ];
        $mine = ['team_id' => $user->current_team_id, 'responsible_id' => $user->id];
        $task = Task::query()->create($mine + $fields);
        Task::query()->create(['board_id' => $board->id] + $mine + $fields);
        $outside = Task::query()->create(['team_id' => $other->current_team_id, 'responsible_id' => $other->id] + $fields);

        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('departments.0.id', $department->id)->assertJsonCount(0, 'processes')
            ->assertJsonPath('permissions.roles', true)->assertJsonPath('permissions.departments', true)
            ->assertJsonPath('role', 'owner')->assertJsonCount(4, 'statuses')
            ->assertJsonCount(2, 'tasks')->assertJsonPath('tasks.0.standalone', true)
            ->assertJsonPath('tasks.1.standalone', true)->assertJsonPath('tasks.0.canChangeStatus', true);

        $url = '/api/growhit-game/tasks/'.$task->id.'/status';
        $body = ['userId' => $user->id, 'teamId' => $user->current_team_id, 'previousStatusId' => $status->id, 'statusId' => $done->id];
        $this->patchJson('/api/growhit-game/tasks/'.$outside->id.'/status', $body)->assertNotFound();
        $this->patchJson($url, ['statusId' => 9999] + $body)->assertUnprocessable();
        $this->patchJson($url, ['userId' => $other->id] + $body)->assertConflict();
        $this->patchJson($url, ['teamId' => $other->current_team_id] + $body)->assertConflict();
        $this->assertSame($status->id, $task->refresh()->status_id);
        $this->patchJson($url, $body)->assertOk()->assertJsonPath('status', 'DONE');
        $this->patchJson($url, $body)->assertConflict();
        $this->assertSame($done->id, $task->refresh()->status_id);
        $this->assertSame($status->id, $outside->refresh()->status_id);
        $this->putJson('/api/tasks/'.$task->id.'/status', ['status_id' => $status->id])->assertOk();
        $this->assertSame($status->id, $task->refresh()->status_id);
    }

    public function test_real_work_is_linked_by_board_and_finance_excludes_bank_details(): void
    {
        $this->seed([EnterpriseTypeSeeder::class, EnterpriseStatusSeeder::class, ProjectStatusSeeder::class, TaskStatusSeeder::class]);
        $user = $this->manager();
        $peer = $this->teammate($user, 'collaborator');
        $team = ['team_id' => $user->current_team_id];
        $client = Enterprise::query()->create($team + ['name' => 'Studio', 'type_id' => 1, 'status_id' => 1]);
        $board = TaskBoard::query()->create($team + ['name' => 'Launch', 'is_default' => false, 'order' => 0]);
        $project = Project::query()->create($team + [
            'name' => 'Web', 'board_id' => $board->id, 'enterprise_id' => $client->id,
            'responsible_id' => $user->id, 'status_id' => 1,
        ]);
        Task::query()->create($team + [
            'title' => 'Review', 'board_id' => $board->id, 'order' => 1,
            'responsible_id' => $user->id, 'status_id' => TaskStatus::query()->where('name', 'DONE')->firstOrFail()->id,
            'start_date' => today(), 'due_date' => today()->addDay(), 'estimated_hours' => 3.5,
        ]);
        TeamSnapshot::query()->create($team + [
            'type' => TeamSnapshot::TYPE_FINANCE_DASHBOARD, 'key' => 'year:'.now()->year,
            'captured_at' => now(), 'payload' => [
                'cash_position' => ['liquid_assets' => 950, 'reporting_currency' => 'EUR', 'accounts' => ['private']],
                'flow_projection' => ['avg_monthly_income' => 500, 'avg_monthly_expense' => 400],
            ],
        ]);

        $this->getJson('/api/growhit-game')->assertOk()
            ->assertJsonPath('clients.0.id', $client->id)->assertJsonPath('projects.0.enterprise_id', $client->id)
            ->assertJsonPath('tasks.0.board_id', $board->id)->assertJsonPath('tasks.0.hours', 3.5)
            ->assertJsonPath('tasks.0.standalone', false)
            ->assertJsonPath('tasks.0.status', 'DONE')->assertJsonPath('finance.cash', 950)
            ->assertJsonMissingPath('finance.accounts')->assertJsonMissingPath('clients.0.email');
        $this->getJson('/api/growhit-game/operations/projects?gameUser='.$user->id.'&gameTeam='.$user->current_team_id)
            ->assertOk()->assertJsonPath('data.data.0.hours', 3.5)
            ->assertJsonPath('data.data.0.client.name', 'Studio')->assertJsonMissingPath('data.data.0.data')
            ->assertJsonPath('data.data.0.created_at', $project->created_at?->toIso8601String());

        $url = '/api/growhit-game/assignments';
        $scope = ['teamId' => $user->current_team_id, 'userId' => $user->id, 'confirmed' => true];
        $create = $scope + ['action' => 'task', 'projectId' => $project->id, 'responsibleId' => $peer->id,
            'title' => 'Publish', 'hours' => 2, 'due' => today()->addDay()->toDateString()];
        $this->postJson($url, $create)->assertForbidden();
        $project->participants()->attach($peer->id);
        $id = $this->postJson($url, $create)->assertOk()->assertJsonPath('tasks.1.board_id', $board->id)
            ->assertJsonPath('tasks.1.responsible_id', $peer->id)->json('tasks.1.id');
        $reassign = $scope + ['action' => 'reassign', 'recordId' => $id, 'previousId' => $peer->id, 'responsibleId' => $user->id];
        $this->postJson($url, $reassign)->assertOk()->assertJsonPath('tasks.1.responsible_id', $user->id);
        $this->postJson($url, $reassign)->assertConflict();
    }
}
