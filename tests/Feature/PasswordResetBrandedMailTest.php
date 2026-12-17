<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use App\Models\User;
use App\Support\FrontendAppBrand;
use App\Support\PasswordResetFrontendUrl;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetBrandedMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_mail_uses_wapify_brand_when_requested(): void
    {
        Notification::fake();
        config([
            'services.assistant.url' => 'https://idoneo-assistant.test',
            'frontend_apps.default' => 'assistant',
        ]);

        $user = User::factory()->create(['email' => 'tester@revisionalpha.com']);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'frontend_url' => 'https://idoneo-assistant.test',
            'brand' => 'wapify',
        ])->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user)
        {
            $mail = $notification->toMail($user);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);

            /** @var PasswordResetMail $mail */
            $this->assertSame('wapify', $mail->brand['key']);
            $this->assertSame('Wapify', $mail->brand['name']);
            $this->assertStringContainsString('wapifyme-logo-color.png', $mail->brand['logo_url']);
            $this->assertStringContainsString('https://idoneo-assistant.test/reset-password?', $mail->resetUrl);

            $html = $mail->render();
            $this->assertStringContainsString('Wapify', $html);
            $this->assertStringContainsString('wapifyme-logo-color.png', $html);
            $this->assertStringNotContainsString('>Idoneo<', $html);
            $this->assertStringNotContainsString('© '.date('Y').' Idoneo', $html);

            return true;
        });
    }

    public function test_forgot_password_mail_defaults_to_assistant_brand(): void
    {
        Notification::fake();
        config(['services.assistant.url' => 'https://idoneo-assistant.test']);

        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'frontend_url' => 'https://idoneo-assistant.test',
            'brand' => 'assistant',
        ])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user)
        {
            $mail = $notification->toMail($user);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);

            /** @var PasswordResetMail $mail */
            $this->assertSame('assistant', $mail->brand['key']);
            $this->assertSame('IDONEO Assistant', $mail->brand['name']);

            $html = $mail->render();
            $this->assertStringContainsString('IDONEO Assistant', $html);

            return true;
        });
    }

    public function test_forgot_password_mail_uses_simplemailer_brand_when_requested(): void
    {
        Notification::fake();
        config([
            'services.mailer.url' => 'https://idoneo-mailer.test',
            'frontend_apps.brands.simplemailer.urls' => ['https://simplemailer.online'],
        ]);

        $user = User::factory()->create(['email' => 'mail@example.com']);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'frontend_url' => 'https://idoneo-mailer.test',
            'brand' => 'simplemailer',
        ])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user)
        {
            $mail = $notification->toMail($user);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);

            /** @var PasswordResetMail $mail */
            $this->assertSame('simplemailer', $mail->brand['key']);
            $this->assertSame('SimpleMailer', $mail->brand['name']);
            $this->assertStringContainsString('simplemailer-logo-color.png', $mail->brand['logo_url']);
            $this->assertStringContainsString('https://idoneo-mailer.test/reset-password?', $mail->resetUrl);

            $html = $mail->render();
            $this->assertStringContainsString('SimpleMailer', $html);
            $this->assertStringContainsString('simplemailer-logo-color.png', $html);

            return true;
        });
    }

    public function test_forgot_password_rejects_unknown_brand(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'brand' => 'not-a-real-app',
        ])->assertStatus(422);
    }

    public function test_frontend_app_brand_resolves_revisionalpha_from_url(): void
    {
        config([
            'frontend_apps.brands.revisionalpha.urls' => ['https://revisionalpha.test'],
        ]);

        $request = Request::create('/api/auth/forgot-password', 'POST', [
            'frontend_url' => 'https://revisionalpha.test',
        ]);

        $brand = FrontendAppBrand::resolve($request);

        $this->assertSame('revisionalpha', $brand['key']);
        $this->assertSame('Revision Alpha', $brand['name']);
        $this->assertStringContainsString('logo-revision-alpha.png', $brand['logo_url']);
    }

    public function test_password_reset_url_keeps_allowed_frontend_when_brand_differs(): void
    {
        config([
            'services.assistant.url' => 'https://idoneo-assistant.test',
            'frontend_apps.brands.wapify.urls' => ['https://wapify.me'],
        ]);

        $user = User::factory()->create(['email' => 'pat@example.com']);
        $request = Request::create('/api/auth/forgot-password', 'POST', [
            'frontend_url' => 'https://idoneo-assistant.test',
            'brand' => 'wapify',
        ]);

        $url = PasswordResetFrontendUrl::urlFor($user, 'token-value', $request);

        $this->assertStringStartsWith('https://idoneo-assistant.test/reset-password?', $url);
        $this->assertStringContainsString('email='.urlencode($user->email), $url);
    }

    public function test_forgot_password_mail_uses_growhit_brand_when_requested(): void
    {
        Notification::fake();
        config([
            'services.assistant.url' => 'https://idoneo-assistant.test',
            'frontend_apps.brands.growhit.urls' => [
                'https://growhit.net',
                'https://admin.growhit.net',
            ],
        ]);

        $user = User::factory()->create(['email' => 'grow@example.com']);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
            'frontend_url' => 'https://growhit.net',
            'brand' => 'growhit',
        ])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user)
        {
            $mail = $notification->toMail($user);
            $this->assertInstanceOf(PasswordResetMail::class, $mail);

            /** @var PasswordResetMail $mail */
            $this->assertSame('growhit', $mail->brand['key']);
            $this->assertSame('Growhit', $mail->brand['name']);
            $this->assertStringContainsString('growhit-logo-color.png', $mail->brand['logo_url']);
            $this->assertStringContainsString('https://growhit.net/reset-password?', $mail->resetUrl);

            $html = $mail->render();
            $this->assertStringContainsString('growhit-logo-white-hd.png', $html);
            $this->assertStringContainsString('alt="Growhit Game"', $html);
            $this->assertStringContainsString('Elegir contraseña', $html);
            $this->assertStringNotContainsString('growhit-logo-color.png', $html);
            $this->assertStringNotContainsString('logo-light.svg', $html);

            return true;
        });
    }

    public function test_frontend_app_brand_detects_growhit_host(): void
    {
        $request = Request::create('https://admin.growhit.net/forgot-password', 'POST', [
            'email' => 'grow@example.com',
        ]);
        $request->headers->set('HOST', 'admin.growhit.net');

        $brand = FrontendAppBrand::resolve($request);

        $this->assertSame('growhit', $brand['key']);
        $this->assertSame('Growhit', $brand['name']);
    }
}
