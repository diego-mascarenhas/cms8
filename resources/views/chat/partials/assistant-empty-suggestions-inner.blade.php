@php
    $suggestionTeam = auth()->user()?->currentTeam;
    $hasContactsModule = $suggestionTeam?->hasModule('contacts') ?? false;
    $hasTasksModule = $suggestionTeam?->hasModule('tasks') ?? false;
    $hasCalendarModule = $suggestionTeam?->hasModule('calendar') ?? false;
    $hasTicketsModule = $suggestionTeam?->hasModule('tickets') ?? false;
    $hasTemplatesModule = $suggestionTeam?->hasModule('templates') ?? false;
    $hasCampaignsModule = $suggestionTeam?->hasModule('campaigns') ?? false;
    $hasProductsModule = $suggestionTeam?->hasModule('products') ?? false;
    $hasInvoicesModule = $suggestionTeam?->hasModule('invoices') ?? false;
    $showTeamFlowsSuggestions = $hasInvoicesModule || $hasProductsModule;
@endphp
{{-- Suggested prompts align with App\Services\AssistantToolsService --}}
<div class="assistant-empty-suggestions">
    <p class="text-muted small mb-3 mb-md-2">
        Puedes pedir al asistente acciones reales sobre tu equipo. Ejemplos (clic para poner el texto abajo):
    </p>
    <div class="row g-2 small">
        @if ($hasContactsModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-users me-1"></i>Contactos</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Crea un contacto llamado Ana López con teléfono 34600111222">Crear contacto</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Lista las categorías de contactos">Categorías</button>
                </div>
            </div>
        </div>
        @endif
        @if ($hasTasksModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-layout-kanban me-1"></i>Tareas</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Crea una tarea: llamar al cliente mañana">Crear tarea</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Lista mis tareas recientes">Listar tareas</button>
                </div>
            </div>
        </div>
        @endif
        @if ($hasCalendarModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-calendar-time me-1"></i>Calendario</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="¿Qué eventos tengo esta semana?">Listar</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Agenda una reunión mañana a las 15:00 con título Seguimiento cliente">Agendar</button>
                </div>
            </div>
        </div>
        @endif
        @if ($hasTicketsModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-ticket me-1"></i>Tickets</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="¿Qué tickets tengo abiertos?">Abiertos</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Mostrame los tickets sin asignar">Sin asignar</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Abre un ticket: no puedo enviar la campaña de hoy">Abrir ticket</button>
                </div>
            </div>
        </div>
        @endif
        @if ($hasTemplatesModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-template me-1"></i>Plantillas email</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Lista las plantillas de email del equipo">Listar plantillas</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Activá la plantilla de bienvenida">Activar</button>
                </div>
            </div>
        </div>
        @endif
        @if ($hasCampaignsModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-broadcast me-1"></i>Campañas / Marketing</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Lista las campañas activas del equipo">Listar campañas</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Pausá el envío de la campaña de reactivación">Pausar</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Quiero crear un newsletter o mensaje de campaña por email">Crear newsletter</button>
                </div>
            </div>
        </div>
        @endif
        @if ($hasInvoicesModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-report-money me-1"></i>Administración</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="¿Cuánto nos deben en facturas impagas?">Impagas</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Resumen de sentimiento del equipo">Sentimiento</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="¿A quiénes no contactamos en 30 días?">Sin contacto</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="¿Qué hosting tiene el cliente Acme?">Hosting cliente</button>
                </div>
            </div>
        </div>
        @endif
        @if ($hasProductsModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-package me-1"></i>Catálogo</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Muéstrame el catálogo de productos para WhatsApp">Catálogo</button>
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Busca productos que contengan camiseta">Buscar</button>
                </div>
            </div>
        </div>
        @endif
        @if ($hasContactsModule)
        <div class="col-12 col-md-6">
            <div class="border rounded p-2 h-100 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-activity me-1"></i>Actividad</strong>
                <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Registra una interacción para el contacto 57 de tipo llamada con asunto Seguimiento y detalles Cliente pidió propuesta">Guardar interacción</button>
                </div>
            </div>
        </div>
        @endif
        @if ($showTeamFlowsSuggestions)
        <div class="col-12">
            <div class="border rounded p-2 bg-label-secondary bg-opacity-10">
                <strong class="d-block mb-1"><i class="ti ti-arrows-exchange me-1"></i>Flujos del equipo</strong>
                <p class="text-muted mb-2 mb-md-1 small">Si tu equipo configuró flujos (facturas, catálogo, agendar…), dilo con claridad y el asistente continuará en ese contexto.</p>
                <div class="d-flex flex-wrap gap-1">
                    @if ($hasInvoicesModule)
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Necesito pagar o consultar mis facturas">Facturación</button>
                    @endif
                    @if ($hasProductsModule)
                    <button type="button" class="btn btn-sm btn-label-secondary py-0 px-2 assistant-suggestion-example" data-prompt="Quiero ver el catálogo para comprar por WhatsApp">Compras</button>
                    @endif
                </div>
            </div>
        </div>
        @endif
    </div>
</div>
