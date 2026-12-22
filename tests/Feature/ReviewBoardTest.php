<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\Order;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\ReviewItem;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\Team;
use App\Models\User;
use App\Services\Stripe\CustomerPaymentMethodReader;
use App\Services\Stripe\SubscriptionScheduleReader;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReviewBoardTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private Enterprise $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(CustomerPaymentMethodReader::class)->shouldReceive('forCustomer')->andReturnNull();
        $this->mock(SubscriptionScheduleReader::class)->shouldReceive('upcomingForCustomer')->andReturn(collect());
        $this->seed([EnterpriseTypeSeeder::class, EnterpriseStatusSeeder::class]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->owner->assignRole('admin');
        $this->team = $this->owner->ownedTeams()->firstOrFail();
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();
        $this->client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $this->team->id, 'name' => 'Example', 'code' => 'cus_review',
            'type_id' => 1, 'status_id' => 1,
        ]);
    }

    private function member(string $role = 'admin'): User
    {
        $member = User::factory()->create();
        $member->assignRole('admin');
        $this->team->users()->attach($member, ['role' => $role]);
        $member->forceFill(['current_team_id' => $this->team->id])->save();

        return $member->fresh();
    }

    public function test_empty_board_keeps_tabs_in_one_row_and_the_icon_above_each_heading(): void
    {
        $this->actingAs($this->owner);
        foreach ([
            [[], 'pin', 'No hay revisiones abiertas'],
            [['view' => 'alerts'], 'bell', 'No tenés avisos pendientes'],
            [['view' => 'history'], 'history', 'Todavía no hay revisiones resueltas'],
        ] as [$parameters, $icon, $heading])
        {
            $url = route('reviews.index', $parameters);
            $page = $this->get($url)->assertOk()
                ->assertSeeInOrder([
                    'aria-label="Vistas de revisiones"',
                    'nav nav-tabs flex-nowrap mx-0',
                    'Abiertas', 'Avisos', 'Resueltas',
                    'card-body d-flex flex-column align-items-center',
                    'ti ti-'.$icon.' ti-lg',
                    $heading,
                ], false);
            $this->assertMatchesRegularExpression('/href="'.preg_quote($url, '/').'"\s+aria-current="page"/', $page->getContent());
        }
    }

    public function test_zero_value_subscription_has_a_personal_pin_and_link_to_the_exact_row(): void
    {
        $sync = ServiceSync::query()->create([
            'team_id' => $this->team->id, 'stripe_id' => 'sub_review', 'customer_id' => $this->client->code,
            'status' => 'active', 'plan_name' => 'Hosting Example', 'price_currency' => 'ARS', 'amount_total' => 0,
        ]);
        $pin = route('reviews.create', ['subscription', $sync->id]);
        $this->actingAs($this->owner)->get(route('client.show', $this->client->id))
            ->assertOk()->assertSee($pin, false)->assertSee('id="review-editor"', false)
            ->assertSee('Revisiones');
        $this->get($pin)->assertOk()->assertSee('0,00 ARS');
        $id = $this->postJson($pin, ['note' => 'Verificar tarifa', 'priority' => 'urgent'])
            ->assertCreated()->assertJsonPath('open', 1)->json('id');
        $this->postJson($pin)->assertOk()->assertJsonPath('created', false)->assertJsonPath('id', $id);
        $this->assertDatabaseCount('review_items', 1);
        $this->get(route('reviews.index'))->assertOk()->assertSee('Verificar tarifa')
            ->assertSee('review_subscription='.$sync->id.'#clientSubscriptionsBlock', false);
        $this->get($pin)->assertOk()->assertSee('Verificar tarifa');
        $this->actingAs($this->member())->get(route('reviews.index'))->assertOk()->assertDontSee('Verificar tarifa');
        $this->getJson(route('reviews.show', $id))->assertNotFound();
        $this->assertEquals(0, $sync->fresh()->amount_total);
    }

    public function test_review_controls_use_spanish_dates_and_modal_selectors(): void
    {
        $pin = route('reviews.create', ['client', $this->client->id]);
        $this->actingAs($this->owner)->get($pin)->assertOk()
            ->assertSee('placeholder="dd/mm/aaaa hh:mm"', false)
            ->assertSee('Quitar recordatorio')
            ->assertDontSee('type="datetime-local"', false);

        $id = $this->postJson($pin, ['remind_at' => '2040-05-20T16:30:00.000Z'])->assertCreated()->json('id');
        $this->get(route('reviews.show', $id))->assertOk()
            ->assertSee('id="review-status"', false)
            ->assertSee('data-time="'.ReviewItem::findOrFail($id)->remind_at->toIso8601String().'"', false);

        foreach ([route('client.show', $this->client->id), route('reviews.index')] as $url)
        {
            $this->get($url)->assertOk()->assertSeeInOrder([
                'flatpickr.css', 'select2.js', 'flatpickr.js', 'id="review-editor"',
                'firstDayOfWeek: 1', 'Miércoles', 'Diciembre',
                "find('select').select2(", 'dropdownParent: $(root)',
                'time_24hr: true', "dateFormat: 'd/m/Y H:i'",
                'selectedDates[0].toISOString()',
            ], false);
        }
        $this->get(route('reviews.index'))->assertOk()
            ->assertSee('placeholder="dd/mm/aaaa"', false)
            ->assertSee("altFormat: 'd/m/Y'", false)
            ->assertSee('Quitar filtro de fecha');
    }

    public function test_assignment_reminder_and_resolution_are_independent_of_reading_an_alert(): void
    {
        $assignee = $this->member();
        $this->freezeTime();
        $pin = route('reviews.store', ['client', $this->client->id]);
        $id = $this->actingAs($this->owner)->postJson($pin, [
            'note' => 'Verificar saldo', 'shared' => true, 'responsible_id' => $assignee->id,
            'remind_at' => now()->addHour()->toISOString(),
        ])->assertCreated()->assertJsonPath('open', 0)->json('id');
        $alerts = route('reviews.index', ['view' => 'alerts']);
        $this->actingAs($assignee)->get($alerts)->assertOk()->assertSee('Verificar saldo')->assertSee('Revisiones · 1 aviso');
        $this->patchJson(route('reviews.read', $id))->assertNoContent();
        $this->get($alerts)->assertOk()->assertDontSee('Verificar saldo');
        $this->assertDatabaseHas('review_items', ['id' => $id, 'status' => 'pending']);
        $this->travel(61)->minutes();
        $this->get($alerts)->assertOk()->assertSee('Verificar saldo');
        $this->postJson(route('notification.mark-all-as-read'))->assertOk()->assertJsonPath('marked_count', 1);
        $this->get($alerts)->assertOk()->assertDontSee('Verificar saldo');
        $this->patchJson(route('reviews.update', $id), ['status' => 'in_progress', 'comment' => 'En análisis', 'note' => 'Cambio'])
            ->assertOk()->assertJsonPath('open', 1);
        $this->get(route('reviews.show', $id))->assertOk()->assertSee('En análisis')->assertSee('Verificar saldo');
        $this->patchJson(route('reviews.update', $id), ['status' => 'resolved'])->assertOk()->assertJsonPath('open', 0);
        $this->actingAs($this->owner)->get($alerts)->assertOk()->assertSee('Verificar saldo');
        $this->get(route('reviews.index'))->assertOk()->assertDontSee('Verificar saldo');
        $this->get(route('reviews.index', ['view' => 'history']))->assertOk()->assertSee('Verificar saldo');
        $this->postJson($pin)->assertCreated();
        $this->assertDatabaseCount('review_items', 2);
    }

    public function test_rejects_unknown_targets_invalid_reminders_and_ineligible_assignees(): void
    {
        $clientMember = $this->member('client');
        $staff = $this->member();
        $outsider = User::factory()->create();
        $pin = route('reviews.store', ['client', $this->client->id]);
        $this->getJson(route('reviews.index'))->assertUnauthorized();
        $this->actingAs($clientMember)->postJson($pin)->assertForbidden();
        $this->actingAs($this->owner)->postJson(route('reviews.store', ['user', $outsider->id]))->assertNotFound();
        $this->postJson($pin, ['shared' => true, 'responsible_id' => $outsider->id])->assertJsonValidationErrors('responsible_id');
        $this->postJson($pin, ['shared' => true, 'responsible_id' => $clientMember->id])->assertJsonValidationErrors('responsible_id');
        $this->postJson($pin, ['responsible_id' => $staff->id])->assertJsonValidationErrors('shared');
        $this->postJson($pin, ['remind_at' => now()->subHour()->toISOString(), 'priority' => 'invalid'])
            ->assertJsonValidationErrors(['remind_at', 'priority']);
        $this->assertDatabaseCount('review_items', 0);
    }

    public function test_shared_items_recheck_source_and_team_and_only_participants_edit(): void
    {
        $otherTeam = Team::factory()->create();
        $other = ReviewItem::factory()->create(['team_id' => $otherTeam->id, 'shared' => true]);
        $otherDomain = Domain::factory()->create(['server_id' => Server::factory()->create(['team_id' => $otherTeam->id])->id]);
        $this->actingAs($this->owner);
        $this->getJson(route('reviews.show', $other))->assertNotFound();
        $this->postJson(route('reviews.store', ['subscription', $other->reviewable_id]))->assertNotFound();
        $this->postJson(route('reviews.store', ['hosting', $otherDomain->id]))->assertNotFound();
        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $this->client->id, 'description' => 'Example hosting', 'status' => 4, 'operation' => 'sell',
        ]);
        $id = $this->postJson(route('reviews.store', ['service', $service->id]), ['shared' => true])->assertCreated()->json('id');
        $this->actingAs($this->member())->get(route('reviews.show', $id))->assertOk()->assertSee('Example hosting');
        $this->patchJson(route('reviews.update', $id), ['status' => 'resolved'])->assertForbidden();
        $service->delete();
        $this->getJson(route('reviews.show', $id))->assertNotFound();
        $this->get(route('reviews.index'))->assertOk()->assertDontSee('Example hosting');
    }

    public function test_personal_reminder_can_be_rescheduled_or_removed_without_creating_duplicates(): void
    {
        $this->freezeTime();
        $id = $this->actingAs($this->owner)->postJson(route('reviews.store', ['client', $this->client->id]))
            ->assertCreated()->json('id');
        $item = ReviewItem::findOrFail($id);
        $this->assertNull($item->alert_at);
        $this->patchJson(route('reviews.update', $id), ['remind_at' => now()->addHour()->toISOString()])->assertOk();
        $this->assertTrue($item->refresh()->alert_at->equalTo(now()->addHour()->startOfSecond()));
        $this->travel(61)->minutes();
        $this->assertTrue($item->hasAlertFor($this->owner));
        $this->patchJson(route('reviews.update', $id), ['remind_at' => now()->addDay()->toISOString()])->assertOk();
        $this->assertFalse($item->refresh()->hasAlertFor($this->owner));
        $this->assertTrue($item->alert_at->equalTo(now()->addDay()->startOfSecond()));
        $this->patchJson(route('reviews.update', $id), ['remind_at' => null])->assertOk();
        $this->assertNull($item->refresh()->alert_at);
    }

    public function test_contact_and_project_pins_link_to_their_own_records_and_share_one_editor(): void
    {
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class, ProjectStatusSeeder::class]);
        $contact = Contact::factory()->create(['team_id' => $this->team->id, 'language' => 'es']);
        $contact->enterprises()->attach($this->client->id);
        $project = Project::withoutGlobalScopes()->create([
            'team_id' => $this->team->id, 'enterprise_id' => $this->client->id,
            'name' => 'Proyecto de prueba', 'responsible_id' => $this->owner->id, 'status_id' => 1,
        ]);
        $pastProject = Project::withoutGlobalScopes()->create([
            'team_id' => $this->team->id, 'enterprise_id' => $this->client->id,
            'name' => 'Proyecto pasado', 'responsible_id' => $this->owner->id,
            'status_id' => ProjectStatus::STATUS_NOT_APPROVED,
        ]);
        $contactPin = route('reviews.create', ['contact', $contact->id]);
        $projectPin = route('reviews.create', ['project', $project->id]);
        $pastProjectPin = route('reviews.create', ['project', $pastProject->id]);
        $page = $this->actingAs($this->owner)->get(route('client.show', $this->client->id))
            ->assertOk()->assertSee($contactPin, false)->assertSee($projectPin, false);
        $page->assertSeeInOrder([
            'btn btn-icon btn-text-secondary shadow-none',
            route('reviews.create', ['client', $this->client->id]),
            'btn btn-label-secondary shadow-none',
            'Fusionar',
            route('client.edit', $this->client->id),
            'btn btn-primary shadow-none',
        ], false);
        $this->assertSame(1, substr_count($page->getContent(), 'id="review-editor"'));
        $this->assertMatchesRegularExpression(
            '/class="btn btn-sm btn-icon btn-text-secondary shadow-none"\s+data-review-open="'.preg_quote($contactPin, '/').'"/',
            $page->getContent(),
        );
        $this->assertMatchesRegularExpression(
            '/class="btn btn-sm btn-icon btn-text-secondary shadow-none"\s+data-review-open="'.preg_quote($projectPin, '/').'"/',
            $page->getContent(),
        );
        $page->assertSeeInOrder([
            'Proyecto de prueba',
            $projectPin,
            'Proyecto pasado',
            $pastProjectPin,
        ], false);
        $this->postJson($contactPin)->assertCreated();
        $contactPage = $this->get(route('contact.show', $contact->id))->assertOk();
        $this->assertMatchesRegularExpression(
            '/class="btn btn-icon btn-label-primary shadow-none"\s+data-review-open="'.preg_quote($contactPin, '/').'"/',
            $contactPage->getContent(),
        );
        $this->postJson($projectPin)->assertCreated()->assertJsonPath('open', 2);
        $this->get(route('reviews.index'))->assertOk()
            ->assertSee(route('contact.show', $contact->id), false)
            ->assertSee(route('project.show', $project->id), false);
    }

    public function test_order_pin_links_to_the_order_without_changing_its_notes(): void
    {
        $order = Order::factory()->create([
            'team_id' => $this->team->id,
            'order_number' => 'WA-123456',
            'contact_id' => null,
            'currency_id' => null,
            'total_amount' => 100,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'notes' => 'Entrega por la tarde',
        ]);
        $pin = route('reviews.create', ['order', $order->id]);
        $list = route('order.index', ['draw' => 1, 'start' => 0, 'length' => 10]);
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $action = $this->actingAs($this->owner)->getJson($list, $headers)->assertOk()->json('data.0.action');
        $this->assertStringContainsString('btn btn-sm btn-icon btn-text-secondary', $action);
        $this->assertStringContainsString('data-review-open="'.$pin.'"', $action);
        $this->assertStringContainsString('aria-pressed="false"', $action);

        $note = 'Confirmar transferencia';
        $id = $this->postJson($pin, ['note' => $note])->assertCreated()->json('id');
        $action = $this->getJson($list, $headers)->assertOk()->json('data.0.action');
        $this->assertStringContainsString('aria-pressed="true"', $action);
        $this->assertStringNotContainsString($note, $action);
        $this->get(route('order.index'))->assertOk()
            ->assertSeeInOrder(['flatpickr.css', 'flatpickr.js', 'id="review-editor"'], false);
        $this->get(route('order.show', $order))->assertOk()
            ->assertSeeInOrder(['btn btn-icon btn-label-primary shadow-none', $pin, 'aria-pressed="true"', 'flatpickr.js', 'id="review-editor"'], false)
            ->assertDontSee($note);
        $this->get($pin)->assertOk()->assertSee($order->order_number)->assertSee($note);
        $this->get(route('reviews.index'))->assertOk()->assertSee('value="order">Pedido', false)
            ->assertSee(route('order.show', $order), false)->assertSee($order->order_number)->assertSee($note);

        $this->patchJson(route('reviews.update', $id), ['status' => 'resolved'])->assertOk();
        $action = $this->getJson($list, $headers)->assertOk()->json('data.0.action');
        $this->assertStringContainsString('aria-pressed="false"', $action);
        $this->assertSame('Entrega por la tarde', $order->refresh()->notes);
    }

    public function test_axis_can_read_every_review_alert_without_resolving_the_review(): void
    {
        $member = $this->member();
        $id = $this->actingAs($this->owner)->postJson(route('reviews.store', ['client', $this->client->id]), [
            'shared' => true, 'responsible_id' => $member->id,
        ])->assertCreated()->json('id');

        $this->actingAs($member)->postJson('/api/notifications/mark-all-read')->assertOk();
        $this->assertTrue(ReviewItem::findOrFail($id)->hasAlertFor($member));
        $this->postJson('/api/notifications/mark-all-read?include_reviews=1')
            ->assertOk()->assertJsonPath('marked_count', 1);
        $this->assertDatabaseHas('review_items', ['id' => $id, 'status' => 'pending', 'alert_at' => null]);
    }

    public function test_billing_alerts_disappear_when_a_member_loses_billing_access(): void
    {
        $member = $this->member('collaborator');
        $item = ReviewItem::factory()->create([
            'team_id' => $this->team->id, 'shared' => true, 'responsible_id' => $member->id,
            'alert_at' => now(), 'note' => 'Verificar importe',
        ]);
        $this->actingAs($member)->get(route('reviews.index'))->assertOk()->assertSee('Verificar importe');
        $member->syncRoles([Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web'])]);
        $this->actingAs($member->fresh())->get(route('reviews.index'))->assertOk()
            ->assertDontSee('Verificar importe')->assertDontSee('Revisiones · 1 aviso');
        $this->postJson(route('notification.mark-all-as-read'))->assertOk()->assertJsonPath('marked_count', 0);
        $this->assertNotNull($item->refresh()->alert_at);
    }
}
