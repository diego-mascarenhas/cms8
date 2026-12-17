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
        $this->assertStringContainsString('growhit-logo-white-hd.png', $mail->viewData['logoUrl']);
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
        $this->assertStringContainsString('Growhit Game · Tu empresa, jugable', $html);
        $this->assertStringNotContainsString('Arcade · Oficina · Equipo', $html);
        $this->assertStringNotContainsString('Si el botón no abre', $html);
        $this->assertStringNotContainsString('logo-idoneo-email.png', $html);
        $this->assertStringContainsString('logo-revision-alpha-red-white-email.png', $html);
        $this->assertStringContainsString('© '.date('Y').' Growhit Game', $html);
        $this->assertStringContainsString($link, $html);
    }
}
