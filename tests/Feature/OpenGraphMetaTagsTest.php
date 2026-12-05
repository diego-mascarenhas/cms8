<?php

namespace Tests\Feature;

use Tests\TestCase;

class OpenGraphMetaTagsTest extends TestCase
{
    public function test_growhit_host_uses_the_growhit_share_card(): void
    {
        $growhit = config('variables.og_growhit');

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('property="og:title" content="'.$growhit['title'].'"', false)
            ->assertSee('property="og:description" content="'.$growhit['description'].'"', false)
            ->assertSee('property="og:site_name" content="Growhit"', false)
            ->assertSee('property="og:locale" content="es_AR"', false)
            ->assertSee('property="og:image" content="'.url('/og.png').'"', false)
            ->assertSee('property="og:image:width" content="1200"', false)
            ->assertSee('property="og:image:height" content="630"', false)
            ->assertSee('property="og:image:alt" content="'.$growhit['image_alt'].'"', false)
            ->assertSee('name="twitter:card" content="summary_large_image"', false)
            ->assertSee('name="twitter:image" content="'.url('/og.png').'"', false);
    }

    public function test_idoneo_host_login_does_not_include_share_preview_image(): void
    {
        $this->get('https://admin.idoneo.dev/login')
            ->assertOk()
            ->assertDontSee('property="og:image"', false)
            ->assertDontSee('name="twitter:image"', false)
            ->assertDontSee('/og.png', false)
            ->assertSee('name="twitter:card" content="summary"', false);
    }

    public function test_idoneo_host_help_page_keeps_the_idoneo_share_image(): void
    {
        $this->get('https://admin.idoneo.dev/help')
            ->assertOk()
            ->assertSee('/images/system-onboarding/og-idoneo.png', false)
            ->assertDontSee('/og.png', false)
            ->assertSee('property="og:image:width" content="1200"', false)
            ->assertSee('property="og:image:height" content="630"', false);
    }
}
