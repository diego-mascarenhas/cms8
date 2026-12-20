@if (\App\Support\DemoVisitor::active())
    <div class="alert alert-warning alert-dismissible d-flex align-items-start mb-4" role="status" id="demo-visitor-banner">
        <span class="alert-icon text-warning me-2">
            <i class="ti ti-eye"></i>
        </span>
        <div class="flex-grow-1">
            <h6 class="alert-heading mb-1">Modo demo</h6>
            <span>Estás viendo <strong>Casa Litoral</strong> en modo demo. Recorré todas las secciones; los botones de crear, editar o eliminar muestran un aviso y no cambian datos sensibles.</span>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.css') }}" />
    <script src="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
    <script>
        window.CMS8_DEMO_VISITOR = true;
        window.CMS8_DEMO_LOCK_MESSAGE = @json(\App\Support\DemoVisitor::LOCK_MESSAGE);
        @if (session('demo_locked'))
            window.CMS8_DEMO_LOCK_FLASH = @json(session('demo_locked'));
        @endif
    </script>
    <script src="{{ asset('js/demo-visitor-lock.js') }}?v={{ filemtime(public_path('js/demo-visitor-lock.js')) }}"></script>
@endif
