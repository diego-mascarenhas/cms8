<?php

namespace Tests\Feature\Homes;

use App\Helpers\SupportWhatsAppHelper;
use App\Support\GuidePresentation;
use App\Support\HumanoHomeAsset;
use Tests\TestCase;

class HumanoLandingTest extends TestCase
{
    public function test_guest_can_view_humano_landing_at_inicio(): void
    {
        config([
            'app.public_home_route' => 'humano',
            'app.public_home_path' => null,
        ]);

        $this->get('/inicio')
            ->assertOk()
            ->assertSee('type="image/svg+xml"', false)
            ->assertSee('La nueva forma de gestionar tu negocio.', false)
            ->assertSee('highlight-whatsapp', false)
            ->assertSee('highlight-brand', false)
            ->assertSee('ligero, rápido e intuitivo', false)
            ->assertSee('Beneficios clave', false)
            ->assertSee(__('humano_pricing.landing_plans_title'), false)
            ->assertSee(__('humano_pricing.plans.hunter.name'), false)
            ->assertSee('landingPlans', false)
            ->assertDontSee('landingFunFacts', false)
            ->assertSee('#landingManuals', false)
            ->assertSee('#landingPlans', false)
            ->assertSee('#landingFAQ', false)
            ->assertSee(__('Primeros pasos'), false)
            ->assertSee(GuidePresentation::url('primeros-pasos'), false)
            ->assertSee(GuidePresentation::url('chat-contactos-modulos'), false)
            ->assertSee('Chat, contactos y módulos', false)
            ->assertSee(GuidePresentation::url('calendario'), false)
            ->assertSee(__('Calendario'), false)
            ->assertSee(GuidePresentation::url('tareas'), false)
            ->assertSee(__('Tareas'), false)
            ->assertSee(GuidePresentation::url('prospeccion'), false)
            ->assertSee(__('Prospección'), false)
            ->assertSee(GuidePresentation::url('lista-de-60'), false)
            ->assertSee(__('list60'), false)
            ->assertSee(GuidePresentation::url('facturacion'), false)
            ->assertSee(__('Facturación'), false)
            ->assertSee(GuidePresentation::url('afiliados'), false)
            ->assertSee(__('Afiliados'), false)
            ->assertSee(GuidePresentation::url('cms-wordpress'), false)
            ->assertSee(__('CMS y WordPress'), false)
            ->assertSee(GuidePresentation::url('embudos'), false)
            ->assertSee(__('Embudos'), false)
            ->assertSee(\App\Support\HumanoHomeAsset::url('css/landing.css'), false)
            ->assertDontSee('homes/growhit/css/landing.css', false)
            ->assertSee('Ver presentación', false)
            ->assertSee('https://www.youtube.com/playlist?list=PLebHHjcT7KEc', false)
            ->assertSee(__('slash_landing.nav.youtube_tutorials'), false)
            ->assertSee(__('slash_landing.guides.youtube_card.title'), false)
            ->assertSee('mailto:hola@idoneo.dev', false)
            ->assertSee('+34 613 194 131', false)
            ->assertDontSee('hola@humano.app', false)
            ->assertDontSee('Ir a humano.app', false)
            ->assertDontSee('+34 624 15 95 57', false)
            ->assertSee(route('pricing'), false)
            ->assertSee('humanoFrontNavCollapse', false)
            ->assertDontSee('landingPricing', false)
            ->assertDontSee(__('humano_pricing.hero_title'), false);
    }

    public function test_landing_plans_without_checkout_show_consult_cta(): void
    {
        config([
            'app.public_home_route' => 'humano',
            'app.public_home_path' => null,
        ]);

        $this->get('/inicio')
            ->assertOk()
            ->assertSee(__('humano_pricing.consult_cta'), false)
            ->assertSee('https://web.whatsapp.com/send?phone='.SupportWhatsAppHelper::phoneDigits(), false)
            ->assertDontSee('#plan-mentor', false)
            ->assertDontSee('https://fanyion.com', false)
            ->assertSee(__('humano_pricing.landing_plans_cta'), false);
    }

