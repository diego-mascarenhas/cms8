<?php

namespace Tests\Feature;

use App\Notifications\GrowhitGameAccess;
use Illuminate\Notifications\AnonymousNotifiable;
use Tests\TestCase;

class GrowhitGameAccessMailTest extends TestCase
{
    public function test_access_mail_uses_growhit_game_branding_and_arcade_copy(): void
    {
        $link = 'https://play.growhit.net/?registro=abc123';
        $mail = (new GrowhitGameAccess($link))->toMail(new AnonymousNotifiable);

        $this->assertSame('¡Tocá para jugar! Tu oficina en Growhit Game te espera', $mail->subject);
        $this->assertSame('emails.growhit-game-access', $mail->view);
        $this->assertSame($link, $mail->viewData['link']);
        $this->assertSame('access', $mail->viewData['kind']);
        $this->assertStringContainsString('growhit-logo-white-hd.png', $mail->viewData['logoUrl']);
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/', $mail->viewData['logoUrl']);
        $this->assertSame('https://play.growhit.net', $mail->viewData['gameUrl']);
        $this->assertStringContainsString('pixel-office.png', $mail->viewData['sprites']['office']);

        $html = view($mail->view, $mail->viewData)->render();
        $this->assertStringContainsString('alt="Growhit Game"', $html);
        $this->assertStringContainsString('¡La oficina ya está prendida!', $html);
        $this->assertStringContainsString('¡Tocá para jugar!', $html);
        $this->assertStringContainsString('Armá tu equipo', $html);
        $this->assertStringContainsString('Liderá proyectos', $html);
        $this->assertStringContainsString('#ffda68', $html);
        $this->assertStringContainsString('#12203c', $html);
        $this->assertStringContainsString('pixel-office.png', $html);
        $this->assertStringContainsString('Tu empresa, jugable', $html);
        $this->assertStringNotContainsString('Arcade · Oficina · Equipo', $html);
        $this->assertStringNotContainsString('Si el botón no abre', $html);
        $this->assertStringNotContainsString('logo-idoneo-email.png', $html);
        $this->assertStringContainsString('logo-revision-alpha-red-white-email.png', $html);
        $this->assertStringContainsString('© '.date('Y').' Growhit Game', $html);
        $this->assertStringContainsString($link, $html);
        $this->assertStringContainsString(rtrim((string) config('app.url'), '/').'/homes/growhit/img/growhit-logo-white-hd.png', $html);
    }

    public function test_production_mail_assets_use_the_app_url_domain(): void
    {
        config(['app.url' => 'https://admin.idoneo.dev']);
        $mail = (new GrowhitGameAccess('https://play.growhit.net/?registro=abc123'))->toMail(new AnonymousNotifiable);

        $this->assertSame('https://admin.idoneo.dev/homes/growhit/img/growhit-logo-white-hd.png', $mail->viewData['logoUrl']);
        $this->assertSame('https://play.growhit.net', $mail->viewData['gameUrl']);
        $html = view($mail->view, $mail->viewData)->render();
        $this->assertStringContainsString('https://admin.idoneo.dev/homes/growhit/img/game/pixel-office.png', $html);
        $this->assertStringNotContainsString('https://staging.idoneo.dev/', $html);
        $this->assertStringNotContainsString('https://cms8.test/', $html);
    }

    public function test_referral_mail_names_the_inviter_and_mentions_credits(): void
    {
        $link = 'https://play.growhit.net/?registro=ref123';
        $mail = (new GrowhitGameAccess($link, 'referral', 'Ana Pérez'))->toMail(new AnonymousNotifiable);

        $this->assertSame('Ana Pérez te invita a jugar Growhit Game', $mail->subject);
        $html = view($mail->view, $mail->viewData)->render();
        $this->assertStringContainsString('Ana Pérez te invita a Growhit Game', $html);
        $this->assertStringContainsString('Aceptar invitación', $html);
        $this->assertStringContainsString('créditos de IA', $html);
        $this->assertStringNotContainsString('Armá tu equipo', $html);
    }

    public function test_teammate_mail_mentions_team_and_position(): void
    {
        $link = 'https://play.growhit.net/?registro=team123';
        $mail = (new GrowhitGameAccess(
            $link,
            'teammate',
            'Luis Gómez',
            'Acme Studio',
            'Diseño',
            'Creativo',
        ))->toMail(new AnonymousNotifiable);

        $this->assertSame('Te suman a Acme Studio en Growhit Game', $mail->subject);
        $html = view($mail->view, $mail->viewData)->render();
        $this->assertStringContainsString('Luis Gómez te suma a la oficina', $html);
        $this->assertStringContainsString('Acme Studio', $html);
        $this->assertStringContainsString('Diseño', $html);
        $this->assertStringContainsString('Creativo', $html);
        $this->assertStringContainsString('Unirme a la oficina', $html);
        $this->assertStringNotContainsString('créditos de IA', $html);
    }
}
