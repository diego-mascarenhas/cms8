<?php

namespace Tests\Feature;

use App\Mail\SiteAssistantChatLinkMail;
use App\Models\Automation;
use App\Models\AutomationFlowSession;
use App\Models\Contact;
use App\Models\SiteAssistantMessage;
use App\Models\Team;
use App\Models\User;
use App\Services\SiteAssistantConversationService;
use App\Services\TeamSiteAssistantPromptService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteAssistantChatLinkTest extends TestCase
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

    public function test_a_new_email_is_registered_and_the_chat_is_kept(): void
    {
        Mail::fake();
        config(['services.revisionalpha.url' => 'https://revisionalpha.test']);
        [$owner, $team, $automation] = $this->assistantTeam();
        Sanctum::actingAs($owner);

        app(SiteAssistantConversationService::class)->recordTurn(
            $automation,
            'chat-session',
            'Quiero mis facturas',
            'Te las cuento cuando abras el enlace.',
        );

        $this->postJson(route('api.assistant.chat-link'), [
            'email' => 'Ana.Nueva@example.com',
            'name' => 'Ana Nueva',
            'session_key' => 'chat-session',
            'intent' => 'facturas',
        ])->assertOk()
            ->assertJsonPath('sent', true);

        $user = User::query()->where('email', 'ana.nueva@example.com')->first();
        $this->assertNotNull($user);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasTeamRole($team, 'client'));

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('email', 'ana.nueva@example.com')
            ->first();
        $this->assertNotNull($contact);
        $this->assertSame($user->id, $contact->user_id);
        $this->assertSame($contact->id, SiteAssistantMessage::withoutGlobalScopes()
            ->where('session_key', 'chat-session')
            ->value('contact_id'));
        $this->assertSame($user->id, data_get(
            AutomationFlowSession::query()->where('external_key', 'chat-session')->first()?->meta,
            'portal_user_id',
        ));

        $url = null;
        Mail::assertSent(SiteAssistantChatLinkMail::class, function (SiteAssistantChatLinkMail $mail) use (&$url)
        {
            $url = $mail->url;

            $html = $mail->render();

            return $mail->hasTo('ana.nueva@example.com')
                && str_starts_with($mail->url, 'https://revisionalpha.test/asistente/continuar/')
                && str_contains($html, 'https://revisionalpha.com/assets/revision-alpha-new-logo-color.svg')
                && str_contains($html, 'https://revisionalpha.com/assets/revision-alpha-new-logo-blanco-y-rojo.svg')
                && ! str_contains($html, 'revision-alpha-email-footer.png')
                && ! str_contains($html, 'revisionalpha.test/assets/');
        });

        $token = basename((string) parse_url((string) $url, PHP_URL_PATH));

        $this->postJson(route('api.assistant.chat-link.consume'), [
            'token' => $token,
        ])->assertOk()
            ->assertJsonPath('email', 'ana.nueva@example.com')
            ->assertJsonPath('name', 'Ana Nueva')
            ->assertJsonPath('session_key', 'chat-session')
            ->assertJsonPath('intent', 'facturas')
            ->assertJsonPath('messages.0.role', 'user')
            ->assertJsonPath('messages.0.body', 'Quiero mis facturas');

        $this->postJson(route('api.assistant.chat-link.consume'), [
            'token' => $token,
        ])->assertStatus(422);
    }

    public function test_an_existing_account_is_not_duplicated(): void
    {
        Mail::fake();
        [$owner] = $this->assistantTeam();
        Sanctum::actingAs($owner);
        User::factory()->withPersonalTeam()->create([
            'name' => 'Diego',
            'email' => 'diego@example.com',
        ]);

        $this->postJson(route('api.assistant.chat-link'), [
            'email' => 'diego@example.com',
            'session_key' => 'known-session',
            'intent' => 'chat',
        ])->assertOk();

        $this->assertSame(1, User::query()->where('email', 'diego@example.com')->count());
        Mail::assertSent(SiteAssistantChatLinkMail::class);
    }

    public function test_the_link_uses_the_site_app_url(): void
    {
        Mail::fake();
        config(['services.revisionalpha.url' => 'https://revisionalpha.test']);
        [$owner] = $this->assistantTeam();
        Sanctum::actingAs($owner);

        $this->postJson(route('api.assistant.chat-link'), [
            'email' => 'ana@example.com',
            'session_key' => 'fresh-session',
            'app_url' => 'https://staging.revisionalpha.com',
        ])->assertOk();

        Mail::assertSent(SiteAssistantChatLinkMail::class, function (SiteAssistantChatLinkMail $mail)
        {
            return str_starts_with($mail->url, 'https://staging.revisionalpha.com/asistente/continuar/');
        });
    }

    public function test_the_access_exchange_is_kept_with_the_link(): void
    {
        Mail::fake();
        config(['services.revisionalpha.url' => 'https://revisionalpha.test']);
        [$owner] = $this->assistantTeam();
        Sanctum::actingAs($owner);

        $this->postJson(route('api.assistant.chat-link'), [
            'email' => 'ana@example.com',
            'session_key' => 'fresh-session',
            'intent' => 'facturas',
            'visitor_message' => 'Quiero mis facturas',
            'assistant_message' => 'Te envié el enlace de acceso a ana@example.com.',
        ])->assertOk();

        $url = null;
        Mail::assertSent(SiteAssistantChatLinkMail::class, function (SiteAssistantChatLinkMail $mail) use (&$url)
        {
            $url = $mail->url;

            return $mail->hasTo('ana@example.com');
        });
        $token = basename((string) parse_url((string) $url, PHP_URL_PATH));

        $this->postJson(route('api.assistant.chat-link.consume'), [
            'token' => $token,
        ])->assertOk()
            ->assertJsonPath('messages.0.role', 'user')
            ->assertJsonPath('messages.0.body', 'Quiero mis facturas')
            ->assertJsonPath('messages.1.body', 'Te envié el enlace de acceso a ana@example.com.');
    }

    public function test_the_visible_chat_is_what_the_link_reopens(): void
    {
        Mail::fake();
        config(['services.revisionalpha.url' => 'https://revisionalpha.test']);
        [$owner, , $automation] = $this->assistantTeam();
        Sanctum::actingAs($owner);
        app(SiteAssistantConversationService::class)->recordTurn(
            $automation,
            'fresh-session',
            'texto guardado en el servidor',
            'Entrá al área de clientes con tu email y contraseña.',
        );

        $this->postJson(route('api.assistant.chat-link'), [
            'email' => 'ana@example.com',
            'session_key' => 'fresh-session',
            'intent' => 'facturas',
            'messages' => [
                ['role' => 'user', 'body' => '¿Qué es el plan Flex?'],
                ['role' => 'assistant', 'body' => 'El plan Flex se paga por consumo.'],
                ['role' => 'user', 'body' => 'Quiero mis facturas'],
                ['role' => 'assistant', 'body' => 'Te envié el enlace de acceso.'],
            ],
        ])->assertOk();

        $url = null;
        Mail::assertSent(SiteAssistantChatLinkMail::class, function (SiteAssistantChatLinkMail $mail) use (&$url)
        {
            $url = $mail->url;

            return true;
        });
        $token = basename((string) parse_url((string) $url, PHP_URL_PATH));

        $this->postJson(route('api.assistant.chat-link.consume'), [
            'token' => $token,
        ])->assertOk()
            ->assertJsonPath('messages.0.body', '¿Qué es el plan Flex?')
            ->assertJsonPath('messages.1.body', 'El plan Flex se paga por consumo.')
            ->assertJsonPath('messages.3.body', 'Te envié el enlace de acceso.');
    }

    /**
     * @return array{0: User, 1: Team, 2: Automation}
     */
    private function assistantTeam(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->first();
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'slug' => TeamSiteAssistantPromptService::EMBED_SLUG,
            'is_active' => true,
            'channels' => Automation::normalizeChannels(['api' => true]),
        ]);

        return [$owner->fresh(), $team, $automation];
    }
}