    public function test_landing_includes_brand_footer_with_partner_effects(): void
    {
        config([
            'app.public_home_route' => 'humano',
            'app.public_home_path' => null,
        ]);

        $this->get('/inicio')
            ->assertOk()
            ->assertSee('humano-brand-footer', false)
            ->assertSee('slash-footer-idoneo', false)
            ->assertSee('slash-footer-powered', false)
            ->assertSee(__('slash_landing.footer.brand_name'), false)
            ->assertSee(__('slash_landing.footer.copyright'), false)
            ->assertSee(__('slash_landing.footer.powered_by'), false)
            ->assertSee(asset('assets/logo-idoneo-iso.svg'), false)
            ->assertSee(asset('assets/logo-revision-alpha.svg'), false)
            ->assertSee(asset('homes/shared/css/brand-footer.css'), false)
            ->assertSee(HumanoHomeAsset::url('vendor/lenis/lenis.min.js'), false)
            ->assertSee(HumanoHomeAsset::url('vendor/gsap/gsap.min.js'), false);
    }

    public function test_public_index_html_must_not_exist_to_avoid_root_reload_loop(): void
    {
        $this->assertFileDoesNotExist(public_path('index.html'));
    }

    public function test_guest_root_redirects_to_login_by_default(): void
    {
        config([
            'app.public_home_route' => null,
            'app.public_home_path' => null,
        ]);

        $this->get('/')
            ->assertRedirect(route('login'));
    }

    public function test_guest_root_redirects_to_humano_when_public_home_route_is_set(): void
    {
        config([
            'app.public_home_route' => 'humano',
            'app.public_home_path' => null,
        ]);

        $this->get('/')
            ->assertRedirect(route('humano'));
    }

    public function test_humano_landing_returns_404_when_not_configured_as_public_home(): void
    {
        config([
            'app.public_home_route' => null,
            'app.public_home_path' => null,
        ]);

        $this->get('/inicio')
            ->assertNotFound();
    }

    public function test_humano_landing_returns_404_when_another_public_home_route_is_set(): void
    {
        config([
            'app.public_home_route' => 'growhit',
            'app.public_home_path' => null,
        ]);

        $this->get('/inicio')
            ->assertNotFound();
    }

    public function test_humano_landing_is_available_when_public_home_path_is_inicio(): void
    {
        config([
            'app.public_home_route' => null,
            'app.public_home_path' => '/inicio',
        ]);

        $this->get('/inicio')
            ->assertOk()
            ->assertSee('¿Qué es Humano.app?', false);
    }

    public function test_guest_root_redirects_to_growhit_when_public_home_route_is_set(): void
    {
        config([
            'app.public_home_route' => 'growhit',
            'app.public_home_path' => null,
        ]);

        $this->get('/')
            ->assertRedirect(route('growhit'));
    }

    public function test_guest_can_view_growhit_landing(): void
    {
        config([
            'app.public_home_route' => 'growhit',
            'app.public_home_path' => null,
        ]);

        $this->get(route('growhit'))
            ->assertOk()
            ->assertSee('<title>'.\App\Support\GrowhitGeo::title().'</title>', false)
            ->assertSee('name="description" content="'.\App\Support\GrowhitGeo::description().'"', false)
            ->assertSee('rel="canonical" href="'.route('growhit').'"', false)
            ->assertSee('name="robots" content="index, follow"', false)
            ->assertSee('application/ld+json', false)
            ->assertSee('FAQPage', false)
            ->assertSee('¿Qué es Growhit?', false)
            ->assertSee(\App\Support\GrowhitGeo::description(), false)
            ->assertSee('Aprendé a usar', false)
            ->assertSee('Growhit acelera la operativa desde el primer día.', false)
            ->assertSee(\App\Support\HumanoHomeAsset::url('css/landing.css'), false)
            ->assertSee('assets/css/custom.css', false)
            ->assertSee('homes/growhit/css/landing.css', false)
            ->assertSee('homes/growhit/img/icons/laptop.png', false)
            ->assertSee('homes/growhit/img/icons/cloud.svg', false)
            ->assertDontSee('homes/humano/img/icons/', false)
            ->assertSee('homes/growhit/img/landing-page/hero-elements-light.png', false)
            ->assertSee('homes/growhit/img/landing-page/hero-elements-dark.png', false)
            ->assertDontSee('homes/humano/img/landing-page/hero-elements', false)
            ->assertDontSee('¿Qué es Humano.app?', false)
            ->assertDontSee('Humano • Onboarding', false)
            ->assertDontSee('https://www.youtube.com/playlist?list=PLebHHjcT7KEc', false)
            ->assertDontSee('Cómo funciona Humano', false)
            ->assertSee('Cómo funciona Growhit', false)
            ->assertSee('Gestiona entradas y páginas en Growhit', false)
            ->assertDontSee('Humano', false)
            ->assertSee('name="keywords" content="'.config('variables.og_growhit.keywords').'"', false)
            ->assertDontSee('name="keywords" content="'.config('variables.templateKeyword').'"', false)
            ->assertSee('Pedí una demo', false)
            ->assertSee('Que lo llamemos', false)
            ->assertSee('Si necesitas ayuda', false)
            ->assertSee('data-growhit-cta="demo_form"', false)
            ->assertSee('data-growhit-cta="call_me"', false)
            ->assertSee('data-growhit-cta="help_email"', false)
            ->assertSee('data-growhit-cta="help_phone"', false)
            ->assertSee('mailto:hola@idoneo.dev', false)
            ->assertSee('+34 613 194 131', false)
            ->assertSee('© '.date('Y').' Growhit', false)
            ->assertDontSee('© '.date('Y').' '.__('slash_landing.footer.brand_name'), false);

        $growhitLandingCss = (string) file_get_contents(public_path('homes/growhit/css/landing.css'));
        $humanoLandingCss = (string) file_get_contents(public_path('homes/humano/css/landing.css'));

        $this->assertStringContainsString('#42bdac', $growhitLandingCss);
        $this->assertStringContainsString('#landingContact .card', $growhitLandingCss);
        $this->assertStringContainsString('#f5f7f8', $growhitLandingCss);
        $this->assertStringContainsString('overflow-x: clip', $growhitLandingCss);
        $this->assertStringContainsString('#eae8fd', $humanoLandingCss);
        $this->assertStringContainsString('overflow-x:clip', $humanoLandingCss);
        $this->assertStringContainsString('overscroll-behavior-x:none', $humanoLandingCss);
        $this->assertStringNotContainsString('#42bdac', $humanoLandingCss);
    }

