<?php

namespace App\Services;

use App\Models\Prompt;
use App\Models\Team;

/**
 * Sidebar suggestions for the admin/agent chat, keyed by the active tool-flow routing key.
 */
class AssistantConversationGuideService
{
    public function __construct(
        protected AssistantPromptCatalog $catalog,
    ) {}

    /**
     * Opening line of the team assistant. Same sentence as the Axis agent chat.
     */
    public function welcomeMessage(): string
    {
        return 'Hola. Soy el asistente del equipo. Pedime lo que necesitás con tus palabras: leads, finanzas, un mensaje, una factura, un pedido, publicidad…';
    }

    /**
     * @return array{title: string, copy: string, flow_routing_key: string|null, items: list<array{label: string, message: string}>, placeholders: list<string>}
     */
    public function forTeam(?int $teamId, ?string $flowRoutingKey = null, ?string $teamName = null, ?string $nextExample = null): array
    {
        $title = trim((string) $teamName);
        if ($title === '')
        {
            $title = 'Tu negocio';
        }

        $key = $flowRoutingKey !== null ? trim($flowRoutingKey) : '';
        $guide = $key !== '' && $teamId !== null
            ? $this->flowGuide($teamId, $key, $title)
            : $this->rootGuide($teamId, $title);

        $example = is_string($nextExample) ? trim($nextExample) : '';
        if ($example !== '')
        {
            $guide['placeholders'] = array_values(array_unique([$example, ...$guide['placeholders']]));
        }

        return $guide;
    }

    /**
     * First suggested step in an assistant reply, as a composer example.
     */
    public function exampleFromAssistantReply(string $content): ?string
    {
        $content = trim($content);
        if ($content === '')
        {
            return null;
        }

        foreach (preg_split("/\r\n|\n|\r/", $content) ?: [] as $line)
        {
            $line = trim((string) $line);
            if (! preg_match('/^(?:[-*]|\d+\.)\s+(.+)$/u', $line, $matches))
            {
                continue;
            }

            $action = trim((string) preg_replace('/[*_]+/u', '', $matches[1]));
            if ($action === '')
            {
                continue;
            }

            $first = mb_substr($action, 0, 1);
            $rest = mb_substr($action, 1);

            return 'Ej.: '.mb_strtolower($first).$rest;
        }

        return null;
    }

    /**
     * @return array{title: string, copy: string, flow_routing_key: string|null, items: list<array{label: string, message: string}>, placeholders: list<string>}
     */
    private function rootGuide(?int $teamId, string $teamName): array
    {
        $items = $this->dailyWorkItems();

        return [
            'title' => $teamName,
            'copy' => 'La operativa del día, en una frase.',
            'flow_routing_key' => null,
            'items' => $items,
            'placeholders' => $this->placeholdersFor(null),
        ];
    }

    /**
     * @return array{title: string, copy: string, flow_routing_key: string|null, items: list<array{label: string, message: string}>, placeholders: list<string>}
     */
    private function flowGuide(int $teamId, string $routingKey, string $teamName): array
    {
        $prompt = Prompt::findByRoutingKey($routingKey, $teamId);
        $label = $prompt?->section_label ? trim((string) $prompt->section_label) : $routingKey;
        $items = $this->promptSuggestions($teamId, $routingKey, 5);
        $items[] = [
            'label' => 'Cambiar de tema',
            'message' => 'Quiero cambiar de tema',
        ];

        return [
            'title' => $label !== '' ? $label : $teamName,
            // helper_text is editor/LLM documentation — never dump it in the sidebar.
            'copy' => 'Podés decirlo con tus palabras.',
            'flow_routing_key' => $routingKey,
            'items' => $items,
            'placeholders' => $this->placeholdersFor($routingKey),
        ];
    }

