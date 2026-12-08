@php
use App\Support\HumanoHomeAsset;

$configData = Helper::appClasses();
$humanoImg = static fn (string $path): string => HumanoHomeAsset::url('img/'.$path);
$growhitIcon = static fn (string $file): string => asset('homes/growhit/img/icons/'.$file);
$growhitHero = static fn (string $file): string => asset('homes/growhit/img/landing-page/'.$file);
$growhitCopy = static fn (string $value): string => str_replace(['Humano.app', 'Humano'], 'Growhit', $value);
$heroImageStyle = $configData['style'] === 'dark' ? 'dark' : 'light';
@endphp

@extends('layouts/layoutMaster')

@section('documentTitle', \App\Support\GrowhitGeo::title())
@section('title', \App\Support\GrowhitGeo::title())
@section('ogTitle', \App\Support\GrowhitGeo::title())
@section('metaDescription', \App\Support\GrowhitGeo::description())
@section('canonical', route('growhit'))
@section('robots', 'index, follow')

@section('jsonLd')
<script type="application/ld+json">{!! \App\Support\GrowhitGeo::jsonScript(request()->getSchemeAndHttpHost(), true) !!}</script>
@endsection

@section('vendor-style')
<link rel="stylesheet" href="{{ HumanoHomeAsset::url('vendor/swiper/swiper.css') }}" />
@endsection

@section('page-style')
<link rel="stylesheet" href="{{ HumanoHomeAsset::url('css/landing.css') }}?v=20261208a" />
<link rel="stylesheet" href="{{ asset('homes/shared/css/brand-footer.css') }}" />
<link rel="stylesheet" href="{{ asset('homes/shared/css/landing-highlight.css') }}" />
@endsection

@push('styles-after-theme')
<link rel="stylesheet" href="{{ asset('homes/growhit/css/landing.css') }}?v=20261208a" />
@endpush

@section('vendor-script')
<script src="{{ HumanoHomeAsset::url('vendor/swiper/swiper.js') }}"></script>
<script src="{{ HumanoHomeAsset::url('vendor/gsap/gsap.min.js') }}"></script>
<script src="{{ HumanoHomeAsset::url('vendor/gsap/ScrollTrigger.min.js') }}"></script>
<script src="{{ HumanoHomeAsset::url('vendor/lenis/lenis.min.js') }}"></script>
@endsection

@section('page-script')
<script src="{{ HumanoHomeAsset::url('js/landing.js') }}?v=20261208a"></script>
<script>
  function growhitTrack(eventName, label) {
    window.dataLayer = window.dataLayer || [];
    window.dataLayer.push({ event: eventName, event_category: 'growhit', event_label: label });
    if (typeof window.gtag === 'function') {
      window.gtag('event', eventName, { event_category: 'growhit', event_label: label });
    }
  }

  document.addEventListener('click', function (event) {
    var el = event.target.closest('[data-growhit-cta]');
    if (!el) {
      return;
    }
    growhitTrack('cta_click', el.getAttribute('data-growhit-cta'));
  });

  @if (session('growhit_lead_label'))
  growhitTrack('generate_lead', @json(session('growhit_lead_label')));
  @endif

  document.querySelectorAll('[data-growhit-show]').forEach(function (button) {
    button.addEventListener('click', function () {
      var target = button.getAttribute('data-growhit-show');
      var demo = document.getElementById('growhitDemoForm');
      var call = document.getElementById('growhitCallForm');
      if (demo) {
        demo.hidden = target !== 'demo';
      }
      if (call) {
        call.hidden = target !== 'call';
      }
    });
  });
</script>
@endsection

