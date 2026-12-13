<?php

namespace Tests\Feature\Api;

use App\Models\Enterprise;
use App\Models\ReviewItem;
use App\Models\ServiceSync;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReviewApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private Enterprise $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([EnterpriseTypeSeeder::class, EnterpriseStatusSeeder::class]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->team = $this->owner->ownedTeams()->firstOrFail();
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();
        $this->owner->assignRole('admin');
        $this->client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $this->team->id, 'name' => 'Example', 'code' => 'cus_review_api',
            'type_id' => 1, 'status_id' => 1,
        ]);
    }

    private function member(string $role = 'admin'): User
    {
        $user = User::factory()->create();
        $this->team->users()->attach($user, ['role' => $role]);
        $user->forceFill(['current_team_id' => $this->team->id])->save();
        $user->assignRole('admin');

        return $user;
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('axis-reviews-test')->plainTextToken);
    }

    public function test_personal_subscription_pin_has_the_exact_axis_contract_and_zero_amount(): void
    {
        $this->freezeSecond();
        $subscription = ServiceSync::query()->create([
            'team_id' => $this->team->id, 'stripe_id' => 'sub_review_api', 'customer_id' => $this->client->code,
            'status' => 'active', 'plan_name' => 'Hosting Example', 'price_currency' => 'ars', 'amount_total' => 0,
        ]);
        $pin = '/api/reviews/pin/subscription/'.$subscription->id;
        $target = [
            'type' => 'subscription', 'id' => $subscription->id, 'label' => 'Suscripción',
            'title' => 'Hosting Example', 'amount' => '0,00 ARS',
            'url' => route('client.show', ['id' => $this->client->id, 'review_subscription' => $subscription->id]).'#clientSubscriptionsBlock',
        ];
        $owner = ['id' => $this->owner->id, 'name' => $this->owner->name];
        $this->authenticate($this->owner);
        $this->getJson($pin)->assertOk()->assertExactJson(['data' => [
            'target' => $target, 'item' => null, 'assignees' => [$owner],
        ]]);

        $reminder = now()->addDay()->toISOString();
        $created = $this->postJson($pin, ['priority' => 'urgent', 'note' => 'Precio', 'remind_at' => $reminder])->assertCreated();
        $id = $created->json('data.id');
        $created->assertExactJson(['data' => ['id' => $id, 'created' => true]]);
        $this->postJson($pin)->assertOk()->assertExactJson(['data' => ['id' => $id, 'created' => false]]);
        $this->getJson('/api/reviews/inbox')->assertOk()->assertExactJson(['data' => [
            'user_id' => $this->owner->id, 'team_id' => $this->team->id, 'open' => 1, 'alerts' => 0,
            'pins' => ['subscription:'.$subscription->id => $id],
            'types' => [
                'client' => 'Cliente', 'contact' => 'Contacto', 'project' => 'Proyecto', 'service' => 'Servicio',
                'subscription' => 'Suscripción', 'hosting' => 'Hosting', 'invoice' => 'Factura',
                'product' => 'Producto', 'order' => 'Pedido',
            ],
        ]]);
        $review = [
            'id' => $id, 'target' => $target, 'creator' => $owner, 'responsible' => $owner,
            'note' => 'Precio', 'shared' => false, 'status' => 'pending', 'priority' => 'urgent',
            'remind_at' => $reminder, 'created_at' => now()->toISOString(), 'updated_at' => now()->toISOString(),
            'resolved_at' => null, 'editable' => true, 'owner' => true, 'has_alert' => false, 'comments_count' => 0,
        ];
        $this->getJson('/api/reviews?view=open')->assertOk()->assertExactJson(['data' => [$review]]);
        $review['comments'] = [];
        foreach ([$pin, '/api/reviews/'.$id] as $url)
        {
            $this->getJson($url)->assertOk()->assertExactJson(['data' => [
                'target' => $target, 'item' => $review, 'assignees' => [$owner],
            ]]);
        }
        $this->authenticate($this->member());
        $this->getJson('/api/reviews/'.$id)->assertNotFound();
        $this->getJson('/api/reviews')->assertExactJson(['data' => []]);
        $this->getJson($pin)->assertOk()->assertJsonPath('data.item', null);
    }

    public function test_shared_review_permissions_alerts_comments_and_resolved_history(): void
    {
        $this->freezeSecond();
        $assignee = $this->member();
        $viewer = $this->member();
        $pin = '/api/reviews/pin/client/'.$this->client->id;
        $this->authenticate($this->owner);
        $id = $this->postJson($pin, [
            'shared' => true, 'responsible_id' => $assignee->id, 'note' => 'Saldo',
        ])->assertCreated()->json('data.id');
        $url = '/api/reviews/'.$id;
        $this->authenticate($viewer);
        $this->getJson($url)->assertOk()->assertJsonPath('data.item.editable', false)
            ->assertJsonPath('data.item.owner', false)->assertJsonPath('data.assignees', []);
        $this->patchJson($url, ['status' => 'resolved'])->assertForbidden();

        $this->authenticate($assignee);
        $inbox = $this->getJson('/api/reviews/inbox')->assertOk()
            ->assertJsonPath('data.open', 1)->assertJsonPath('data.alerts', 1);
        $this->assertIsObject($inbox->getData()->data->pins);
        $this->getJson('/api/reviews?view=alerts')->assertJsonPath('data.0.has_alert', true);
        $this->patchJson($url.'/read')->assertNoContent();
        $this->getJson('/api/reviews?view=alerts')->assertExactJson(['data' => []]);
        $this->patchJson($url, ['note' => 'Ignored', 'status' => 'in_progress', 'comment' => 'En análisis'])
            ->assertOk()->assertExactJson(['data' => ['id' => $id, 'resolved' => false]]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.item.editable', true)
            ->assertJsonPath('data.item.owner', false)->assertJsonPath('data.assignees', [])
            ->assertJsonPath('data.item.note', 'Saldo')->assertJsonPath('data.item.status', 'in_progress')
            ->assertJsonPath('data.item.comments_count', 1)
            ->assertJsonPath('data.item.comments.0.author', $assignee->name)
            ->assertJsonPath('data.item.comments.0.body', 'En análisis')
            ->assertJsonPath('data.item.comments.0.created_at', now()->toISOString())
            ->assertJsonStructure(['data' => ['item' => ['comments' => [['id']]]]]);
        $this->patchJson($url, ['status' => 'resolved'])->assertOk()->assertExactJson(['data' => ['id' => $id, 'resolved' => true]]);

        $this->authenticate($this->owner);
        $this->getJson('/api/reviews')->assertExactJson(['data' => []]);
        $this->getJson('/api/reviews?view=history')->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.comments_count', 1)->assertJsonPath('data.0.resolved_at', now()->toISOString());
        $this->getJson($url)->assertOk()->assertJsonPath('data.item.has_alert', true)
            ->assertJsonPath('data.item.editable', false)->assertJsonPath('data.item.owner', false)
            ->assertJsonPath('data.assignees', []);
        $this->patchJson($url, ['comment' => 'Closed'])->assertForbidden();
        $this->getJson($pin)->assertOk()->assertJsonPath('data.item', null);
    }

    public function test_only_current_team_staff_with_source_access_can_use_reviews(): void
    {
        $this->getJson('/api/reviews/inbox')->assertUnauthorized();
        $this->authenticate($this->member('client'));
        $this->getJson('/api/reviews/inbox')->assertForbidden();
        $this->postJson('/api/reviews/pin/client/'.$this->client->id)->assertForbidden();

        $other = ReviewItem::factory()->create(['shared' => true]);
        $this->authenticate($this->owner);
        $this->getJson('/api/reviews/'.$other->id)->assertNotFound();
        $this->postJson('/api/reviews/pin/subscription/'.$other->reviewable_id, ['team_id' => $other->team_id])->assertNotFound();
        $this->getJson('/api/reviews?team_id='.$other->team_id)->assertExactJson(['data' => []]);

        $member = $this->member('collaborator');
        $member->syncRoles([Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web'])]);
        $item = ReviewItem::factory()->create([
            'team_id' => $this->team->id, 'shared' => true, 'responsible_id' => $member->id, 'alert_at' => now(),
        ]);
        $this->authenticate($member);
        $this->getJson('/api/reviews/inbox')->assertOk()->assertJsonPath('data.open', 0)->assertJsonPath('data.alerts', 0)
            ->assertJsonPath('data.types.client', 'Cliente')->assertJsonMissingPath('data.types.subscription')
            ->assertJsonMissingPath('data.types.invoice')->assertJsonMissingPath('data.types.hosting');
        $this->getJson('/api/reviews/pin/subscription/'.$item->reviewable_id)->assertForbidden();
        $this->getJson('/api/reviews/'.$item->id)->assertNotFound();
        $this->patchJson('/api/reviews/'.$item->id.'/read')->assertNotFound();
    }

    public function test_pin_validation_matches_web_and_rejects_ineligible_assignees(): void
    {
        $clientMember = $this->member('client');
        $pin = '/api/reviews/pin/client/'.$this->client->id;
        $this->authenticate($this->owner);
        $this->getJson('/api/reviews/pin/user/1')->assertNotFound();
        $this->getJson($pin)->assertOk()->assertJsonCount(1, 'data.assignees');
        $this->postJson($pin, ['shared' => true, 'responsible_id' => $clientMember->id])
            ->assertJsonValidationErrors('responsible_id');
        $this->postJson($pin, ['status' => 'resolved', 'remind_at' => now()->subDay()->toISOString(), 'priority' => 'bad'])
            ->assertJsonValidationErrors(['status', 'remind_at', 'priority']);
        $this->assertDatabaseCount('review_items', 0);
    }
}