    /**
     * Static composer examples for the active flow (no AI).
     *
     * @return list<string>
     */
    public function placeholdersFor(?string $routingKey): array
    {
        $section = '';
        if (is_string($routingKey) && trim($routingKey) !== '')
        {
            $parts = explode(':', trim($routingKey), 2);
            $section = $parts[1] ?? $parts[0];
        }

        return match ($section)
        {
            'assistant_citas', 'citas_y_ventas' => [
                'Ej.: agendá una reunión con Acme para el jueves',
                'Ej.: ¿qué citas tengo esta semana?',
                'Ej.: reprogramá la visita de mañana a las 16',
            ],
            'assistant_catalogo' => [
                'Ej.: mostrame el catálogo de productos',
                'Ej.: ¿qué le podemos ofrecer a Acme?',
                'Ej.: armá el pedido del cliente con el filtro de aire',
            ],
            'assistant_presupuesto' => [
                'Ej.: armá un presupuesto para hosting anual',
                'Ej.: ¿cómo viene el presupuesto de Acme?',
                'Ej.: enviá el presupuesto pendiente al cliente',
            ],
            'assistant_embudo' => [
                'Ej.: ¿en qué etapa está el lead de Acme?',
                'Ej.: mové este contacto a negociación',
                'Ej.: mostrame el embudo de esta semana',
            ],
            'collections' => [
                'Ej.: ¿quiénes tienen facturas vencidas?',
                'Ej.: recordale el pago a Acme',
                'Ej.: quiero ver el estado de cuenta de este mes',
            ],
            'assistant_contactos' => [
                'Ej.: buscá el contacto de María Pérez',
                'Ej.: agregá un contacto nuevo para Acme',
                'Ej.: ¿quién es el responsable de este cliente?',
            ],
            'assistant_oportunidades' => [
                'Ej.: creá una oportunidad para Acme por el rediseño web',
                'Ej.: cargá un deal de María Pérez en propuesta',
                'Ej.: nueva oportunidad de hosting anual para Toro Logística',
            ],
            'assistant_tareas' => [
                'Ej.: creá una tarea para llamar a Acme mañana',
                'Ej.: ¿qué tareas tengo pendientes hoy?',
                'Ej.: marcá como hecha la tarea de seguimiento',
            ],
            'assistant_campanas' => [
                'Ej.: listá las campañas activas del equipo',
                'Ej.: creá un newsletter para la categoría Clientes',
                'Ej.: pausá el envío de la campaña de reactivación',
                'Ej.: listá las plantillas de email y activá la de bienvenida',
                'Ej.: ¿quiénes están en List60 para contactar hoy?',
                'Ej.: mostrame el rendimiento del último envío',
            ],
            'assistant_hosting' => [
                'Ej.: ¿qué suscripciones de hosting tiene Acme?',
                'Ej.: mostrame los planes disponibles para acme.com',
                'Ej.: pasá acme.com al plan Business anual',
                'Ej.: ¿cómo está el hosting de acme.com?',
                'Ej.: revisá el uso de disco del servidor',
            ],
            'assistant_tickets', 'tickets' => [
                'Ej.: ¿qué tickets tengo abiertos?',
                'Ej.: buscá el ticket de la campaña que no envía',
                'Ej.: mostrame el detalle del ticket 128',
                'Ej.: asigname el ticket 128 a María',
                'Ej.: cerrá el ticket 128',
            ],
            'assistant_administracion', 'administracion', 'admin' => [
                'Ej.: ¿cuánto nos deben en facturas impagas?',
                'Ej.: ¿quiénes tienen facturas vencidas?',
                'Ej.: resumen de sentimiento del equipo',
                'Ej.: ¿quiénes quieren comprar?',
                'Ej.: ¿a quiénes no contactamos en 30 días?',
                'Ej.: ¿cuándo me contactó el cliente Ana?',
                'Ej.: listá el hosting de Toro Logística',
                'Ej.: ¿qué tickets están sin asignar?',
                'Ej.: mandale un email a Ana con el recordatorio de pago',
                'Ej.: enviá a Ana el acceso al portal por WhatsApp',
                'Ej.: mandá la cotización del pedido 42 por WhatsApp',
            ],
            'seguimiento', 'primer_contacto', 'alta' => [
                'Ej.: armá un seguimiento para este lead',
                'Ej.: ¿a quiénes tengo que contactar hoy?',
                'Ej.: registrá el último llamado con Acme',
            ],
            'notes' => [
                'Ej.: anotá que pidieron propuesta para mayo',
                'Ej.: resumí las notas de este contacto',
                'Ej.: agregá una nota sobre la reunión de ayer',
            ],
            'email', 'message' => [
                'Ej.: redactá un mail de seguimiento amable',
                'Ej.: armá un mensaje corto para WhatsApp',
                'Ej.: pedí confirmación de la reunión',
            ],
            default => [
                'Ej.: cargá esta factura del proveedor',
                'Ej.: mandale un email a Ana por el saldo',
                'Ej.: resumí la charla con el cliente',
                'Ej.: agendá una cita con Ana mañana a las 15',
                'Ej.: abrí un pedido para Ana con la remera roja talle M',
                'Ej.: hacé un presupuesto para Ana',
                'Ej.: armá el newsletter de este mes',
                'Ej.: mostrame las métricas de Google Ads',
                'Ej.: mostrame los productos del catálogo',
                'Ej.: pasame el informe de finanzas del mes',
                'Ej.: mostrame los leads y los que están en seguimiento',
            ],
        };
    }

