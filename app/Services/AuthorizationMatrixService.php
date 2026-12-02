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
use Illuminate\Support\Facades\Gate;

class AuthorizationMatrixService
{
    public const USER_SEARCH_LIMIT = 10;

    /** @var list<string>|null */
    private ?array $definedToolNames = null;

    /** @var list<string>|null */
    private ?array $catalogAllowlist = null;

    /** @var array<string, array{allowed: bool, deny_reason: ?string}>|null */
    private ?array $staticWhatsappCells = null;

    /** @var array<string, array{allowed: bool, deny_reason: ?string}>|null */
    private ?array $staticCatalogCells = null;

    /**
     * @var array<string, array{
     *     has_full_tool_access: bool,
     *     uses_customer_prompts: bool,
     *     policies: array<string, array{allowed: bool, applies_via: string}>,
     *     tools_staff: array<string, array{allowed: bool, deny_reason: ?string}>
     * }>
     */
    private array $profileCache = [];

    /**
     * Policy-mapped tools that are also on the WhatsApp inbound customer allowlist.
     *
     * @var list<string>
     */
    private const WHATSAPP_INBOUND_POLICY_TOOLS = [
        'check_calendar_availability',
        'create_calendar_event',
        'list_calendar_events',
        'update_calendar_event',
        'search_contacts',
        'create_contact',
        'update_contact',
        'get_contact_detail',
        'list_contact_categories',
        'list_contact_statuses',
        'get_contact_categories',
        'assign_contact_to_category',
    ];

    public function __construct(
        private AssistantToolAuthorizationService $toolAuth,
        private AssistantToolsService $tools,
    ) {}

