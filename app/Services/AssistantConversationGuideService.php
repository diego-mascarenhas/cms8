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
     * @return array{title: string, copy: string, flow_routing_key: string|null, items: list<array{label: string, message: string}>, placeholders: list<string>}
     */
    public function forTeam(?int $teamId, ?string $flowRoutingKey = null, ?string $teamName = null): array
    {
        $title = trim((string) $teamName);
        if ($title === '')
        {
            $title = 'Tu negocio';
        }

        $key = $flowRoutingKey !== null ? trim($flowRoutingKey) : '';
        if ($key !== '' && $teamId !== null)
        {
            return $this->flowGuide($teamId, $key, $title);
        }

        return $this->rootGuide($teamId, $title);
    }

    /**
     * @return array{title: string, copy: string, flow_routing_key: string|null, items: list<array{label: string, message: string}>, placeholders: list<string>}
     */
    private function rootGuide(?int $teamId, string $teamName): array
    {
        $items = $this->promptSuggestions($teamId, null, 6);
        if ($items === [])
        {
            $items = [
                ['label' => 'Pedí tu estado de cuenta', 'message' => 'Quiero ver el estado de cuenta'],
                ['label' => 'Gestioná tus servicios', 'message' => 'Quiero gestionar mis servicios'],
                ['label' => 'Consultá la audiencia', 'message' => 'Quiero consultar la audiencia'],
                ['label' => 'Hacé un seguimiento', 'message' => 'Quiero hacer un seguimiento'],
                ['label' => 'Consultanos lo que necesites', 'message' => 'Necesito ayuda'],
            ];
        }

        return [
            'title' => $teamName,
            'copy' => 'Podés decirlo con tus palabras.',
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
            'assistant_tareas' => [
                'Ej.: creá una tarea para llamar a Acme mañana',
                'Ej.: ¿qué tareas tengo pendientes hoy?',
                'Ej.: marcá como hecha la tarea de seguimiento',
            ],
            'assistant_campanas' => [
                'Ej.: ¿cómo viene la campaña de abril?',
                'Ej.: pausá la campaña de reactivación',
                'Ej.: mostrame el rendimiento del último envío',
            ],
            'assistant_hosting' => [
                'Ej.: ¿cómo está el hosting de acme.com?',
                'Ej.: renovamos el plan de hosting de Acme',
                'Ej.: revisá el uso de disco del servidor',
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
                'Ej.: quiero ver cómo viene la facturación de este mes',
                'Ej.: ¿cómo están mis servicios este mes?',
                'Ej.: mostrame la audiencia activa',
                'Ej.: armá un seguimiento para este lead',
                'Ej.: necesito ayuda con un cliente',
            ],
        };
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
