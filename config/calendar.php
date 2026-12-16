<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Calendar wall-clock timezone
    |--------------------------------------------------------------------------
    |
    | Naive datetimes (e.g. "2026-06-10 14:00:00" from the assistant) are interpreted
    | in this timezone before storing UTC in the database — matching how the calendar
    | UI treats local picker times (FullCalendar timeZone: local).
    |
    */
    'wall_clock_timezone' => env('CALENDAR_WALL_CLOCK_TIMEZONE', 'Europe/Madrid'),

    'meet_url' => env('GROWHIT_MEET_URL', 'https://play.growhit.net/meet'),

    'meeting_templates' => [
        'general' => [
            'label' => 'General',
            'prompt' => 'Identificá el propósito de la reunión, los temas que necesitan una decisión y los próximos pasos.',
        ],
        'discovery' => [
            'label' => 'Primera reunión con un cliente',
            'prompt' => 'Explorá qué necesita el cliente, cómo lo resuelve hoy, qué impacto tiene el problema y cómo medirá el éxito. Cerrá con un próximo paso comercial.',
        ],
        'product_demo' => [
            'label' => 'Presentación de producto',
            'prompt' => 'Partí de una necesidad del público, mostrá cómo la resuelve el producto con un caso concreto, recogé dudas y objeciones y definí qué se probará después.',
        ],
        'estimate' => [
            'label' => 'Estimación de presupuesto',
            'prompt' => 'Delimitá entregables y exclusiones. Revisá esfuerzo, costos, plazos, dependencias y supuestos. Identificá qué datos faltan para cotizar y quién validará la propuesta.',
        ],
        'project_kickoff' => [
            'label' => 'Inicio de proyecto',
            'prompt' => 'Acordá el resultado esperado, el alcance y los criterios de aceptación. Definí responsables, hitos, riesgos y la primera entrega.',
        ],
        'project_review' => [
            'label' => 'Seguimiento de proyecto',
            'prompt' => 'Compará los avances con los compromisos anteriores. Detectá desvíos y bloqueos, priorizá decisiones y acordá responsables y fechas para el próximo hito.',
        ],
        'investment' => [
            'label' => 'Evaluación de inversión de la empresa',
            'prompt' => 'Compará la inversión propuesta con alternativas, incluida la opción de no invertir. Revisá desembolso, retorno esperado, plazo de recuperación y riesgos. Definí si corresponde avanzar, descartar o pedir más datos.',
        ],
        'decision' => [
            'label' => 'Toma de decisiones',
            'prompt' => 'Precisá la decisión pendiente, las alternativas y los criterios para compararlas. Revisá argumentos a favor y en contra, desacuerdos y quién tiene la decisión final.',
        ],
        'retrospective' => [
            'label' => 'Retrospectiva de equipo',
            'prompt' => 'Revisá qué funcionó, qué dificultó el trabajo y por qué. Elegí una mejora concreta, quién la impulsará y cómo se evaluará en la próxima revisión.',
        ],
    ],

];
