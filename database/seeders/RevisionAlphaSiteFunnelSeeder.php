<?php

namespace Database\Seeders;

use App\Models\Automation;
use App\Models\Module;
use App\Models\Team;
use App\Services\AssistantAutomationRunner;
use App\Services\AutomationFlowGraphSyncer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Public conversational funnel for Revision Alpha: invoices, hosting, support, project.
 *
 *   php artisan db:seed --class=RevisionAlphaSiteFunnelSeeder
 */
class RevisionAlphaSiteFunnelSeeder extends Seeder
{
    public const FUNNEL_SLUG = 'revision-alpha';

    public const EMAIL_ACTION_SLUG = 'enviar-resumen-revision-alpha';

    public function run(): void
    {
        $team = $this->resolveTeam();

        if (! $team)
        {
            $this->command?->error('REVISION ALPHA team not found.');

            return;
        }

        Module::firstOrCreate(
            ['key' => 'automations'],
            [
                'name' => 'Automations',
                'icon' => 'robot',
                'description' => 'Omnichannel assistant flows',
                'is_core' => false,
                'group' => 'automation',
                'order' => 4,
                'status' => 1,
            ],
        );
        $team->enableModule('automations');

        $emailAction = Automation::query()->updateOrCreate(
            [
                'team_id' => $team->id,
                'slug' => self::EMAIL_ACTION_SLUG,
            ],
            [
                'name' => 'Enviar resumen de Revision Alpha',
                'kind' => 'action',
                'is_active' => true,
                'entry_prompt_key' => null,
                'channels' => Automation::normalizeChannels([
                    'humano' => true,
                    'whatsapp' => false,
                    'chat' => true,
                    'email' => true,
                    'api' => true,
                ]),
                'settings' => [
                    'action_type' => AssistantAutomationRunner::ACTION_TYPE_SEND_FUNNEL_SUMMARY_EMAIL,
                    'description' => 'Envía el resumen de la charla del sitio al cliente que la completó.',
                ],
            ],
        );

        $funnel = Automation::query()->updateOrCreate(
            [
                'team_id' => $team->id,
                'slug' => self::FUNNEL_SLUG,
            ],
            [
                'name' => 'Revision Alpha',
                'kind' => 'funnel',
                'is_active' => true,
                'entry_prompt_key' => null,
                'channels' => Automation::normalizeChannels([
                    'humano' => true,
                    'whatsapp' => false,
                    'chat' => true,
                    'email' => false,
                    'api' => true,
                ]),
                'settings' => [
                    'welcome_message' => 'Hola, ¿en qué podemos ayudarte?',
                    'description' => 'Entrada del sitio: facturas, hosting y correos, soporte o un proyecto.',
                    'entry_aliases' => ['revision alpha', 'sitio', 'hola'],
                ],
            ],
        );

        app(AutomationFlowGraphSyncer::class)->sync($funnel, $this->graph($emailAction->id));

        $this->command?->info("Revision Alpha funnel seeded for team {$team->id} ({$team->name}).");
    }

