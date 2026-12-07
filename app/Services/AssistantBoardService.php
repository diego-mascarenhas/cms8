<?php

namespace App\Services;

use App\Models\Prompt;
use App\Models\Team;

/**
 * Groups the current team's prompts into the three lanes the assistant actually uses.
 */
class AssistantBoardService
{
    /**
     * @return array{
     *     estimator: list<array{section_key: string, title: string, detail: string, prompt: ?Prompt}>,
     *     lanes: list<array{key: string, title: string, detail: string, prompts: list<Prompt>}>
     * }
     */
    public function forTeam(Team $team): array
    {
        $prompts = Prompt::forTeam($team->id)
            ->with('module')
            ->orderBy('order')
            ->orderBy('section_label')
            ->get();

        $byKey = $prompts->keyBy('section_key');

        $estimator = [
            [
                'section_key' => 'budget_chat',
                'title' => 'Chat de necesidad',
                'detail' => 'Una pregunta por turno. Devuelve el pedido acumulado en JSON.',
                'prompt' => $byKey->get('budget_chat'),
            ],
            [
                'section_key' => 'budget_spec',
                'title' => 'Especificación de alcance',
                'detail' => 'Convierte ese pedido en labores, horas, tokens y precio.',
                'prompt' => $byKey->get('budget_spec'),
            ],
        ];

        $lanes = [
            [
                'key' => 'public',
                'title' => 'Entrada pública',
                'detail' => 'El sitio manda el mensaje a la misma API. El prompt de entrada del equipo elige el camino.',
                'keys' => ['assistant_catalogo', 'assistant_presupuesto', 'assistant_embudo', 'web_revision'],
            ],
            [
                'key' => 'agent',
                'title' => 'Agente del equipo',
                'detail' => 'Un solo agente en /agent. Estas claves cambian la instrucción, no el asistente.',
                'keys' => [
                    'general',
                    'assistant_citas',
                    'assistant_contactos',
                    'assistant_oportunidades',
                    'assistant_tareas',
                    'assistant_hosting',
                    'assistant_campanas',
                    'collections',
                    'primer_contacto',
                    'seguimiento',
                    'alta',
                ],
            ],
            [
                'key' => 'writers',
                'title' => 'Textos del módulo',
                'detail' => 'No abren un chat. Redactan una nota, un email o un mensaje cuando el módulo se lo pide.',
                'keys' => ['notes', 'email', 'description', 'message'],
            ],
        ];

        $used = array_merge(
            ['budget_chat', 'budget_spec'],
            ...array_column($lanes, 'keys'),
        );

        $built = [];
        foreach ($lanes as $lane)
        {
            $built[] = [
                'key' => $lane['key'],
                'title' => $lane['title'],
                'detail' => $lane['detail'],
                'prompts' => $prompts
                    ->filter(fn (Prompt $prompt): bool => in_array($prompt->section_key, $lane['keys'], true))
                    ->values()
                    ->all(),
            ];
        }

        $other = $prompts
            ->reject(fn (Prompt $prompt): bool => in_array($prompt->section_key, $used, true))
            ->values()
            ->all();

        if ($other !== [])
        {
            $built[] = [
                'key' => 'other',
                'title' => 'Otras claves de este equipo',
                'detail' => 'Siguen en la biblioteca. No son la entrada de un sitio ni el presupuesto de Estimator.',
                'prompts' => $other,
            ];
        }

        return [
            'estimator' => $estimator,
            'lanes' => $built,
        ];
    }
}
