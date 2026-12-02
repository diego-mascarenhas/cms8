<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Opportunity;
use App\Models\Post;
use App\Models\Product;
use App\Models\Prompt;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class AuthorizationMatrixService
{
    public function __construct(
        private AssistantToolAuthorizationService $toolAuth,
        private AssistantToolsService $tools,
    ) {}

    /**
     * Excel-style authorization matrix for the current team.
     *
     * @return array{
     *     team: array{id: int, name: string},
     *     legend: array{surfaces: list<array{key: string, title: string, body: string}>, rule_types: list<array{key: string, title: string, body: string}>},
     *     policy_columns: list<array{key: string, label: string, ability: string, model: string, applies: string}>,
     *     tool_columns: list<array{name: string, group: string, group_label: string, rule: string, ability: ?string, model: ?string, surfaces: array<string, string>}>,
     *     users: list<array<string, mixed>>
     * }
     */
    public function forTeam(Team $team): array
    {
        $definedNames = array_values(array_map(
            fn (array $def) => (string) $def['name'],
            $this->tools->getDefinitions(),
        ));

        $toolColumns = $this->toolAuth->toolRuleCatalog($definedNames);
        $policyColumns = $this->policyColumns();
        $users = $this->teamUsers($team)->map(
            fn (User $user) => $this->rowForUser($user, $team, $policyColumns, $toolColumns, $definedNames),
        )->values()->all();

        return [
            'team' => [
                'id' => (int) $team->id,
                'name' => (string) $team->name,
            ],
            'legend' => $this->legend(),
            'policy_columns' => $policyColumns,
            'tool_columns' => $toolColumns,
            'users' => $users,
        ];
    }

    /**
     * @return list<array{key: string, label: string, ability: string, model: string, applies: string}>
     */
    private function policyColumns(): array
    {
        $items = [
            ['key' => 'contact.viewAny', 'label' => 'Contactos · ver', 'ability' => 'viewAny', 'model' => Contact::class],
            ['key' => 'contact.create', 'label' => 'Contactos · crear', 'ability' => 'create', 'model' => Contact::class],
            ['key' => 'contact.update', 'label' => 'Contactos · editar', 'ability' => 'update', 'model' => Contact::class],
            ['key' => 'enterprise.viewAny', 'label' => 'Clientes · ver', 'ability' => 'viewAny', 'model' => Enterprise::class],
            ['key' => 'calendar.viewAny', 'label' => 'Agenda · ver', 'ability' => 'viewAny', 'model' => CalendarEvent::class],
            ['key' => 'calendar.create', 'label' => 'Agenda · crear', 'ability' => 'create', 'model' => CalendarEvent::class],
            ['key' => 'ticket.viewAny', 'label' => 'Tickets · ver', 'ability' => 'viewAny', 'model' => Ticket::class],
            ['key' => 'ticket.create', 'label' => 'Tickets · crear', 'ability' => 'create', 'model' => Ticket::class],
            ['key' => 'opportunity.viewAny', 'label' => 'Oportunidades · ver', 'ability' => 'viewAny', 'model' => Opportunity::class],
            ['key' => 'opportunity.create', 'label' => 'Oportunidades · crear', 'ability' => 'create', 'model' => Opportunity::class],
            ['key' => 'product.viewAny', 'label' => 'Productos · ver', 'ability' => 'viewAny', 'model' => Product::class],
            ['key' => 'post.create', 'label' => 'CMS · crear', 'ability' => 'create', 'model' => Post::class],
            ['key' => 'post.update', 'label' => 'CMS · editar', 'ability' => 'update', 'model' => Post::class],
            ['key' => 'prompt.viewAny', 'label' => 'Prompts · ver', 'ability' => 'viewAny', 'model' => Prompt::class],
            ['key' => 'prompt.create', 'label' => 'Prompts · crear', 'ability' => 'create', 'model' => Prompt::class],
            ['key' => 'invoice.viewAny', 'label' => 'Facturas · ver', 'ability' => 'viewAny', 'model' => Invoice::class],
            ['key' => 'gate.billing', 'label' => 'Gate billing', 'ability' => 'access-billing-modules', 'model' => 'gate'],
            ['key' => 'gate.infrastructure', 'label' => 'Gate infra', 'ability' => 'access-infrastructure-modules', 'model' => 'gate'],
        ];

        return array_map(function (array $item): array
        {
            $modelLabel = $item['model'] === 'gate'
                ? 'Gate'
                : class_basename($item['model']);

            return [
                'key' => $item['key'],
                'label' => $item['label'],
                'ability' => $item['ability'],
                'model' => $modelLabel,
                'applies' => 'Misma evaluación en backend (session) y API Sanctum tras fijar currentTeam. Las tools del assistant que mapean a esta ability heredan el resultado.',
            ];
        }, $items);
    }

    /**
     * @return array{surfaces: list<array{key: string, title: string, body: string}>, rule_types: list<array{key: string, title: string, body: string}>}
     */
    private function legend(): array
    {
        return [
            'surfaces' => [
                [
                    'key' => 'staff_backend_api',
                    'title' => 'Backend + API usuario',
                    'body' => 'cms8 web (session) y /api/assistant/* (Sanctum): mismas policies/Gates con currentTeam. AssistantToolAuthorizationService.denyReasonForTool(..., whatsappInboundCustomer=false).',
                ],
                [
                    'key' => 'whatsapp_customer',
                    'title' => 'WhatsApp cliente inbound',
                    'body' => 'Hilo comprador/contacto sin login Humano: allowlist WHATSAPP_INBOUND_CUSTOMER_TOOLS + carrito/CMS; no usa Spatie del comprador.',
                ],
                [
                    'key' => 'catalog_flow',
                    'title' => 'Flujo catálogo / embudo',
                    'body' => 'routingKey assistant_catalogo|assistant_embudo: exposedToolNames reduce schemas al allowlist de ventas (y contactos en embudo).',
                ],
                [
                    'key' => 'team_token',
                    'title' => 'API team token',
                    'body' => '/api/team/assistant/chat usa el actor delegado del equipo; mismas reglas de tools una vez resuelto el User + team.',
                ],
            ],
            'rule_types' => [
                [
                    'key' => 'policy',
                    'title' => 'Policy Laravel',
                    'body' => 'TOOL_POLICY → Gate::forUser($user)->allows(ability, model). Roles Spatie + pivot Jetstream + before() admin/root.',
                ],
                [
                    'key' => 'staff_crm',
                    'title' => 'Staff CRM',
                    'body' => 'hasFullAssistantToolAccess: admin/root, pivot admin/editor/collaborator, o Contact viewAny+create.',
                ],
                [
                    'key' => 'always',
                    'title' => 'Siempre',
                    'body' => 'Perfil, commit_assistant_flow, send_whatsapp_message.',
                ],
                [
                    'key' => 'whatsapp_cart',
                    'title' => 'Carrito WhatsApp',
                    'body' => 'Herramientas de venta abiertas sin ProductPolicy de cliente.',
                ],
            ],
        ];
    }

    /**
     * @return Collection<int, User>
     */
    private function teamUsers(Team $team): Collection
    {
        $members = $team->users()->with('roles')->get();

        $owner = User::query()->with('roles')->find($team->user_id);
        if ($owner !== null && ! $members->contains('id', $owner->id))
        {
            $members->prepend($owner);
        }

        return $members->unique('id')->sortBy(fn (User $user) => mb_strtolower((string) $user->name))->values();
    }

    /**
     * @param  list<array{key: string, label: string, ability: string, model: string, applies: string}>  $policyColumns
     * @param  list<array{name: string, group: string, group_label: string, rule: string, ability: ?string, model: ?string, surfaces: array<string, string>}>  $toolColumns
     * @param  list<string>  $definedNames
     * @return array<string, mixed>
     */
    private function rowForUser(
        User $user,
        Team $team,
        array $policyColumns,
        array $toolColumns,
        array $definedNames,
    ): array {
        $teamId = (int) $team->id;
        $this->toolAuth->prepareTeamContext($user, $teamId);

        $membership = $user->relationLoaded('teams')
            ? $user->teams->firstWhere('id', $teamId)
            : null;
        $membership ??= $user->teams()->where('teams.id', $teamId)->first();
        $pivotRole = $membership?->pivot?->role
            ?? $membership?->membership?->role;

        $policies = [];
        foreach ($policyColumns as $column)
        {
            $policies[$column['key']] = $this->evaluatePolicyCell($user, $team, $column);
        }

        $toolsStaff = [];
        $toolsWhatsapp = [];
        foreach ($toolColumns as $column)
        {
            $name = $column['name'];
            $denyStaff = $this->toolAuth->denyReasonForTool($name, $user, $teamId, false);
            $denyWa = $this->toolAuth->denyReasonForTool($name, $user, $teamId, true);
            $toolsStaff[$name] = [
                'allowed' => $denyStaff === null,
                'deny_reason' => $denyStaff,
            ];
            $toolsWhatsapp[$name] = [
                'allowed' => $denyWa === null,
                'deny_reason' => $denyWa,
            ];
        }

        $exposedCatalog = $this->toolAuth->exposedToolNames(
            $definedNames,
            $user,
            $teamId,
            true,
            'products:assistant_catalogo',
            false,
        );
        $toolsCatalog = [];
        foreach ($toolColumns as $column)
        {
            $name = $column['name'];
            $toolsCatalog[$name] = [
                'allowed' => in_array($name, $exposedCatalog, true),
                'deny_reason' => in_array($name, $exposedCatalog, true)
                    ? null
                    : 'Omitida en flujo catálogo (exposedToolNames).',
            ];
        }

        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'spatie_roles' => $user->getRoleNames()->values()->all(),
            'team_pivot_role' => is_string($pivotRole) ? $pivotRole : null,
            'is_owner' => (int) $team->user_id === (int) $user->id,
            'has_full_tool_access' => $this->toolAuth->hasFullAssistantToolAccess($user, $teamId),
            'uses_customer_prompts' => $this->toolAuth->usesCustomerAssistantPrompts($user, $teamId),
            'policies' => $policies,
            'tools_staff' => $toolsStaff,
            'tools_whatsapp_customer' => $toolsWhatsapp,
            'tools_catalog' => $toolsCatalog,
        ];
    }

    /**
     * @param  array{key: string, label: string, ability: string, model: string, applies: string}  $column
     * @return array{allowed: bool, applies_via: string}
     */
    private function evaluatePolicyCell(User $user, Team $team, array $column): array
    {
        $ability = $column['ability'];

        if ($column['model'] === 'Gate')
        {
            $allowed = Gate::forUser($user)->allows($ability);

            return [
                'allowed' => $allowed,
                'applies_via' => 'Gate::define('.$ability.') — menú/backend y cualquier can() API.',
            ];
        }

        $modelMap = [
            'Contact' => Contact::class,
            'Enterprise' => Enterprise::class,
            'CalendarEvent' => CalendarEvent::class,
            'Ticket' => Ticket::class,
            'Opportunity' => Opportunity::class,
            'Product' => Product::class,
            'Post' => Post::class,
            'Prompt' => Prompt::class,
            'Invoice' => Invoice::class,
        ];
        $modelClass = $modelMap[$column['model']] ?? null;
        if ($modelClass === null)
        {
            return ['allowed' => false, 'applies_via' => 'Modelo desconocido'];
        }

        if ($ability === 'update')
        {
            if ($modelClass === Contact::class)
            {
                $probe = new Contact(['team_id' => $team->id]);
                $allowed = Gate::forUser($user)->allows('update', $probe);
            } elseif ($modelClass === Post::class)
            {
                $probe = new Post(['team_id' => $team->id]);
                $allowed = Gate::forUser($user)->allows('update', $probe);
            } else
            {
                $allowed = Gate::forUser($user)->allows($ability, $modelClass);
            }
        } else
        {
            $allowed = Gate::forUser($user)->allows($ability, $modelClass);
        }

        return [
            'allowed' => $allowed,
            'applies_via' => class_basename($modelClass).'Policy::'.$ability.' (backend + API + tools mapeadas).',
        ];
    }
}