    private function resolveTeam(): ?Team
    {
        if ($env = env('REVISION_ALPHA_TEAM_ID'))
        {
            return Team::query()->find((int) $env);
        }

        $operator = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        return Team::query()
            ->where('name', "REVISION ALPHA's Team")
            ->orWhere('name', $operator, '%revision alpha%')
            ->orderBy('id')
            ->first();
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function graph(int $emailActionId): array
    {
        return [
            'nodes' => [
                [
                    'client_id' => '1',
                    'key' => 'inicio',
                    'label' => 'Inicio',
                    'instruction' => 'Saludo abierto del sitio. Preguntá en qué podemos ayudar. Los caminos son facturas y pagos, hosting y correos, soporte, o contar un proyecto. No pidas la contraseña. El acceso a la cuenta se hace con el enlace que el sitio envía al email.',
                    'is_entry' => true,
                    'position_x' => 40,
                    'position_y' => 240,
                    'outputs' => [
                        ['id' => 'output_1', 'reply_type' => 'choice', 'match_value' => 'facturas', 'label' => 'Facturas y pagos'],
                        ['id' => 'output_2', 'reply_type' => 'choice', 'match_value' => 'hosting', 'label' => 'Hosting y correos'],
                        ['id' => 'output_3', 'reply_type' => 'choice', 'match_value' => 'soporte', 'label' => 'Soporte'],
                        ['id' => 'output_4', 'reply_type' => 'choice', 'match_value' => 'proyecto', 'label' => 'Un proyecto'],
                        ['id' => 'output_5', 'reply_type' => 'fallback', 'match_value' => null, 'label' => 'Otra cosa'],
                    ],
                ],
                [
                    'client_id' => '2',
                    'key' => 'facturas',
                    'label' => 'Facturas y pagos',
                    'instruction' => 'Si no inició sesión, pedí el email de la cuenta para el enlace de acceso. Si ya inició sesión, las facturas, pagos y suscripciones salen de la cuenta real. No inventes importes ni números de factura.',
                    'is_entry' => false,
                    'position_x' => 420,
                    'position_y' => 20,
                    'outputs' => [
                        ['id' => 'output_1', 'reply_type' => 'free_text', 'match_value' => null, 'label' => 'Listo'],
                    ],
                ],
                [
                    'client_id' => '3',
                    'key' => 'hosting',
                    'label' => 'Hosting y correos',
                    'instruction' => 'Consultá hosting, DNS, webmail, casillas o un cambio de clave solo con la cuenta real. No inventes URL, usuario ni contraseña. Si no inició sesión, pedí el email de la cuenta.',
                    'is_entry' => false,
                    'position_x' => 420,
                    'position_y' => 180,
                    'outputs' => [
                        ['id' => 'output_1', 'reply_type' => 'free_text', 'match_value' => null, 'label' => 'Listo'],
                    ],
                ],
                [
                    'client_id' => '4',
                    'key' => 'soporte',
                    'label' => 'Soporte',
                    'instruction' => 'Anotá el problema, el dominio o el servicio, y qué necesita que pase. Si hace falta la cuenta, pedí el email para el enlace de acceso. No pidas la contraseña.',
                    'is_entry' => false,
                    'position_x' => 420,
                    'position_y' => 340,
                    'outputs' => [
                        ['id' => 'output_1', 'reply_type' => 'free_text', 'match_value' => null, 'label' => 'Listo'],
                    ],
                ],
                [
                    'client_id' => '5',
                    'key' => 'proyecto',
                    'label' => 'Proyecto',
                    'instruction' => 'Escuchá el proyecto o el problema de la empresa. Ayudá a elegir entre hosting y VPS sin inventar precios. Una pregunta por vez.',
                    'is_entry' => false,
                    'position_x' => 420,
                    'position_y' => 500,
                    'outputs' => [
                        ['id' => 'output_1', 'reply_type' => 'free_text', 'match_value' => null, 'label' => 'Listo'],
                    ],
                ],
                [
                    'client_id' => '6',
                    'key' => 'cierre',
                    'label' => 'Cierre',
                    'instruction' => 'Resumí en bullets lo que pidió y el siguiente paso real (enlace de acceso, factura, hosting o el proyecto). Ofrecé enviar ese resumen por email.',
                    'is_entry' => false,
                    'position_x' => 820,
                    'position_y' => 240,
                    'outputs' => [
                        [
                            'id' => 'output_1',
                            'reply_type' => 'choice',
                            'match_value' => 'email',
                            'label' => 'Enviar resumen por email',
                            'to_automation_id' => $emailActionId,
                        ],
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => '1', 'from_output' => 'output_1', 'to_client_id' => '2'],
                ['from_client_id' => '1', 'from_output' => 'output_2', 'to_client_id' => '3'],
                ['from_client_id' => '1', 'from_output' => 'output_3', 'to_client_id' => '4'],
                ['from_client_id' => '1', 'from_output' => 'output_4', 'to_client_id' => '5'],
                ['from_client_id' => '1', 'from_output' => 'output_5', 'to_client_id' => '6'],
                ['from_client_id' => '2', 'from_output' => 'output_1', 'to_client_id' => '6'],
                ['from_client_id' => '3', 'from_output' => 'output_1', 'to_client_id' => '6'],
                ['from_client_id' => '4', 'from_output' => 'output_1', 'to_client_id' => '6'],
                ['from_client_id' => '5', 'from_output' => 'output_1', 'to_client_id' => '6'],
                [
                    'from_client_id' => '6',
                    'from_output' => 'output_1',
                    'to_client_id' => null,
                    'to_automation_id' => $emailActionId,
                ],
            ],
        ];
    }
}
