<?php

namespace Tests\Feature;

use Tests\TestCase;

class Select2SpanishLanguageTest extends TestCase
{
    public function test_spanish_locale_translates_the_select2_empty_state(): void
    {
        app()->setLocale('es');

        $html = view('layouts.sections.scripts')->render();

        $this->assertStringContainsString('No se encontraron resultados', $html);
        $this->assertStringContainsString('Buscando…', $html);

        app()->setLocale('en');

        $html = view('layouts.sections.scripts')->render();

        $this->assertStringNotContainsString('No se encontraron resultados', $html);
    }
}