    public function test_growhit_landing_returns_404_when_not_configured_as_public_home(): void
    {
        config([
            'app.public_home_route' => null,
            'app.public_home_path' => null,
        ]);

        $this->get(route('growhit'))
            ->assertNotFound();
    }

    public function test_growhit_landing_returns_404_when_another_public_home_route_is_set(): void
    {
        config([
            'app.public_home_route' => 'humano',
            'app.public_home_path' => null,
        ]);

        $this->get(route('growhit'))
            ->assertNotFound();
    }

    public function test_growhit_landing_is_available_when_public_home_path_is_growhit(): void
    {
        config([
            'app.public_home_route' => null,
            'app.public_home_path' => '/growhit',
        ]);

        $this->get('/growhit')
            ->assertOk()
            ->assertSee('¿Qué es Growhit?', false);
    }

    public function test_guest_root_redirects_to_wapify_when_public_home_route_is_set(): void
    {
        config([
            'app.public_home_route' => 'wapify',
            'app.public_home_path' => null,
        ]);

        $this->get('/')
            ->assertRedirect(route('wapify'));
    }

    public function test_guest_root_redirects_to_slash_when_public_home_route_is_set(): void
    {
        config([
            'app.public_home_route' => 'slash',
            'app.public_home_path' => null,
        ]);

        $this->get('/')
            ->assertRedirect(route('slash'));
    }

    public function test_guest_root_redirects_to_public_home_path_when_set(): void
    {
        config([
            'app.public_home_route' => null,
            'app.public_home_path' => '/inicio',
        ]);

        $this->get('/')
            ->assertRedirect('/inicio');
    }

    public function test_public_home_route_takes_precedence_over_path_when_both_set(): void
    {
        config([
            'app.public_home_route' => 'wapify',
            'app.public_home_path' => '/inicio',
        ]);

        $this->get('/')
            ->assertRedirect(route('wapify'));
    }

    public function test_legacy_front_pages_landing_redirects_to_inicio(): void
    {
        $this->get('/front-pages/landing')
            ->assertRedirect('/inicio');
    }

    public function test_legacy_presentation_url_redirects_to_presentacion_route(): void
    {
        $this->get('/humano-presentacion.html')
            ->assertRedirect('/presentacion/primeros-pasos');
    }

    public function test_chat_whatsapp_presentation_embed_is_public(): void
    {
        $this->get(route('humano.presentation.chat-whatsapp-embed'))
            ->assertOk()
            ->assertSee('+34 999 000 999', false)
            ->assertSee(__('Scan QR'), false)
            ->assertSee(__('WhatsApp connection'), false)
            ->assertSee('homes/humano/img/presentations/whatsapp-qr.png', false);
    }
}
