<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\Billing\GrowhitAiCreditCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use Stripe\Service\Checkout\SessionService;
use Tests\TestCase;

class GrowhitCreditApiTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/growhit-game/credits';

    private const WEBHOOK = '/stripe/webhook';

    private const FRONTEND = 'https://play.growhit.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.stripe.secret' => 'sk_test_example',
            'cashier.webhook.secret' => 'whsec_example',
            'services.stripe.growhit_credits.monthly_free' => 0,
            'frontend_apps.brands.growhit.urls' => [self::FRONTEND],
        ]);
        $sessions = Mockery::mock(SessionService::class);
        $this->app->bind(SessionService::class, fn () => $sessions);
    }

    private function player(string $role): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->firstOrFail();
        $player = $owner;
        if ($role !== 'owner')
        {
            $player = User::factory()->create();
            $team->users()->attach($player->id, ['role' => $role]);
        }
        $player->forceFill(['current_team_id' => $team->id])->save();
        $this->withToken($player->createToken('credits')->plainTextToken);

        return ['teamId' => $team->id, 'userId' => $player->id];
    }

    public function test_members_read_but_cannot_purchase_or_switch_identity(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->postJson(self::PATH)->assertUnauthorized();
        $ids = $this->player('employee');
        $summary = ['teamId' => $ids['teamId'], 'mode' => 'prepaid', 'balance' => 30, 'bonus' => 10, 'paid' => 20];
        $this->mock(AiWallet::class)->shouldReceive('summary')->once()->with($ids['teamId'])->andReturn($summary);
        $this->getJson(self::PATH.'?'.http_build_query($ids))->assertExactJson($summary + [
            'canPurchase' => false, 'packs' => [
                ['credits' => 2000, 'usd' => 25],
                ['credits' => 4200, 'usd' => 50],
                ['credits' => 9000, 'usd' => 100],
                ['credits' => 24000, 'usd' => 250],
            ],
        ]);
        foreach (array_keys($ids) as $key)
        {
            $this->getJson(self::PATH.'?'.http_build_query([$key => 99999] + $ids))->assertConflict();
        }
        $this->postJson(self::PATH, $ids + ['credits' => 500, 'frontend_url' => self::FRONTEND])->assertForbidden();
    }

    public function test_owner_can_only_checkout_allowed_packs_for_current_team(): void
    {
        $ids = $this->player('owner');
        $this->postJson(self::PATH, $ids)->assertUnprocessable();
        $this->postJson(self::PATH, $ids + ['credits' => 1999, 'frontend_url' => self::FRONTEND])->assertUnprocessable();
        $this->postJson(self::PATH, $ids + ['credits' => 2000])->assertUnprocessable();
        $this->postJson(self::PATH, $ids + ['credits' => 2500, 'frontend_url' => self::FRONTEND])->assertUnprocessable();
        $this->postJson(self::PATH, $ids + ['credits' => 2000, 'frontend_url' => 'https://evil.example'])->assertUnprocessable();
        $this->postJson(self::PATH, ['teamId' => 99999, 'credits' => 2000, 'frontend_url' => self::FRONTEND] + $ids)->assertConflict();
        $this->assertCheckout($ids);
    }

    public function test_team_admin_can_purchase(): void
    {
        $this->assertCheckout($this->player('admin'));
    }

    public function test_larger_pack_charges_the_additional_credit_price(): void
    {
        $ids = $this->player('owner');
        $url = 'https://checkout.stripe.com/example';
        app(SessionService::class)->shouldReceive('create')->once()->with(Mockery::on(function (array $params): bool
        {
            $this->assertSame(5000, $params['line_items'][0]['price_data']['unit_amount']);
            $this->assertSame('4200', $params['metadata']['credits']);

            return true;
        }))->andReturn((object) ['url' => $url]);
        $this->postJson(self::PATH, $ids + ['credits' => 4200, 'frontend_url' => self::FRONTEND])
            ->assertExactJson(['url' => $url]);
    }

    private function assertCheckout(array $ids): void
    {
        $url = 'https://checkout.stripe.com/example';
        app(SessionService::class)->shouldReceive('create')->once()->with(Mockery::on(function (array $params) use ($ids): bool
        {
            $this->assertSame('payment', $params['mode']);
            $this->assertSame('hosted', $params['ui_mode']);
            $this->assertSame(self::FRONTEND.'?credits=success', $params['success_url']);
            $this->assertSame(self::FRONTEND.'?credits=cancelled', $params['cancel_url']);
            $this->assertSame('usd', $params['line_items'][0]['price_data']['currency']);
            $this->assertSame(2500, $params['line_items'][0]['price_data']['unit_amount']);
            $this->assertSame(1, $params['line_items'][0]['quantity']);
            $this->assertEquals([
                'purpose' => GrowhitAiCreditCheckout::PURPOSE, 'credits' => '2000',
                'team_id' => (string) $ids['teamId'], 'user_id' => (string) $ids['userId'],
            ], $params['metadata']);

            return true;
        }))->andReturn((object) ['url' => $url]);
        $this->postJson(self::PATH, $ids + ['credits' => 2000, 'frontend_url' => self::FRONTEND.'/'])
            ->assertExactJson(['url' => $url]);
    }

    public function test_signed_payments_use_session_id_for_wallet_idempotency(): void
    {
        $ids = $this->player('owner');
        $session = ['metadata' => ['team_id' => (string) $ids['teamId'], 'user_id' => (string) $ids['userId']]];
        $this->event($session)->assertOk();
        $this->event($session, 'checkout.session.async_payment_succeeded')->assertOk();
        $this->getJson(self::PATH.'?'.http_build_query($ids))->assertOk()
            ->assertJsonPath('balance', 2000)->assertJsonPath('paid', 2000)->assertJsonPath('bonus', 0);
        $this->assertDatabaseCount('token_wallet_entries', 1);
    }

    public function test_invalid_or_unrelated_events_never_purchase(): void
    {
        $this->mock(AiWallet::class)->shouldNotReceive('purchase');
        $this->event(secret: 'wrong')->assertForbidden();
        $this->event([], 'checkout.session.expired')->assertOk();
        foreach ([
            ['payment_status' => 'unpaid'], ['mode' => 'subscription'], ['currency' => 'eur'],
            ['metadata' => ['purpose' => 'other']], ['livemode' => true],
        ] as $changes)
        {
            $this->event($changes)->assertOk();
        }
        $this->event(['amount_total' => 5000])->assertBadRequest();
        $this->event(['metadata' => ['team_id' => '12abc']])->assertBadRequest();
        $this->event(['amount_total' => 2500, 'metadata' => ['credits' => '2500']])->assertBadRequest();
        config(['services.stripe.secret' => 'sk_live_example']);
        $this->event()->assertOk();
    }

    private function event(array $changes = [], string $type = 'checkout.session.completed', string $secret = 'whsec_example'): TestResponse
    {
        $session = array_replace_recursive([
            'object' => 'checkout.session', 'id' => 'cs_test_example', 'livemode' => false,
            'payment_status' => 'paid', 'mode' => 'payment', 'currency' => 'usd', 'amount_total' => 2500,
            'metadata' => [
                'purpose' => GrowhitAiCreditCheckout::PURPOSE,
                'team_id' => '12',
                'user_id' => '23',
                'credits' => '2000',
            ],
        ], $changes);
        $event = ['object' => 'event', 'type' => $type, 'livemode' => false, 'data' => ['object' => $session]];
        $payload = json_encode($event);
        $time = time();
        $signature = hash_hmac('sha256', $time.'.'.$payload, $secret);

        return $this->call(
            'POST',
            self::WEBHOOK,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_Stripe-Signature' => "t={$time},v1={$signature}",
            ],
            $payload,
        );
    }
}
