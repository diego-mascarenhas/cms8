<?php

return [
    'page_title' => 'Webhooks de Stripe — Ayuda',
    'title' => 'Webhooks de Stripe (Humano)',
    'intro' => 'En el panel de Stripe (Developers → Webhooks), creá un destino que envíe eventos a esta aplicación. Humano usá Laravel Cashier y controladores propios para suscripciones, facturas y comisiones de afiliados.',

    'url_heading' => 'URL del endpoint',
    'url_method' => 'Método: POST',
    'url_path_label' => 'Ruta en tu sitio',
    'url_full_example' => 'URL completa (sustituye el dominio por el público de tu entorno, alineado con APP_URL):',
    'url_https' => 'En staging y producción Stripe debe poder llamar a tu URL por HTTPS.',

    'local_heading' => 'Desarrollo local',
    'local_body' => 'Stripe no puede llegar a https://*.test desde internet. Usá Stripe CLI y el signing secret que muestra (por ejemplo en STRIPE_WEBHOOK_SECRET):',

    'multi_heading' => 'Opcional: cuentas Stripe por categoría',
    'multi_body' => 'Si usas cuentas Stripe distintas por categoría, configura un endpoint por categoría. Valores permitidos: mentoring, mailer, prospecting, hosting, support. Ejemplo:',

    'events_heading' => 'Eventos a habilitar',
    'events_intro' => 'Selecciona como mínimo los siguientes. Cubren la sincronización de Cashier, tu lógica de facturas y cambios de plan:',

    'events_recommended_heading' => 'También recomendados',

    'events_required' => [
        'customer.subscription.created',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'invoice.created',
        'invoice.finalized',
        'invoice.paid',
        'invoice.payment_succeeded',
        'invoice.updated',
        'invoice.payment_failed',
    ],

    'events_recommended' => [
        'customer.updated',
        'payment_method.automatically_updated',
    ],

    'events_checkout' => 'Si la app creá sesiones de Stripe Checkout (suscripciones o registro con pago), añade también:',
    'events_checkout_item' => 'checkout.session.completed',

    'dashboard_heading' => 'Añadir eventos en el Dashboard de Stripe',
    'dashboard_intro' => 'Si tu webhook solo tiene suscripciones e invoice.payment_succeeded, faltan eventos necesarios para transferencias externas y actualizaciones de estado. Sigue estos pasos en producción (modo Live):',
    'dashboard_steps' => [
        'Abrí Developers → Webhooks (o Event destinations en Workbench): https://dashboard.stripe.com/webhooks',
        'Confirma que el selector superior está en Live, no en Test.',
        'Abrí el endpoint que apunta a tu app (POST /stripe/webhook).',
        'Pulsa Edit destination, Update details o Configure.',
        'En Events to send / Select events, pulsa Add events o + Select events.',
        'Busca la categoría Invoice y marca invoice.created, invoice.finalized, invoice.paid e invoice.updated (mantén los que ya tienes).',
        'Opcional: añade invoice.payment_failed.',
        'Guarda con Update endpoint / Save.',
    ],
    'dashboard_listening_heading' => 'Lista mínima recomendada (Listening to)',
    'dashboard_listening_customer' => 'Customer',
    'dashboard_listening_invoice' => 'Invoice',

    'invoice_paid_heading' => 'Por qué invoice.paid es imprescindible',
    'invoice_paid_intro' => 'invoice.payment_succeeded no cubre todos los cobros. Humano usá invoice.paid para marcar la factura como cobrada cuando Stripe registra el pago por transferencia externa u otros métodos sin cargo ch_.',
    'invoice_paid_table_heading' => 'Comparación de eventos de factura',
    'invoice_paid_table_col_type' => 'Tipo de cobro',
    'invoice_paid_table_col_succeeded' => 'invoice.payment_succeeded',
    'invoice_paid_table_col_paid' => 'invoice.paid',
    'invoice_paid_table_rows' => [
        ['Tarjeta / cargo normal (ch_)', 'Sí', 'Sí'],
        ['Transferencia externa marcada en Stripe', 'A veces no', 'Sí'],
    ],
    'invoice_updated_note' => 'invoice.updated actúa como respaldo: cuando la factura pasa a paid, void o uncollectible, Humano refresca staging e importa al core.',

    'verify_heading' => 'Comprobar que funciona',
    'verify_steps' => [
        'En la ficha del webhook, abre Event deliveries / Recent deliveries.',
        'Tras un cobro real, deberías ver invoice.paid con respuesta HTTP 200.',
        'Prueba manual: Send test webhook → elige invoice.paid → confirma 200 OK.',
        'Si ves 4xx o 5xx, revisa la URL del endpoint, STRIPE_WEBHOOK_SECRET y que el worker de colas esté activo (el job va en cola).',
    ],

    'fallback_heading' => 'Respaldo automático si el webhook no llega',
    'fallback_intro' => 'Humano ejecuta tareas programadas que sincronizan facturas y crean pagos faltantes. No sustituyen al webhook, pero corrigen desfases dos veces al día:',
    'fallback_items' => [
        'stripe:sync-invoices — 06:00 y 18:00 (refresca invoice_syncs desde la API)',
        'invoice-syncs:import-stripe --reconcile — 06:15 y 18:15 (actualiza balance y estado en invoices)',
        'invoices:reconcile-stripe-collected-payments — :20 y :50 (creá pagos faltantes)',
    ],

    'scope_heading' => 'Alcance del destino y versión de API',
    'scope_body' => 'Usá “Your account” salvo que operes como plataforma Stripe Connect y recibas eventos de cuentas conectadas. Elegí una versión de API compatible con tu SDK; si el payload difiere, alinea la versión del dashboard con tu proyecto.',

    'secret_heading' => 'Signing secret',
    'secret_body' => 'Tras crear el endpoint, copia el signing secret en STRIPE_WEBHOOK_SECRET (o en stripe_accounts.{categoría}.webhook_secret para URLs por categoría). La ruta está excluida de verificación CSRF.',
];
