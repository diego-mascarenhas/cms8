<?php

namespace Tests\Unit;

use App\Support\NotificationMessageText;
use Tests\TestCase;

class NotificationMessageTextTest extends TestCase
{
    public function test_plain_text_is_returned_unchanged(): void
    {
        $this->assertSame(
            "Line one\nLine two",
            NotificationMessageText::plain("Line one\nLine two"),
        );
    }

    public function test_invoice_json_is_rendered_as_labeled_text(): void
    {
        $message = json_encode([
            'id' => '55598',
            'empresa' => 'Diaz Williams',
            'id_contacto' => '42760',
            'username' => 'diaz.williams',
            'hash' => '4287a7b24bb3c663',
            'tipo' => 'A',
            'total_neto' => '120911.67',
            'saldo' => '120911.67',
            'simbolo' => '$',
            'fecha' => '1733022000',
            'vencimiento' => '1733799600',
            'comprobante' => 'A 00 00007113',
            'link' => 'http://vysaa.revisionalpha.com/example',
        ], JSON_UNESCAPED_UNICODE);

        $plain = NotificationMessageText::plain($message);

        $this->assertStringContainsString('Empresa: Diaz Williams', $plain);
        $this->assertStringContainsString('Usuario: diaz.williams', $plain);
        $this->assertStringContainsString('Total neto: 120911.67', $plain);
        $this->assertStringContainsString('Comprobante: A 00 00007113', $plain);
        $this->assertStringContainsString('Fecha: 01/12/2024', $plain);
        $this->assertStringContainsString('Vencimiento: 10/12/2024', $plain);
        $this->assertStringContainsString('Enlace: http://vysaa.revisionalpha.com/example', $plain);
        $this->assertStringNotContainsString('{', $plain);
        $this->assertStringNotContainsString('4287a7b24bb3c663', $plain);
        $this->assertStringNotContainsString('hash', strtolower($plain));
    }

    public function test_invalid_json_is_left_as_text(): void
    {
        $this->assertSame('{not-json', NotificationMessageText::plain('{not-json'));
    }

    public function test_html_tags_are_stripped_from_plain_text(): void
    {
        $this->assertSame('Hello', NotificationMessageText::plain('<b>Hello</b>'));
    }
}
