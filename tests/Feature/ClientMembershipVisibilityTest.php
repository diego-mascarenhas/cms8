<?php

namespace Tests\Feature;

use App\Helpers\MenuHelper;
use App\Models\Contact;
use App\Models\Module;
use App\Models\Notification;
use App\Models\NotificationType;
use App\Models\Team;
use App\Models\User;
use App\Models\UserDailyPerformanceInsight;
use App\View\Components\TaskNotifications;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientMembershipVisibilityTest extends TestCase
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

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);

        foreach (['services', 'projects', 'invoices', 'tasks', 'mailbox', 'chat', 'performance_insights'] as $key)
        {
            Module::query()->firstOrCreate(
                ['key' => $key],
                [
                    'name' => ucfirst($key),
                    'icon' => 'layout',
                    'description' => 'Test',
                    'is_core' => false,
                    'status' => 1,
                ],
            );
        }
    }

    public function test_workspace_admin_who_is_a_client_does_not_see_staff_menu_items(): void
    {
        [$owner, $provider, $customer] = $this->providerClientPair();

        $urls = $this->menuUrlsFor($customer, $provider);

        $this->assertContains('dashboard', $urls);
        $this->assertContains('service/list', $urls);
        $this->assertContains('project/list', $urls);
        $this->assertContains('invoice/list', $urls);
        $this->assertNotContains('kanban', $urls);
        $this->assertNotContains('activity', $urls);
        $this->assertNotContains('assistant-capability-request/list', $urls);

        $ownerUrls = $this->menuUrlsFor($owner, $provider);
        $this->assertContains('activity', $ownerUrls);
        $this->assertContains('assistant-capability-request/list', $ownerUrls);
    }

    public function test_collaborator_menu_hides_assistant_gaps(): void
    {
        $collaborator = User::factory()->withPersonalTeam()->create();
        $collaborator->assignRole('collaborator');
        $team = $collaborator->currentTeam;

        $this->assertNotContains(
            'assistant-capability-request/list',
            $this->menuUrlsFor($collaborator->fresh(['currentTeam.modules', 'roles']), $team),
        );
    }

    public function test_client_cannot_open_staff_activity_mail_or_chat(): void
    {
        [, $provider, $customer] = $this->providerClientPair();

        $this->actingAs($customer)
            ->get(route('activity.index'))
            ->assertDeniedForBrowser();

        $this->actingAs($customer)
            ->get(route('mail-list'))
            ->assertDeniedForBrowser();

        $this->actingAs($customer)
            ->get(route('chat.index'))
            ->assertDeniedForBrowser();

        $this->actingAs($customer)
            ->get(route('notification-list'))
            ->assertDeniedForBrowser();

        $this->actingAs($customer)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Assistant gaps', false)
            ->assertDontSee(route('chat.index', ['view' => 'assistant']), false)
            ->assertDontSee(route('kanban'), false);

        $this->actingAs($customer)
            ->get(route('kanban'))
            ->assertDeniedForBrowser();

        $this->actingAs($customer)
            ->get(route('task.index', ['view' => 'kanban']))
            ->assertDeniedForBrowser();
    }

    public function test_performance_insights_skip_client_membership_even_when_current_team_is_personal_workspace(): void
    {
        [, $provider, $customer] = $this->providerClientPair();
        $personal = $customer->ownedTeams()->first();
        $customer->switchTeam($personal);
        $customer = $customer->fresh();

        $this->assertTrue($customer->hasGlobalRole('admin'));
        $this->assertFalse($customer->actsAsClientOnTeam($personal));
        $this->assertTrue($customer->actsAsClientOnTeam($provider));
        $this->assertFalse(UserDailyPerformanceInsight::userEligibleForEvaluation($customer, $provider));
        $this->assertTrue(UserDailyPerformanceInsight::userEligibleForEvaluation($customer, $personal));

        config([
            'daily_performance_insight.send_email' => false,
            'daily_performance_insight.use_llm' => false,
        ]);

        $this->artisan('performance-insights:generate', [
            '--team' => $provider->id,
            '--user' => $customer->id,
        ])->assertSuccessful();

        $this->assertDatabaseMissing('user_daily_performance_insights', [
            'team_id' => $provider->id,
            'user_id' => $customer->id,
        ]);
    }

    public function test_client_navbar_hides_agency_performance_insight_notifications(): void
    {
        [$owner, $provider, $customer] = $this->providerClientPair();

        $contact = Contact::factory()->create([
            'team_id' => $provider->id,
            'user_id' => $customer->id,
            'responsible_id' => $owner->id,
            'creator_id' => $owner->id,
            'email' => $customer->email,
        ]);

        $insightType = NotificationType::query()->create([
            'name' => 'Daily Performance Insight',
            'is_active' => true,
        ]);
        $invoiceType = NotificationType::query()->create([
            'name' => 'Nueva factura',
            'is_active' => true,
        ]);

        Notification::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'type_id' => $insightType->id,
            'contact_id' => $contact->id,
            'user_id' => $owner->id,
            'subject' => 'Acción agencia',
            'message' => 'Tienes 24 mensajes de WhatsApp sin leer',
            'is_sent' => true,
            'is_read' => false,
        ]);

        $invoice = Notification::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'type_id' => $invoiceType->id,
            'contact_id' => $contact->id,
            'user_id' => $owner->id,
            'subject' => 'Aviso de Nueva Factura',
            'message' => 'Tienes una factura nueva',
            'is_sent' => true,
            'is_read' => false,
        ]);

        $this->actingAs($customer);

        $component = new TaskNotifications;
        $this->assertCount(1, $component->notifications);
        $this->assertSame($invoice->id, $component->notifications->first()->id);
        $this->assertSame(1, $component->unreadCount);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Aviso de Nueva Factura', false)
            ->assertDontSee('Acción agencia', false)
            ->assertDontSee('Tienes 24 mensajes de WhatsApp sin leer', false)
            ->assertDontSee(__('app.navbar_notifications_view_all'), false);

        $insightNotification = Notification::withoutGlobalScopes()
            ->where('contact_id', $contact->id)
            ->where('type_id', $insightType->id)
            ->first();

        $this->get(route('notification.show', $insightNotification))
            ->assertDeniedForBrowser();
    }

    /**
     * @return array{0: User, 1: Team, 2: User}
     */
    private function providerClientPair(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $provider = $owner->currentTeam;
        $owner->assignRole('admin');

        foreach (['services', 'projects', 'invoices', 'tasks', 'mailbox', 'chat', 'performance_insights'] as $key)
        {
            $provider->enableModule($key);
        }

        $customer = User::factory()->withPersonalTeam()->create();
        $customer->assignRole('admin');
        $customer->teams()->attach($provider->id, ['role' => 'client']);
        $customer->forceFill(['current_team_id' => $provider->id])->save();
        $customer->unsetRelation('currentTeam');
        $customer = $customer->fresh(['currentTeam.modules', 'roles', 'teams']);

        return [$owner->fresh(['currentTeam.modules', 'roles']), $provider->fresh('modules'), $customer];
    }

    /**
     * @return list<string>
     */
    private function menuUrlsFor(User $user, Team $team): array
    {
        $menu = MenuHelper::filterMenuForUser(MenuHelper::getMenuConfig(), $user, $team);

        return collect($menu['menu'])
            ->pluck('url')
            ->filter()
            ->values()
            ->all();
    }
}
