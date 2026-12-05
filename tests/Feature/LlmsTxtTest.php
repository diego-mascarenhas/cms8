<?php

namespace Tests\Feature;

use Tests\TestCase;

class LlmsTxtTest extends TestCase
{
    public function test_llms_txt_is_public_plain_text(): void
    {
        config(['app.url' => 'https://admin.idoneo.dev']);

        $response = $this->get('https://admin.idoneo.dev/llms.txt');

        $response->assertOk();
        $this->assertStringContainsString('text/plain', (string) $response->headers->get('content-type'));
        $response->assertSee('# IDONEO Admin', false);
        $response->assertSee('https://admin.idoneo.dev/cms', false);
    }

    public function test_login_and_cms_landing_expose_the_admin_entity(): void
    {
        config(['app.url' => 'https://admin.idoneo.dev']);

        $this->get('https://admin.idoneo.dev/login')
            ->assertOk()
            ->assertSee('application/ld+json', false)
            ->assertSee('IDONEO Admin', false);

        $this->get('https://admin.idoneo.dev/cms')
            ->assertOk()
            ->assertSee('application/ld+json', false)
            ->assertSee('https://admin.idoneo.dev', false);
    }

    public function test_growhit_host_publishes_growhit_llms_txt_and_entity(): void
    {
        $this->get('/llms.txt')
            ->assertOk()
            ->assertSee('# Growhit', false)
            ->assertSee('/growhit', false)
            ->assertSee('/llms.txt', false)
            ->assertSee('Company Brain', false)
            ->assertDontSee('# IDONEO Admin', false)
            ->assertDontSee('/demo', false);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Growhit', false)
            ->assertSee('Company Brain', false)
            ->assertSee('name="robots" content="noindex, follow"', false)
            ->assertDontSee('IDONEO Admin', false);
    }
}
