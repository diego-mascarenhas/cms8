<?php

namespace Tests\Feature;

use App\Helpers\TokenHelper;
use App\Mail\PasswordResetMail;
use App\Models\Automation;
use App\Models\Team;
use App\Models\User;
use App\Services\TeamSiteAssistantPromptService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApiAuthRegisterAndPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_creates_user_team_and_token(): void
    {
        Bus::fake();

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Ana Pérez',
            'email' => 'ana@example.com',
            'password' => 'secret12',
        ]);

        $response->assertOk()
            ->assertJsonPath('email', 'ana@example.com')
            ->assertJsonPath('user.email', 'ana@example.com')
            ->assertJsonPath('current_team.is_owner', true)
            ->assertJsonPath('current_team.apps.assistant.active', true)
            ->assertJsonPath('current_team.apps.assistant.status', 'paid')
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email'], 'current_team' => ['id', 'name', 'apps']]);

        $user = User::query()->where('email', 'ana@example.com')->first();
        $this->assertNotNull($user);
        $this->assertNotNull($user->current_team_id);
        $this->assertTrue($user->hasRole('admin'));
        $this->assertTrue($user->can('create', \App\Models\Contact::class));
        $this->assertTrue(Hash::check('secret12', $user->password));
        $this->assertSame('', trim((string) ($user->currentTeam?->referred_by ?? '')));
    }

    public function test_register_with_ref_marks_the_new_team_as_affiliate(): void
    {
        Bus::fake();
        Team::factory()->create(['stripe_id' => 'cus_referrer_inbox']);

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Luis Gómez',
            'email' => 'luis.afiliado@example.com',
            'password' => 'secret12',
            'ref' => 'cus_referrer_inbox',
        ]);

        $response->assertOk();
        $user = User::query()->where('email', 'luis.afiliado@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('cus_referrer_inbox', $user->currentTeam?->referred_by);
    }

    public function test_register_rejects_a_generated_name_and_an_invalid_email(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'PpkRIqEwHZHKvLfEgMUKzOk',
            'email' => 'bot@example.com',
            'password' => 'secret12',
        ])->assertStatus(400)
            ->assertJsonFragment(['Escribí un nombre real.']);

        $this->postJson('/api/auth/register', [
            'name' => 'Ana Pérez',
            'email' => 'no-es-un-email',
            'password' => 'secret12',
        ])->assertStatus(400)
            ->assertJsonFragment(['El correo electrónico no es válido']);

        $this->assertNull(User::query()->where('email', 'bot@example.com')->first());
    }

    public function test_purge_command_removes_only_empty_token_accounts(): void
    {
        $spam = User::factory()->withPersonalTeam()->create([
            'name' => 'PpkRIqEwHZHKvLfEgMUKzOk',
            'email' => 'spam-token@example.com',
        ]);
        $real = User::factory()->withPersonalTeam()->create([
            'name' => 'Ana Pérez',
            'email' => 'ana.real@example.com',
        ]);

        $this->artisan('users:purge-spam-registrations', ['--force' => true])
            ->assertSuccessful();

        $this->assertNull(User::query()->find($spam->id));
        $this->assertNull(Team::query()->where('user_id', $spam->id)->first());
        $this->assertNotNull(User::query()->find($real->id));
    }

    public function test_register_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/register', [
            'name' => 'Ana Pérez',
            'email' => 'ana@example.com',
            'password' => 'secret12',
        ])->assertStatus(400)
            ->assertJsonFragment(['El email ya está registrado. Por favor, use otro']);
    }

    public function test_forgot_password_sends_reset_link_to_assistant_url(): void
    {
        Notification::fake();
        config(['services.assistant.url' => 'https://idoneo-assistant.test']);

        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'frontend_url' => 'https://idoneo-assistant.test',
        ])->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user)
        {
            $mail = $notification->toMail($user);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);
            $url = $mail->resetUrl;

            return str_contains($url, 'https://idoneo-assistant.test/reset-password?')
                && str_contains($url, 'email='.urlencode($user->email))
                && str_contains($url, 'token=');
        });
    }

    public function test_forgot_password_sends_reset_link_to_mailer_url(): void
    {
        Notification::fake();
        config([
            'services.assistant.url' => 'https://idoneo-assistant.test',
            'services.mailer.url' => 'https://idoneo-mailer.test',
        ]);

        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'frontend_url' => 'https://idoneo-mailer.test',
        ])->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user)
        {
            $mail = $notification->toMail($user);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);
            $url = $mail->resetUrl;

            return str_contains($url, 'https://idoneo-mailer.test/reset-password?')
                && str_contains($url, 'email='.urlencode($user->email))
                && str_contains($url, 'token=');
        });
    }

    public function test_forgot_password_ignores_unknown_frontend_url(): void
    {
        Notification::fake();
        config([
            'services.assistant.url' => 'https://idoneo-assistant.test',
            'app.url' => 'https://humano.test',
        ]);

        $user = User::factory()->create();

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'frontend_url' => 'https://evil.example',
        ])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user)
        {
            $mail = $notification->toMail($user);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);
            $url = $mail->resetUrl;

            return str_starts_with($url, 'https://idoneo-assistant.test/reset-password?')
                && ! str_contains($url, 'evil.example');
        });
    }

    public function test_forgot_password_does_not_reveal_missing_email(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/forgot-password', [
            'email' => 'missing@example.com',
        ])->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertNothingSent();
    }

    public function test_reset_password_updates_password_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
        ])->assertOk();

        $accessToken = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user, &$accessToken)
        {
            $response = $this->postJson('/api/auth/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'New-password-1',
                'password_confirmation' => 'New-password-1',
            ]);

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('email', $user->email)
                ->assertJsonStructure(['token', 'user' => ['id', 'email'], 'current_team']);

            $accessToken = $response->json('token');

            return true;
        });

        $this->assertTrue(Hash::check('New-password-1', $user->fresh()->password));
        $this->assertIsString($accessToken);
        $this->withHeader('Authorization', 'Bearer '.$accessToken)
            ->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('email', $user->email);
    }

    public function test_login_rejects_wrong_password(): void
    {
        User::factory()->create([
            'email' => 'ana@example.com',
            'password' => Hash::make('secret12'),
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'ana@example.com',
            'password' => 'otra-clave',
        ])->assertStatus(401)
            ->assertJsonPath('message', 'Los datos de acceso son incorrectos');
    }

    public function test_login_binds_first_team_when_current_team_is_missing(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->firstOrFail();
        $owner->forceFill(['current_team_id' => $team->id])->save();

        $collaborator = User::factory()->create([
            'email' => 'colab@example.com',
            'password' => Hash::make('secret12'),
            'current_team_id' => null,
        ]);
        $team->users()->attach($collaborator, ['role' => 'collaborator']);

        $this->postJson('/api/auth/login', [
            'email' => 'colab@example.com',
            'password' => 'secret12',
        ])->assertOk()
            ->assertJsonPath('current_team.id', $team->id);

        $this->assertSame($team->id, $collaborator->fresh()->current_team_id);
    }

    public function test_login_returns_embed_api_base_when_web_assistant_exists(): void
    {
        $user = User::factory()->withPersonalTeam()->create([
            'email' => 'ana@example.com',
            'password' => Hash::make('secret12'),
        ]);
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'slug' => TeamSiteAssistantPromptService::EMBED_SLUG,
            'is_active' => true,
            'channels' => Automation::normalizeChannels(['api' => true]),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'ana@example.com',
            'password' => 'secret12',
        ]);

        $response->assertOk()
            ->assertJsonPath('email', 'ana@example.com')
            ->assertJsonPath('user.email', 'ana@example.com')
            ->assertJsonPath('current_team.id', $team->id)
            ->assertJsonPath('current_team.slug', \Illuminate\Support\Str::slug($team->name))
            ->assertJsonStructure(['token']);

        $this->assertStringEndsWith(
            '/api/embed/automation/'.$automation->public_token,
            (string) $response->json('current_team.embed_api_base'),
        );
    }

    public function test_reset_password_rejects_invalid_token(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/auth/reset-password', [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'New-password-1',
            'password_confirmation' => 'New-password-1',
        ])->assertStatus(422);
    }

    public function test_forgot_password_sends_reset_link_to_revisionalpha_url(): void
    {
        Notification::fake();
        config([
            'services.assistant.url' => 'https://idoneo-assistant.test',
            'services.revisionalpha.url' => 'https://revisionalpha.test',
        ]);

        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'frontend_url' => 'https://revisionalpha.test',
        ])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user)
        {
            $mail = $notification->toMail($user);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);
            $url = $mail->resetUrl;

            return str_contains($url, 'https://revisionalpha.test/reset-password?')
                && str_contains($url, 'email='.urlencode($user->email))
                && str_contains($url, 'token=');
        });
    }

    public function test_login_with_signed_token_returns_access_token(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        $signed = TokenHelper::generateSignedToken($user, 'account_owner_autologin', 1);

        $this->postJson('/api/auth/login-token', [
            'token' => $signed,
        ])->assertOk()
            ->assertJsonPath('email', 'ana@example.com')
            ->assertJsonStructure(['token', 'user' => ['id', 'email']]);
    }

    public function test_login_with_signed_token_rejects_invalid_token(): void
    {
        $this->postJson('/api/auth/login-token', [
            'token' => 'not-a-signed-token',
        ])->assertStatus(401)
            ->assertJsonPath('message', 'Token inválido o expirado');
    }

    public function test_login_with_team_id_attaches_foreign_admin_as_client(): void
    {
        $this->skipWithoutTeams();
        $this->ensureSpatieRole('admin');

        $customer = User::factory()->withPersonalTeam()->create([
            'email' => 'cliente@example.com',
            'password' => Hash::make('secret12'),
        ]);
        $customer->assignRole('admin');
        $personalTeam = $customer->ownedTeams()->first();

        $providerOwner = User::factory()->withPersonalTeam()->create();
        $providerTeam = $providerOwner->ownedTeams()->first();

        $response = $this->postJson('/api/auth/login', [
            'email' => 'cliente@example.com',
            'password' => 'secret12',
            'team_id' => $providerTeam->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('user.role', 'Client')
            ->assertJsonPath('user.membership_role', 'client')
            ->assertJsonPath('current_team.id', $providerTeam->id)
            ->assertJsonPath('current_team.can_manage', false)
            ->assertJsonPath('current_team.is_owner', false);

        $customer->refresh();
        $this->assertSame($providerTeam->id, $customer->current_team_id);
        $this->assertTrue($customer->hasTeamRole($providerTeam, 'client'));
        $this->assertTrue($customer->hasGlobalRole('admin'));
        $this->assertTrue($customer->ownsTeam($personalTeam));
        $this->assertFalse($customer->canManageTeam($providerTeam));
    }

    public function test_login_with_team_id_keeps_provider_staff_and_owner(): void
    {
        $this->skipWithoutTeams();
        $this->ensureSpatieRole('admin');

        $owner = User::factory()->withPersonalTeam()->create([
            'email' => 'owner@example.com',
            'password' => Hash::make('secret12'),
        ]);
        $owner->assignRole('admin');
        $providerTeam = $owner->ownedTeams()->first();

        $this->postJson('/api/auth/login', [
            'email' => 'owner@example.com',
            'password' => 'secret12',
            'team_id' => $providerTeam->id,
        ])->assertOk()
            ->assertJsonPath('user.membership_role', 'owner')
            ->assertJsonPath('current_team.id', $providerTeam->id)
            ->assertJsonPath('current_team.can_manage', true)
            ->assertJsonPath('current_team.is_owner', true);

        $staff = User::factory()->withPersonalTeam()->create([
            'email' => 'staff@example.com',
            'password' => Hash::make('secret12'),
        ]);
        $staff->assignRole('admin');
        $providerTeam->users()->attach($staff, ['role' => 'admin']);

        $this->postJson('/api/auth/login', [
            'email' => 'staff@example.com',
            'password' => 'secret12',
            'team_id' => $providerTeam->id,
        ])->assertOk()
            ->assertJsonPath('user.role', 'Admin')
            ->assertJsonPath('user.membership_role', 'admin')
            ->assertJsonPath('current_team.id', $providerTeam->id)
            ->assertJsonPath('current_team.can_manage', true);

        $this->assertTrue($staff->fresh()->hasTeamRole($providerTeam, 'admin'));
    }

    public function test_login_with_signed_token_activates_provider_team_as_client(): void
    {
        $this->skipWithoutTeams();
        $this->ensureSpatieRole('admin');

        $customer = User::factory()->withPersonalTeam()->create(['email' => 'token-cliente@example.com']);
        $customer->assignRole('admin');
        $providerTeam = User::factory()->withPersonalTeam()->create()->ownedTeams()->first();
        $signed = TokenHelper::generateSignedToken($customer, 'account_owner_autologin', 1);

        $this->postJson('/api/auth/login-token', [
            'token' => $signed,
            'team_id' => $providerTeam->id,
        ])->assertOk()
            ->assertJsonPath('user.role', 'Client')
            ->assertJsonPath('user.membership_role', 'client')
            ->assertJsonPath('current_team.id', $providerTeam->id)
            ->assertJsonPath('current_team.can_manage', false);
    }

    public function test_portal_session_returns_an_access_token_for_the_site_login(): void
    {
        config(['services.revisionalpha.portal_secret' => 'portal-secret']);

        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/portal-session', [
            'email' => $user->email,
            'secret' => 'portal-secret',
        ])->assertOk()
            ->assertJsonPath('email', 'ana@example.com')
            ->assertJsonStructure(['token', 'user' => ['id', 'email']]);
    }

    public function test_portal_session_keeps_the_personal_team_and_forces_the_client_role(): void
    {
        $this->skipWithoutTeams();
        $this->ensureSpatieRole('admin');

        $customer = User::factory()->withPersonalTeam()->create([
            'email' => 'portal-cliente@example.com',
        ]);
        $customer->assignRole('admin');
        $personalTeam = $customer->ownedTeams()->first();
        $customer->forceFill(['current_team_id' => $personalTeam->id])->save();

        $providerOwner = User::factory()->withPersonalTeam()->create();
        $providerTeam = $providerOwner->ownedTeams()->first();
        config(['organization.revision_alpha_team_id' => $providerTeam->id]);
        config(['services.revisionalpha.portal_secret' => 'portal-secret']);

        $this->postJson('/api/auth/portal-session', [
            'email' => $customer->email,
            'secret' => 'portal-secret',
            'team_id' => $providerTeam->id,
            'provision' => true,
        ])->assertOk()
            ->assertJsonPath('user.provider_team.id', $providerTeam->id)
            ->assertJsonPath('user.provider_team.role', 'client')
            ->assertJsonPath('current_team.id', $personalTeam->id);

        $customer->refresh();
        $this->assertSame($personalTeam->id, $customer->current_team_id);
        $this->assertTrue($customer->hasTeamRole($providerTeam, 'client'));
        $this->assertTrue($customer->ownsTeam($personalTeam));
        $this->assertTrue($customer->hasRole('admin'));
    }

    public function test_portal_session_does_not_demote_provider_staff(): void
    {
        $this->skipWithoutTeams();

        $owner = User::factory()->withPersonalTeam()->create();
        $providerTeam = $owner->ownedTeams()->first();
        $staff = User::factory()->withPersonalTeam()->create([
            'email' => 'portal-staff@example.com',
        ]);
        $personalTeam = $staff->ownedTeams()->first();
        $staff->forceFill(['current_team_id' => $personalTeam->id])->save();
        $providerTeam->users()->attach($staff, ['role' => 'admin']);
        config([
            'organization.revision_alpha_team_id' => $providerTeam->id,
            'services.revisionalpha.portal_secret' => 'portal-secret',
        ]);

        $this->postJson('/api/auth/portal-session', [
            'email' => $staff->email,
            'secret' => 'portal-secret',
            'team_id' => $providerTeam->id,
        ])->assertOk()
            ->assertJsonPath('user.provider_team.role', 'admin')
            ->assertJsonPath('current_team.id', $personalTeam->id);

        $this->assertTrue($staff->fresh()->hasTeamRole($providerTeam, 'admin'));
        $this->assertSame($personalTeam->id, $staff->fresh()->current_team_id);
    }

    public function test_portal_session_rejects_a_missing_secret(): void
    {
        config(['services.revisionalpha.portal_secret' => 'portal-secret']);

        User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/portal-session', [
            'email' => 'ana@example.com',
        ])->assertStatus(401)
            ->assertJsonPath('message', 'No autorizado');
    }

    private function skipWithoutTeams(): void
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }
    }

    private function ensureSpatieRole(string $name): void
    {
        Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
}