    /**
     * @return list<array{label: string, message: string}>
     */
    private function dailyWorkItems(): array
    {
        return [
            ['label' => 'Cargar una factura', 'message' => 'Quiero cargar una factura de un proveedor'],
            ['label' => 'Mostrar productos', 'message' => 'Mostrame los productos del catálogo'],
            ['label' => 'Informe de finanzas', 'message' => 'Pasame el informe de finanzas: facturas impagas, vencidas y cómo cierra el mes'],
            ['label' => 'Leads y seguimiento', 'message' => 'Mostrame los leads y los que están en seguimiento, con su estado emocional y su intención'],
            ['label' => 'Escribirle a un cliente', 'message' => 'Quiero mandarle un email o un WhatsApp a un cliente'],
            ['label' => 'Resumir una charla', 'message' => 'Resumí la charla con un cliente'],
            ['label' => 'Agendar cita o actividad', 'message' => 'Agendá una cita y registrá la actividad con un cliente'],
            ['label' => 'Abrir un pedido', 'message' => 'Abrí un pedido para un cliente y sumale un producto con su variante'],
            ['label' => 'Hacer un presupuesto', 'message' => 'Quiero hacer un presupuesto para un cliente'],
            ['label' => 'Armar un newsletter', 'message' => 'Quiero crear un newsletter'],
            ['label' => 'Publicidad y métricas', 'message' => 'Quiero crear una publicidad en Google Ads y ver las métricas'],
        ];
    }

    /**
     * @return list<array{label: string, message: string}>
     */
    private function promptSuggestions(?int $teamId, ?string $excludeRoutingKey, int $limit): array
    {
        if ($teamId === null || $teamId <= 0)
        {
            return [];
        }

        $team = Team::query()->find($teamId);
        if ($team === null)
        {
            return [];
        }

        $prompts = Prompt::forTeam($teamId)
            ->active()
            ->with('module')
            ->where('section_key', '!=', 'general')
            ->orderBy('order')
            ->orderBy('section_label')
            ->get();

        $ranked = $prompts
            ->map(function (Prompt $prompt): array
            {
                $key = $prompt->module
                    ? $prompt->module->key.':'.$prompt->section_key
                    : $prompt->section_key;
                $audience = $this->catalog->audienceFor($key, (string) $prompt->section_key);

                return [
                    'key' => $key,
                    'label' => trim((string) $prompt->section_label),
                    'audience_rank' => $this->catalog->audienceRank($key, (string) $prompt->section_key),
                    'audience' => $audience,
                ];
            })
            ->filter(fn (array $row): bool => $row['label'] !== '')
            ->filter(fn (array $row): bool => $excludeRoutingKey === null || $row['key'] !== $excludeRoutingKey)
            ->sortBy([
                fn (array $row): int => $row['audience'] === 'team' ? 0 : 1,
                fn (array $row): int => $row['audience_rank'],
            ])
            ->values()
            ->take($limit);

        return $ranked
            ->map(fn (array $row): array => [
                'label' => $row['label'],
                'message' => 'Quiero '.$row['label'],
            ])
            ->values()
            ->all();
    }
}
