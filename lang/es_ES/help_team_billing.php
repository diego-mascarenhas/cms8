<?php

return [
    'page_title' => 'Tarifas de consumo — Ayuda',
    'title' => 'Facturación de consumo por equipo',
    'sidebar_title' => 'Tarifas de consumo',
    'index_card_title' => 'Tarifas de consumo',
    'index_card_body' => 'Preview de factura, tarifas SCD2, frecuencia mensual o semanal, y desglose de tokens por módulo. Solo root.',
    'intro' => 'El consumo de tokens, WhatsApp, envíos de email, prospección, almacenamiento, voz y vídeos de anuncio se factura aparte de la cuota del plan. Cada equipo puede tener tarifas propias y frecuencia mensual o semanal. Al cerrar el ciclo se crea un draft en Stripe; no se cobra hasta que se finalice.',

    'where_heading' => 'Dónde está',
    'where_body' => 'Solo el rol root ve esta pantalla. En Gestión de Cuentas, el icono de euro de cada fila abre las tarifas de ese equipo.',
    'where_path' => 'Cuentas → icono euro → Tarifas',
    'where_route' => '/account-management/{id}/rates',

    'two_invoices_heading' => 'Dos facturas distintas',
    'two_invoices_plan' => 'Cuota del plan: Assistant, Business u otro producto contratado. Sigue saliendo en las facturas de Stripe de suscripción.',
    'two_invoices_usage' => 'Consumo: tokens IA, envíos WhatsApp, envíos de email, créditos de prospección, almacenamiento, voz y vídeos de anuncio. Va en una factura de uso por equipo y periodo. Al cierre se crea un draft en Stripe.',

    'rates_heading' => 'Tarifas',
    'rates_intro' => 'Hay ocho productos. Si el equipo no tiene tarifa propia, se usa la de plataforma y, si tampoco existe, la de configuración. El ciclo de consumo es mensual.',
    'rates_tokens' => 'Multiplicador de tokens: el cliente ve N × tokens reales a tarifa OpenRouter, sin recargo extra. Incluye los tokens de las reuniones. Por defecto ×10.',
    'rates_whatsapp' => 'Envío WhatsApp: USD por mensaje saliente. Por defecto 0,008 USD.',
    // 'rates_whatsapp' => 'Envío WhatsApp: EUR por mensaje saliente. Por defecto 0,007 EUR.', // en €
    'rates_mailer' => 'Envío mail: USD por cada email enviado, desde el primero. El plan cubre el uso de la plataforma y el límite de suscriptores, no los envíos. Por defecto 0,003 USD.',
    // 'rates_mailer' => 'Envío mail: EUR por cada email enviado, desde el primero. El plan cubre el uso de la plataforma y el límite de suscriptores, no los envíos. Por defecto 0,002 EUR.', // en €
    'rates_prospect' => 'Prospección: USD por crédito consumido al importar un prospecto. Por defecto 0,15 USD.',
    'rates_storage' => 'Almacenamiento: USD por MB ocupado ahora (ficheros del equipo, multimedia, adjuntos, fotos de producto y audios de transcripción). Por defecto 0,02 USD.',
    'rates_transcription' => 'Transcripción: USD por minuto de audio transcrito en una reunión. Por defecto 0,037 USD, el coste de 0,22 USD/h con la ganancia ×10.',
    'rates_voice' => 'Voz ElevenLabs: USD por cada 1.000 caracteres de la locución. Por defecto 0,80 USD, el coste de 0,08 USD con la ganancia ×10. Se cobra aunque el reel falle después.',
    'rates_video' => 'Vídeo de anuncio: USD por reel generado. Por defecto 1,89 USD, tres fotos verticales en calidad media (0,063 USD cada una) con la ganancia ×10.',
    'rates_history' => 'Al guardar una tarifa nueva, la anterior se conserva (SCD2) para el consumo ya ocurrido. El historial de la página muestra Desde / Hasta / Actual.',

    'frequency_heading' => 'Frecuencia',
    'frequency_intro' => 'Mensual o semanal, por equipo. Si hay Assistant, tokens, WhatsApp, emails, prospección y almacenamiento de todas las apps siguen su ciclo (del 24 al 24 si Assistant renueva el 24). Si no hay Assistant, se usa el plan más antiguo. Un Shop u otro plan posterior no abre otro ciclo. Sin plan, el mes va del 1 al 1 y la semana de lunes a lunes. Al cambiar a semanal, ese día queda como ancla.',
    'frequency_weekly' => 'Semanal: ventanas de 7 días desde el día del cambio (miércoles a miércoles si cambias un miércoles).',
    'frequency_monthly' => 'Mensual: del día D al D (del 15 al 15 si cambias un día 15).',
    'frequency_anchor' => 'Si el ancla es 29, 30 o 31 y el mes no tiene ese día, se usa el último día del mes. Al mes siguiente se recupera el ancla (31 ene → 28/29 feb → 31 mar → 30 abr → 31 may).',

    'change_heading' => 'Al cambiar la frecuencia',
    'change_intro' => 'Si solo cambias importes y dejas la misma frecuencia, se guarda sin aviso. Si cambias Mensual ↔ Semanal, aparece el aviso ¿Cambiar facturación? con los ítems y el total.',
    'change_close' => 'Se cierra el ciclo en curso hasta las 00:00 del día del cambio. Ese tramo queda como factura de ajuste.',
    'change_open' => 'El día del cambio entra en el ciclo nuevo. La nueva modalidad arranca ese día a las 00:00.',
    'change_stripe' => 'Confirmar cierra el ciclo en Humano. El draft de Stripe se crea en el siguiente barrido diario.',

    'items_heading' => 'Qué se imprime en la factura',
    'items_intro' => 'Cada documento (ajuste o ciclo abierto) lleva estas líneas, aunque el importe sea 0,00 USD:',
    'items_tokens' => 'Tokens IA · periodo: tokens facturados (reales × multiplicador) e importe.',
    'items_sources' => 'Debajo, el desglose por origen cuando hay datos: Chat, Projects, Insights, Reuniones u otros. Si todo el consumo va sin módulo y no es una reunión, solo se muestra el total.',
    'items_whatsapp' => 'Envíos WhatsApp · periodo: número de envíos e importe.',
    'items_mailer' => 'Envíos email · periodo: todos los emails enviados en el ciclo e importe.',
    'items_prospect' => 'Prospección · periodo: créditos consumidos e importe.',
    'items_storage' => 'Almacenamiento · periodo: espacio ocupado ahora e importe. En meses ya cerrados de la tabla inferior no se reconstruye: el cargo entra al cerrar el ciclo.',
    'items_transcription' => 'Transcripción · periodo: duración del audio transcrito e importe.',
    'items_voice' => 'Voz ElevenLabs · periodo: caracteres locutados e importe.',
    'items_video' => 'Vídeos de anuncio · periodo: reels generados e importe.',
    'items_total' => 'El preview de la página y el modal de confirmación listan esos ítems. El KPI Tokens muestra el total del preview (ciclo abierto más ajustes pendientes).',

    'preview_heading' => 'Preview',
    'preview_kpis' => 'A facturar, coste OpenRouter, markup (diferencia por el multiplicador) y tokens totales.',
    'preview_table' => 'Debajo, una tabla por factura: título, periodo, tokens del tramo, líneas y total. El pie es el total pendiente.',
    'preview_months' => 'Meses anteriores usa meses de calendario, no ciclos 15–15 o mié–mié.',

    'status_heading' => 'Estado actual',
    'status_not_issued' => 'Al cerrar un ciclo (o un ajuste de frecuencia) se crea un draft en Stripe. Hay que finalizarlo para cobrar.',
    'status_adjustments' => 'Al cambiar la frecuencia se guarda un ajuste pendiente (invoiced_at vacío). El barrido diario lo convierte en draft si hubo consumo.',
    'status_weeks' => 'Las semanas ya cerradas se convierten en draft en el barrido diario (hasta las dos últimas).',
    'status_mailer' => 'Se facturan todos los envíos del periodo. El límite de suscriptores del plan no resta emails de la factura.',

    'cli_heading' => 'Línea de comandos',
    'cli_body' => 'Para fijar una tarifa sin pasar por la pantalla (team_id 0 = default de plataforma):',
    'cli_example' => 'php artisan billing:set-team-rate {team_id} {product} {amount}',
    'cli_drafts' => 'php artisan billing:issue-usage-invoice-drafts [--team=] [--dry-run]',
    'cli_products' => 'product: tokens_multiplier, whatsapp_send, mailer_send, prospect_credit, storage_megabyte, transcription_minute, elevenlabs_voice_thousand o paid_ad_video. Opcional: --from= y --currency=.',

    'related_heading' => 'Relacionado',
    'related_stripe' => 'Webhooks de Stripe (cuota del plan y facturas de suscripción)',
    'related_manual' => 'Manual: facturas y pagos de clientes (CRM), distinto de este consumo de plataforma',
];