@section('content')
<div class="scrollspy-example humano-landing-page">
  <section id="hero-animation">
    <div id="landingHero" class="section-py landing-hero position-relative">
      <div class="container">
        <div class="hero-text-box text-center">
          <h1 class="text-primary hero-title display-6 fw-bold">{{ __('slash_landing.hero.title') }}</h1>
          <h2 class="hero-sub-title h6 mb-4 pb-1">
            {{ __('slash_landing.hero.lead') }}
          </h2>
        </div>
        <div id="heroDashboardAnimation" class="hero-animation-img">
          <div id="heroAnimationImg" class="position-relative hero-dashboard-img">
            <img src="{{ $growhitHero('hero-elements-'.$heroImageStyle.'.png') }}" alt="Panel Growhit" class="animation-img humano-landing-hero-img" width="3612" height="2328" loading="eager" decoding="async" data-humano-light-img="{{ $growhitHero('hero-elements-light.png') }}" data-humano-dark-img="{{ $growhitHero('hero-elements-dark.png') }}" />
          </div>
        </div>
      </div>
    </div>
    <div class="landing-hero-blank"></div>
  </section>

  <section id="landingHighlight" class="section-py pt-0 pb-0">
    <div class="container">
      <div class="row justify-content-center">
        <div class="col-lg-10">
          <div class="card border-0 shadow-sm">
            <div class="card-body p-4 p-lg-5 text-center">
              @include('homes.shared.partials.hero-highlight')
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <section id="landingFeatures" class="section-py landing-features">
    <div class="container">
      <div class="text-center mb-3 pb-1">
        <span class="badge bg-label-primary">Beneficios clave</span>
      </div>
      <h3 class="text-center mb-1">
        <span class="section-title">Todo lo que necesitás</span> para gestionar tu negocio
      </h3>
      <p class="text-center mb-3 mb-md-5 pb-3">
        Menos gestión administrativa y más tiempo con tus clientes.
      </p>
      <div class="features-icon-wrapper row gx-0 gy-4 g-sm-5">
        <div class="col-lg-4 col-sm-6 text-center features-icon-box">
          <div class="text-center mb-3">
            <img src="{{ $growhitIcon('laptop.png') }}" alt="" />
          </div>
          <h5 class="mb-3">Sin el mega excel</h5>
          <p class="features-icon-description">Dejá macros opacos y permisos confusos. Toda la empresa ve la misma información con roles claros.</p>
        </div>
        <div class="col-lg-4 col-sm-6 text-center features-icon-box">
          <div class="text-center mb-3">
            <img src="{{ $growhitIcon('check.png') }}" alt="" />
          </div>
          <h5 class="mb-3">Los datos son tuyos</h5>
          <p class="features-icon-description">Servidores en Europa. Exportá y llevate tus datos cuando quieras, sin límites.</p>
        </div>
        <div class="col-lg-4 col-sm-6 text-center features-icon-box">
          <div class="text-center mb-3">
            <img src="{{ $growhitIcon('rocket.png') }}" alt="" />
          </div>
          <h5 class="mb-3">Menos gestión, más vida</h5>
          <p class="features-icon-description">Procesos probados sin inventarlos vos. Growhit acelera la operativa desde el primer día.</p>
        </div>
        <div class="col-lg-4 col-sm-6 text-center features-icon-box">
          <div class="text-center mb-3">
            <img src="{{ $growhitIcon('cloud.svg') }}" alt="" />
          </div>
          <h5 class="mb-3">Sistema en la nube</h5>
          <p class="features-icon-description">Accedé desde móvil, tablet u ordenador desde cualquier parte del mundo.</p>
        </div>
        <div class="col-lg-4 col-sm-6 text-center features-icon-box">
          <div class="text-center mb-3">
            <img src="{{ $growhitIcon('user.png') }}" alt="" />
          </div>
          <h5 class="mb-3">Control por WhatsApp</h5>
          <p class="features-icon-description">Gestioná tu negocio desde WhatsApp. Vos das las órdenes, Growhit responde.</p>
        </div>
        <div class="col-lg-4 col-sm-6 text-center features-icon-box">
          <div class="text-center mb-3">
            <img src="{{ $growhitIcon('keyboard.png') }}" alt="" />
          </div>
          <h5 class="mb-3">Consultor IA personalizado</h5>
          <p class="features-icon-description">Respuestas útiles para tu negocio y tu equipo, con tu tono de marca.</p>
        </div>
      </div>
    </div>
  </section>

  <section id="landingManuals" class="section-py bg-body landing-reviews pb-0">
    <div class="container">
      <div class="row align-items-center gx-0 gy-4 g-lg-5">
        <div class="col-md-6 col-lg-5 col-xl-3">
          <div class="mb-3 pb-1">
            <span class="badge bg-label-primary">Guías</span>
          </div>
          <h3 class="mb-1"><span class="section-title">Aprendé a usar</span> Growhit</h3>
          <p class="mb-3 mb-md-5">
            Presentaciones paso a paso por módulo.<br class="d-none d-xl-block" />
            Empezamos por cómo funciona la plataforma.
          </p>
          <div class="landing-reviews-btns">
            <button id="reviews-previous-btn" class="btn btn-label-primary reviews-btn me-3 scaleX-n1-rtl" type="button">
              <i class="ti ti-chevron-left ti-sm"></i>
            </button>
            <button id="reviews-next-btn" class="btn btn-label-primary reviews-btn scaleX-n1-rtl" type="button">
              <i class="ti ti-chevron-right ti-sm"></i>
            </button>
          </div>
        </div>
        <div class="col-md-6 col-lg-7 col-xl-9">
          <div class="swiper-reviews-carousel overflow-hidden mb-5 pb-md-2 pb-md-3">
            <div class="swiper" id="swiper-reviews">
              <div class="swiper-wrapper">
                @foreach ($guidePresentations as $guide)
                  <div class="swiper-slide">
                    <a href="{{ $guide['url'] }}" class="card h-100 text-body text-decoration-none">
                      <div class="card-body d-flex flex-column justify-content-between h-100">
                        <div class="mb-3 d-flex align-items-center gap-3">
                          <span class="badge bg-label-primary rounded p-2 flex-shrink-0">
                            <i class="ti ti-{{ $guide['icon'] }} ti-md"></i>
                          </span>
                          <div class="min-w-0">
                            <h6 class="mb-0">{{ $growhitCopy($guide['title']) }}</h6>
                            <p class="small text-primary mb-0 fw-semibold">{{ $growhitCopy($guide['subtitle']) }}</p>
                          </div>
                        </div>
                        <p class="mb-2">{{ $growhitCopy($guide['description']) }}</p>
                        <span class="text-primary small fw-semibold mt-3 d-inline-flex align-items-center gap-1">
                          Ver presentación <i class="ti ti-arrow-right ti-xs"></i>
                        </span>
                      </div>
                    </a>
                  </div>
                @endforeach
              </div>
            </div>
            <div class="swiper-button-next d-none" aria-hidden="true"></div>
            <div class="swiper-button-prev d-none" aria-hidden="true"></div>
          </div>
        </div>
      </div>
    </div>
  </section>

  @include('homes.humano.partials.plan-showcase')

  <section id="landingFAQ" class="section-py bg-body landing-faq">
    <div class="container">
      <div class="text-center mb-3 pb-1">
        <span class="badge bg-label-primary">FAQ</span>
      </div>
      <h3 class="text-center mb-1">Preguntas <span class="section-title">frecuentes</span></h3>
      <p class="text-center mb-5 pb-3">Respuestas rápidas antes de empezar.</p>
      <div class="row gy-5">
        <div class="col-lg-5">
          <div class="text-center">
            <img src="{{ $humanoImg('landing-page/faq-boy-with-logos.png') }}" alt="" class="faq-image" />
          </div>
        </div>
        <div class="col-lg-7">
          <div class="accordion" id="accordionGrowhitLanding">
            @foreach (\App\Support\GrowhitGeo::faqs() as $index => $faq)
              <div class="card accordion-item {{ $index === 0 ? 'active' : '' }}">
                <h2 class="accordion-header" id="faqHeading{{ $index + 1 }}">
                  <button type="button" class="accordion-button {{ $index === 0 ? '' : 'collapsed' }}" data-bs-toggle="collapse" data-bs-target="#faqCollapse{{ $index + 1 }}" aria-expanded="{{ $index === 0 ? 'true' : 'false' }}">{{ $faq['q'] }}</button>
                </h2>
                <div id="faqCollapse{{ $index + 1 }}" class="accordion-collapse collapse {{ $index === 0 ? 'show' : '' }}" data-bs-parent="#accordionGrowhitLanding">
                  <div class="accordion-body">{{ $faq['a'] }}</div>
                </div>
              </div>
            @endforeach
          </div>
        </div>
      </div>
    </div>
  </section>

  <section id="landingCTA" class="section-py landing-cta p-lg-0 pb-0">
    <div class="container">
      <div class="row align-items-center gy-5 gy-lg-0">
        <div class="col-lg-6 text-center text-lg-start">
          <h6 class="h2 text-primary fw-bold mb-1">¿Listo para empezar?</h6>
          <p class="fw-medium mb-4">Hacemos la tecnología amigable. Hablamos como personas normales.</p>
          <a href="{{ route('pricing') }}" class="btn btn-lg btn-primary mb-2">Ver precios</a>
        </div>
        <div class="col-lg-6 pt-lg-5 text-center text-lg-end d-flex align-items-end justify-content-center justify-content-lg-end">
          <div class="landing-cta-panel-mask">
            <img src="{{ $growhitHero('hero-elements-dark.png') }}" alt="Panel Growhit" class="landing-cta-panel-shot" width="1024" height="696" loading="lazy" decoding="async" />
          </div>
        </div>
      </div>
    </div>
  </section>

  <section id="landingContact" class="section-py bg-body landing-contact">
    <div class="container">
      <div class="text-center mb-3 pb-1">
        <span class="badge bg-label-primary">Contacto</span>
      </div>
      <h3 class="text-center mb-1"><span class="section-title">Hablemos</span> de tu negocio</h3>
      <p class="text-center mb-4 mb-lg-5 pb-md-3">Contanos de tu negocio o escribinos si preferís hablar ahora.</p>
      <div class="row justify-content-center g-4">
        <div class="col-lg-7">
          <div class="card h-100">
            <div class="card-body">
              @if (session('growhit_lead_sent'))
                <p class="text-primary fw-semibold mb-1">Listo</p>
                <h5 class="mb-2">{{ session('growhit_lead_label') === 'call_me' ? 'Te llamamos pronto' : 'Consulta enviada' }}</h5>
                <p class="mb-0 text-muted">Usamos estos datos solo para responderte.</p>
              @else
                @if (session('growhit_lead_error'))
                  <p class="text-danger mb-3" role="alert">{{ session('growhit_lead_error') }}</p>
                @endif
                <form id="growhitDemoForm" action="{{ route('growhit.lead.store') }}" method="POST" @if (old('intent') === 'call') hidden @endif>
                  @csrf
                  <input type="hidden" name="intent" value="demo">
                  <div class="row g-3">
                    <div class="col-md-6">
                      <label class="form-label" for="growhit-name">Nombre</label>
                      <input id="growhit-name" name="name" type="text" class="form-control @error('name') is-invalid @enderror" value="{{ old('intent', 'demo') === 'demo' ? old('name') : '' }}" autocomplete="given-name" required>
                      @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                      <label class="form-label" for="growhit-surname">Apellido</label>
                      <input id="growhit-surname" name="surname" type="text" class="form-control @error('surname') is-invalid @enderror" value="{{ old('intent', 'demo') === 'demo' ? old('surname') : '' }}" autocomplete="family-name" required>
                      @error('surname')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                      <label class="form-label" for="growhit-email">Email</label>
                      <input id="growhit-email" name="email" type="email" class="form-control @error('email') is-invalid @enderror" value="{{ old('intent', 'demo') === 'demo' ? old('email') : '' }}" autocomplete="email" required>
                      @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                      <label class="form-label" for="growhit-phone">Teléfono</label>
                      <input id="growhit-phone" name="phone" type="tel" class="form-control @error('phone') is-invalid @enderror" value="{{ old('intent', 'demo') === 'demo' ? old('phone') : '' }}" autocomplete="tel" placeholder="+54 9 11 0000 0000">
                      @error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12">
                      <label class="form-label" for="growhit-business">Negocio</label>
                      <input id="growhit-business" name="business" type="text" class="form-control @error('business') is-invalid @enderror" value="{{ old('intent', 'demo') === 'demo' ? old('business') : '' }}" autocomplete="organization" required>
                      @error('business')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                  </div>
                  <div class="d-none" aria-hidden="true">
                    <label for="growhit-leave-blank">Dejar en blanco</label>
                    <input id="growhit-leave-blank" name="leave_blank" type="text" tabindex="-1" autocomplete="off">
                  </div>
                  <div class="d-flex flex-wrap gap-2 mt-4">
                    <button class="btn btn-primary" type="submit" data-growhit-cta="demo_form">Pedí una demo</button>
                    <button class="btn btn-label-primary" type="button" data-growhit-show="call" data-growhit-cta="call_me">Que lo llamemos</button>
                  </div>
                  <p class="text-muted small mb-0 mt-3">Usamos estos datos solo para responderte.</p>
                </form>
                <form id="growhitCallForm" action="{{ route('growhit.lead.store') }}" method="POST" @if (old('intent') !== 'call') hidden @endif>
                  @csrf
                  <input type="hidden" name="intent" value="call">
                  <h5 class="mb-1">Dejanos tu contacto</h5>
                  <p class="text-muted mb-3">Nombre y teléfono. Sin compromiso.</p>
                  <div class="row g-3">
                    <div class="col-md-6">
                      <label class="form-label" for="growhit-call-name">Nombre</label>
                      <input id="growhit-call-name" name="name" type="text" class="form-control @error('name') is-invalid @enderror" value="{{ old('intent') === 'call' ? old('name') : '' }}" autocomplete="given-name" required>
                      @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                      <label class="form-label" for="growhit-call-phone">Teléfono</label>
                      <input id="growhit-call-phone" name="phone" type="tel" class="form-control @error('phone') is-invalid @enderror" value="{{ old('intent') === 'call' ? old('phone') : '' }}" autocomplete="tel" placeholder="+54 9 11 0000 0000" required>
                      @error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                  </div>
                  <div class="d-none" aria-hidden="true">
                    <label for="growhit-call-leave-blank">Dejar en blanco</label>
                    <input id="growhit-call-leave-blank" name="leave_blank" type="text" tabindex="-1" autocomplete="off">
                  </div>
                  <div class="d-flex flex-wrap gap-2 mt-4">
                    <button class="btn btn-primary" type="submit" data-growhit-cta="call_me">Llámame</button>
                    <button class="btn btn-label-primary" type="button" data-growhit-show="demo">Volver</button>
                  </div>
                </form>
              @endif
            </div>
          </div>
        </div>
        <div class="col-lg-4">
          <div class="card h-100">
            <div class="card-body d-flex flex-column">
              <p class="text-primary fw-semibold mb-1">Si necesitas ayuda</p>
              <h5 class="mb-2">Escríbenos o llámanos</h5>
              <p class="text-muted mb-4">Respondemos nosotros. Sin formulario si preferís ir directo.</p>
              <div class="d-grid gap-2 mt-auto">
                <a href="mailto:hola@idoneo.dev" class="btn btn-primary" data-growhit-cta="help_email">hola@idoneo.dev</a>
                <a href="tel:+34613194131" class="btn btn-label-primary" data-growhit-cta="help_phone">+34 613 194 131</a>
              </div>
            </div>
          </div>
        </div>
      </div>
      <div class="humano-brand-footer">
        @include('homes.partials.brand-footer-bottom', ['footerBrandName' => 'Growhit'])
      </div>
    </div>
  </section>
</div>
@endsection