    /**
     * Excel-style authorization matrix: one row per role profile, or a searched user.
     *
     * @param  'policies'|'tools_staff'|'tools_whatsapp'|'tools_catalog'|'legend'|'all'  $mode
     * @return array{
     *     team: array{id: int, name: string},
     *     legend: array{surfaces: list<array{key: string, title: string, body: string}>, rule_types: list<array{key: string, title: string, body: string}>},
     *     policy_columns: list<array{key: string, label: string, ability: string, model: string, applies: string}>,
     *     tool_columns: list<array{name: string, group: string, group_label: string, rule: string, ability: ?string, model: ?string, surfaces: array<string, string>}>,
     *     users: list<array<string, mixed>>,
     *     meta: array{scope: string, q: string, role_count: int, user_matches: int}
     * }
     */
    public function forTeam(
        Team $team,
        string $mode = 'policies',
        string $search = '',
    ): array {
        $this->profileCache = [];
        $mode = $this->normalizeMode($mode);
        $search = trim($search);
        $scope = $search !== '' ? 'user' : 'roles';

        $needsTools = in_array($mode, ['tools_staff', 'tools_whatsapp', 'tools_catalog', 'legend', 'all'], true);
        $needsPolicies = in_array($mode, ['policies', 'all'], true);
        $needsUserToolCells = in_array($mode, ['tools_staff', 'tools_whatsapp', 'tools_catalog', 'all'], true);

        $toolColumns = $needsTools
            ? $this->toolAuth->toolRuleCatalog($this->definedToolNames())
            : [];
        $policyColumns = ($needsPolicies || $mode === 'tools_staff' || $mode === 'all')
            ? $this->policyColumns()
            : [];

        if (in_array($mode, ['tools_whatsapp', 'all'], true))
        {
            $this->staticWhatsappCells = $this->buildStaticWhatsappCells($toolColumns);
        }
        if (in_array($mode, ['tools_catalog', 'all'], true))
        {
            $this->staticCatalogCells = $this->buildStaticCatalogCells($toolColumns);
        }

        if ($scope === 'user')
        {
            $subjects = $this->searchTeamUsers($team, $search);
            $rows = $subjects->map(
                fn (User $user) => $this->rowForUser(
                    $user,
                    $team,
                    $policyColumns,
                    $toolColumns,
                    $mode,
                    $needsPolicies,
                    $needsUserToolCells,
                    'user',
                    1,
                ),
            )->values()->all();
            $roleCount = 0;
            $userMatches = count($rows);
        } else
        {
            $groups = $this->roleGroupsForTeam($team);
            $rows = $groups->map(
                fn (array $group) => $this->rowForUser(
                    $group['representative'],
                    $team,
                    $policyColumns,
                    $toolColumns,
                    $mode,
                    $needsPolicies,
                    $needsUserToolCells,
                    'role',
                    $group['member_count'],
                ),
            )->values()->all();
            $roleCount = count($rows);
            $userMatches = 0;
        }

        return [
            'team' => [
                'id' => (int) $team->id,
                'name' => (string) $team->name,
            ],
            'legend' => $this->legend(),
            'policy_columns' => $needsPolicies ? $policyColumns : [],
            'tool_columns' => $toolColumns,
            'users' => $rows,
            'meta' => [
                'scope' => $scope,
                'q' => $search,
                'role_count' => $roleCount,
                'user_matches' => $userMatches,
            ],
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function searchTeamUsers(Team $team, string $search)
    {
        $like = '%'.$search.'%';

        return $team->users()
            ->with('roles')
            ->where(function ($builder) use ($like)
            {
                $builder->where('users.name', 'like', $like)
                    ->orWhere('users.email', 'like', $like);
            })
            ->orderBy('users.name')
            ->limit(self::USER_SEARCH_LIMIT)
            ->get();
    }

    /**
     * Unique Spatie + pivot role profiles on the team (one representative user each).
     *
     * @return \Illuminate\Support\Collection<int, array{representative: User, member_count: int, fingerprint: string}>
     */
    private function roleGroupsForTeam(Team $team)
    {
        $members = $team->users()->with('roles')->orderBy('users.name')->get();

        $owner = User::query()->with('roles')->find($team->user_id);
        if ($owner !== null && ! $members->contains('id', $owner->id))
        {
            $members->prepend($owner);
        }

        return $members
            ->groupBy(function (User $user) use ($team)
            {
                $pivotRole = $user->membership->role ?? $user->pivot?->role ?? null;
                $spatieRoles = $user->getRoleNames()->sort()->values()->all();
                $isOwner = (int) $team->user_id === (int) $user->id;

                return $this->profileFingerprint($spatieRoles, is_string($pivotRole) ? $pivotRole : null, $isOwner);
            })
            ->map(fn ($group, $fingerprint) => [
                'fingerprint' => (string) $fingerprint,
                'representative' => $group->first(),
                'member_count' => $group->count(),
            ])
            ->sortBy(fn (array $group) => mb_strtolower(implode(',', $group['representative']->getRoleNames()->all())))
            ->values();
    }

    /**
     * @return list<string>
     */
    private function definedToolNames(): array
    {
        if ($this->definedToolNames !== null)
        {
            return $this->definedToolNames;
        }

        $this->definedToolNames = array_values(array_map(
            fn (array $def) => (string) $def['name'],
            $this->tools->getDefinitions(),
        ));

        return $this->definedToolNames;
    }

    /**
     * @return list<string>
     */
    private function catalogAllowlist(): array
    {
        if ($this->catalogAllowlist !== null)
        {
            return $this->catalogAllowlist;
        }

        $this->catalogAllowlist = $this->toolAuth->exposedToolNames(
            $this->definedToolNames(),
            null,
            0,
            true,
            'products:assistant_catalogo',
            false,
        );

        return $this->catalogAllowlist;
    }

    /**
     * @param  list<array{name: string, group: string}>  $toolColumns
     * @return array<string, array{allowed: bool, deny_reason: ?string}>
     */
    private function buildStaticWhatsappCells(array $toolColumns): array
    {
        $cells = [];
        foreach ($toolColumns as $column)
        {
            $name = $column['name'];
            $group = $column['group'];
            $allowed = in_array($group, ['always', 'whatsapp_cart', 'cms_read', 'whatsapp_customer'], true)
                || ($group === 'policy' && in_array($name, self::WHATSAPP_INBOUND_POLICY_TOOLS, true));

            $cells[$name] = [
                'allowed' => $allowed,
                'deny_reason' => $allowed
                    ? null
                    : 'Esa acción no está disponible en este chat. Pedile a alguien del equipo que la complete en Humano.',
            ];
        }

        return $cells;
    }

    /**
     * @param  list<array{name: string}>  $toolColumns
     * @return array<string, array{allowed: bool, deny_reason: ?string}>
     */
    private function buildStaticCatalogCells(array $toolColumns): array
    {
        $allow = $this->catalogAllowlist();
        $cells = [];
        foreach ($toolColumns as $column)
        {
            $name = $column['name'];
            $allowed = in_array($name, $allow, true);
            $cells[$name] = [
                'allowed' => $allowed,
                'deny_reason' => $allowed ? null : 'Omitida en flujo catálogo (exposedToolNames).',
            ];
        }

        return $cells;
    }

    private function normalizeMode(string $mode): string
    {
        return in_array($mode, ['policies', 'tools_staff', 'tools_whatsapp', 'tools_catalog', 'legend', 'all'], true)
            ? $mode
            : 'policies';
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
     * @param  list<array{key: string, label: string, ability: string, model: string, applies: string}>  $policyColumns
     * @param  list<array{name: string, group: string, group_label: string, rule: string, ability: ?string, model: ?string, surfaces: array<string, string>}>  $toolColumns
     * @return array<string, mixed>
     */
    private function rowForUser(
        User $user,
        Team $team,
        array $policyColumns,
        array $toolColumns,
        string $mode,
        bool $needsPolicies,
        bool $needsUserToolCells,
        string $rowType = 'role',
        int $memberCount = 1,
    ): array {
        $user->setRelation('currentTeam', $team);

        $pivotRole = $user->membership->role ?? $user->pivot?->role ?? null;
        if (! is_string($pivotRole))
        {
            $pivotRole = null;
        }

        $spatieRoles = $user->getRoleNames()->sort()->values()->all();
        $isOwner = (int) $team->user_id === (int) $user->id;

        $row = [
            'row_type' => $rowType,
            'id' => $rowType === 'user' ? (int) $user->id : null,
            'name' => $rowType === 'user' ? (string) $user->name : $this->roleLabel($spatieRoles, $pivotRole, $isOwner),
            'email' => $rowType === 'user' ? (string) $user->email : null,
            'member_count' => $memberCount,
            'spatie_roles' => $spatieRoles,
            'team_pivot_role' => $pivotRole,
            'is_owner' => $isOwner,
            'has_full_tool_access' => false,
            'uses_customer_prompts' => false,
            'policies' => [],
            'tools_staff' => [],
            'tools_whatsapp_customer' => $this->staticWhatsappCells ?? [],
            'tools_catalog' => $this->staticCatalogCells ?? [],
        ];

        $needsProfile = $needsPolicies || in_array($mode, ['tools_staff', 'all'], true);
        if (! $needsProfile)
        {
            return $row;
        }

        $fingerprint = $this->profileFingerprint($spatieRoles, $pivotRole, $isOwner);
        if (! isset($this->profileCache[$fingerprint]))
        {
            $this->profileCache[$fingerprint] = $this->evaluateProfile(
                $user,
                $team,
                $policyColumns,
                $toolColumns,
                $pivotRole,
                $needsPolicies,
                $mode === 'tools_staff' || $mode === 'all',
            );
        }

        $profile = $this->profileCache[$fingerprint];
        $row['has_full_tool_access'] = $profile['has_full_tool_access'];
        $row['uses_customer_prompts'] = $profile['uses_customer_prompts'];
        $row['policies'] = $profile['policies'];
        $row['tools_staff'] = $profile['tools_staff'];

        return $row;
    }

    /**
     * @param  list<string>  $spatieRoles
     */
    private function profileFingerprint(array $spatieRoles, ?string $pivotRole, bool $isOwner): string
    {
        return implode(',', $spatieRoles).'#'.($pivotRole ?? '').'#'.($isOwner ? '1' : '0');
    }

    /**
     * @param  list<string>  $spatieRoles
     */
    private function roleLabel(array $spatieRoles, ?string $pivotRole, bool $isOwner): string
    {
        $parts = [];
        if ($spatieRoles !== [])
        {
            $parts[] = implode(' + ', $spatieRoles);
        }
        if (is_string($pivotRole) && $pivotRole !== '')
        {
            $parts[] = 'pivot:'.$pivotRole;
        }
        if ($isOwner)
        {
            $parts[] = 'owner';
        }

        return $parts !== [] ? implode(' · ', $parts) : 'sin rol';
    }

    /**
     * @param  list<array{key: string, label: string, ability: string, model: string, applies: string}>  $policyColumns
     * @param  list<array{name: string, group: string, ability: ?string, model: ?string}>  $toolColumns
     * @return array{
     *     has_full_tool_access: bool,
     *     uses_customer_prompts: bool,
     *     policies: array<string, array{allowed: bool, applies_via: string}>,
     *     tools_staff: array<string, array{allowed: bool, deny_reason: ?string}>
     * }
     */
    private function evaluateProfile(
        User $user,
        Team $team,
        array $policyColumns,
        array $toolColumns,
        ?string $pivotRole,
        bool $needsPolicies,
        bool $needsStaffTools,
    ): array {
        $teamId = (int) $team->id;
        $user->setRelation('currentTeam', $team);

        $fullToolAccess = $this->resolveFullToolAccess($user, $team, $pivotRole);
        $usesCustomerPrompts = ! $fullToolAccess
            && $this->toolAuth->usesCustomerAssistantPrompts($user, $teamId);

        $policies = [];
        if ($needsPolicies || $needsStaffTools)
        {
            foreach ($policyColumns as $column)
            {
                $policies[$column['key']] = $this->evaluatePolicyCell($user, $team, $column);
            }
        }

        $toolsStaff = [];
        if ($needsStaffTools)
        {
            $abilityCache = $this->buildToolAbilityCache($user, $team, $toolColumns, $policies);
            foreach ($toolColumns as $column)
            {
                $name = $column['name'];
                $allowed = $this->staffToolAllowed($column, $fullToolAccess, $abilityCache);
                $toolsStaff[$name] = [
                    'allowed' => $allowed,
                    'deny_reason' => $allowed
                        ? null
                        : 'No disponible para tu rol en este equipo. Pedí ayuda al equipo o usá las opciones que tu cuenta tiene habilitadas.',
                ];
            }
        }

        return [
            'has_full_tool_access' => $fullToolAccess,
            'uses_customer_prompts' => $usesCustomerPrompts,
            'policies' => $policies,
            'tools_staff' => $toolsStaff,
        ];
    }

    /**
     * @param  list<array{name: string, group: string, ability: ?string, model: ?string}>  $toolColumns
     * @param  array<string, array{allowed: bool, applies_via: string}>  $policies
     * @return array<string, bool>
     */
    private function buildToolAbilityCache(User $user, Team $team, array $toolColumns, array $policies): array
    {
        $cache = [];

        foreach ($this->policyColumns() as $column)
        {
            if ($column['model'] === 'Gate')
            {
                continue;
            }

            $key = $this->policyLookupKey($column['model'], $column['ability']);
            if (isset($policies[$column['key']]))
            {
                $cache[$key] = (bool) $policies[$column['key']]['allowed'];
            }
        }

        foreach ($toolColumns as $column)
        {
            if ($column['group'] !== 'policy' || $column['model'] === null || $column['ability'] === null)
            {
                continue;
            }

            $key = $this->policyLookupKey($column['model'], $column['ability']);
            if (array_key_exists($key, $cache))
            {
                continue;
            }

            $cache[$key] = $this->evaluatePolicyCell($user, $team, [
                'key' => $key,
                'label' => $key,
                'ability' => $column['ability'],
                'model' => $column['model'],
                'applies' => '',
            ])['allowed'];
        }

        return $cache;
    }

    /**
     * @param  array{name: string, group: string, ability: ?string, model: ?string}  $column
     * @param  array<string, bool>  $abilityCache
     */
    private function staffToolAllowed(array $column, bool $fullToolAccess, array $abilityCache): bool
    {
        return match ($column['group'])
        {
            'always', 'whatsapp_cart', 'cms_read', 'whatsapp_customer', 'unmapped' => true,
            'staff_crm' => $fullToolAccess,
            'policy' => (bool) ($abilityCache[$this->policyLookupKey($column['model'], $column['ability'])] ?? false),
            default => true,
        };
    }

    private function policyLookupKey(?string $model, ?string $ability): string
    {
        return strtolower((string) $model).'::'.(string) $ability;
    }

    private function resolveFullToolAccess(User $user, Team $team, ?string $pivotRole): bool
    {
        // Use hasRole/hasAnyRole so client membership on this team is respected
        // (raw $user->roles would keep a workspace admin flag while acting as client).
        if ($user->hasAnyRole(['admin', 'root']))
        {
            return true;
        }

        if (is_string($pivotRole) && in_array($pivotRole, ['admin', 'editor', 'collaborator'], true))
        {
            return true;
        }

        if ((int) $team->user_id === (int) $user->id && ! $user->actsAsClientOnTeam($team))
        {
            return true;
        }

        return Gate::forUser($user)->allows('viewAny', Contact::class)
            && Gate::forUser($user)->allows('create', Contact::class)
            && ! $user->actsAsClientOnTeam($team);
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
            } elseif ($modelClass === CalendarEvent::class)
            {
                $allowed = Gate::forUser($user)->allows('create', CalendarEvent::class);
            } elseif ($modelClass === Prompt::class)
            {
                $allowed = Gate::forUser($user)->allows('create', Prompt::class);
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
