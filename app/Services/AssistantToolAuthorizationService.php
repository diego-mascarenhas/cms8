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
use App\Models\Service;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Assistant tool access mirrors Laravel policies for the acting user on the team.
 * Channel (web, WhatsApp) does not change authorization — only role/permissions do.
 */
class AssistantToolAuthorizationService
{
    /**
     * Tools that are always available to any resolved team member (profile, flow routing, WhatsApp reply).
     *
     * @var list<string>
     */
    private const ALWAYS_ALLOWED_TOOLS = [
        'commit_assistant_flow',
        'get_my_profile',
        'send_whatsapp_message',
    ];

    /**
     * Shopping helpers when the team sells via WhatsApp (no ProductPolicy client view required).
     *
     * @var list<string>
     */
    private const WHATSAPP_CART_TOOLS = [
        'list_product_catalog',
        'search_products',
        'price_shop_products',
        'create_shop_order',
        'send_product_image',
        'add_to_whatsapp_cart',
        'view_whatsapp_cart',
        'get_store_info',
        'confirm_whatsapp_order',
    ];

    /**
     * CMS read tools available on every channel (return only published content for
     * non-managers; the tool itself enforces that). Managing content is gated below.
     *
     * @var list<string>
     */
    private const CMS_READ_TOOLS = [
        'list_cms_content',
        'get_cms_content',
    ];

    /**
     * @var list<string>
     */
    private const CATALOG_SALES_CONTACT_TOOLS = [
        'search_contacts',
        'get_contact_detail',
        'create_contact',
        'update_contact',
        'list_contact_categories',
        'get_contact_categories',
        'assign_contact_to_category',
    ];

    /**
     * WhatsApp inbound customers are CRM contacts, often without a Humano login.
     * Booking and self-service still run as the team; staff CRM stays closed.
     *
     * @var list<string>
     */
    private const WHATSAPP_INBOUND_CUSTOMER_TOOLS = [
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
        'list_my_hosting',
        'hosting_disk',
        'reset_cpanel_password',
        'manage_hosting_mailbox',
        'manage_hosting_ftp',
        'hosting_product_info',
        'hosting_dns',
        'hosting_google_mail',
        'hosting_unpaid_invoices',
        'request_hosting_upgrade',
    ];

    /**
     * @var array<string, array{0: string, 1: class-string}>
     */
    private const TOOL_POLICY = [
        'list_contact_categories' => ['viewAny', Contact::class],
        'list_contact_statuses' => ['viewAny', Contact::class],
        'search_contacts' => ['viewAny', Contact::class],
        'search_clients' => ['viewAny', Enterprise::class],
        'get_sentiment_summary' => ['viewAny', Contact::class],
        'list_contacts_by_sentiment' => ['viewAny', Contact::class],
        'get_intent_summary' => ['viewAny', Contact::class],
        'list_contacts_by_intent' => ['viewAny', Contact::class],
        'list_pipeline_contacts' => ['viewAny', Contact::class],
        'group_contacts_by_phone_country' => ['viewAny', Contact::class],
        'get_contact_last_touch' => ['viewAny', Contact::class],
        'summarize_client_conversation' => ['viewAny', Contact::class],
        'list_contacts_by_last_touch' => ['viewAny', Contact::class],
        'create_contact' => ['create', Contact::class],
        'get_contact_categories' => ['viewAny', Contact::class],
        'assign_contact_to_category' => ['update', Contact::class],
        'update_contact' => ['update', Contact::class],
        'check_calendar_availability' => ['viewAny', CalendarEvent::class],
        'create_calendar_event' => ['create', CalendarEvent::class],
        'list_calendar_events' => ['viewAny', CalendarEvent::class],
        'update_calendar_event' => ['update', CalendarEvent::class],
        'create_ticket' => ['create', Ticket::class],
        'list_tickets' => ['viewAny', Ticket::class],
        'search_tickets' => ['viewAny', Ticket::class],
        'get_ticket' => ['viewAny', Ticket::class],
        'list_opportunity_stages' => ['viewAny', Opportunity::class],
        'create_opportunity' => ['create', Opportunity::class],
        'list_templates' => ['viewAny', Prompt::class],
        'create_template' => ['create', Prompt::class],
        'update_template_status' => ['update', Prompt::class],
        'update_template' => ['update', Prompt::class],
        'list_messages' => ['viewAny', Prompt::class],
        'create_message' => ['create', Prompt::class],
        'update_message_status' => ['update', Prompt::class],
        'update_message' => ['update', Prompt::class],
        'list_product_catalog' => ['viewAny', Product::class],
        'search_products' => ['viewAny', Product::class],
        'create_cms_content' => ['create', Post::class],
        'update_cms_content' => ['update', Post::class],
        'set_cms_content_status' => ['update', Post::class],
        'get_financial_projection' => ['viewAny', Invoice::class],
        'get_financial_category_breakdown' => ['viewAny', Invoice::class],
        'run_financial_growth_scenario' => ['viewAny', Invoice::class],
        'get_invoice_summary' => ['viewAny', Invoice::class],
        'list_invoices' => ['viewAny', Invoice::class],
        'list_services' => ['viewAny', Service::class],
    ];

    /**
     * CRM bulk / staff tools without a dedicated policy mapping yet.
     *
     * @var list<string>
     */
    private const STAFF_CRM_TOOLS = [
        'get_account_report',
        'list_team_users',
        'create_task',
        'search_tasks',
        'list_task_statuses',
        'update_task_status',
        'list_projects',
        'update_project',
        'update_project_status',
        'add_ticket_response',
        'update_ticket_status',
        'assign_ticket',
        'list_client_hosting',
        'list_hosting_plans',
        'switch_client_hosting_plan',
        'create_assisted_newsletter',
        'create_paid_ad',
        'get_paid_ad_metrics',
        'send_contact_outreach',
        'send_client_access_link',
        'send_order_whatsapp_quote',
    ];

    public function prepareTeamContext(User $user, int $teamId): void
    {
        $team = Team::withoutGlobalScopes()->find($teamId);
        if ($team !== null)
        {
            $user->setRelation('currentTeam', $team);
        }
    }

    /**
     * Broad CRM staff profile (contacts + campaigns). Used only for prompt tone and legacy checks.
     */
    public function hasFullAssistantToolAccess(User $user, int $teamId): bool
    {
        $team = Team::withoutGlobalScopes()->find($teamId);

        // Membership on this team wins over a global Spatie admin role.
        if ($team !== null && $user->actsAsClientOnTeam($team))
        {
            return false;
        }

        if (! $this->userBelongsToTeam($user, $teamId) && ! $user->spatieHasRole('root'))
        {
            return false;
        }

        if ($user->hasRoleOnTeam($team, ['root', 'admin', 'editor', 'collaborator']))
        {
            return true;
        }

        $this->prepareTeamContext($user, $teamId);

        if ($team !== null && $user->actsAsClientOnTeam($team))
        {
            return false;
        }

        return Gate::forUser($user)->allows('viewAny', Contact::class)
            && Gate::forUser($user)->allows('create', Contact::class);
    }

    private function userBelongsToTeam(User $user, int $teamId): bool
    {
        $team = Team::withoutGlobalScopes()->find($teamId);
        if ($team !== null && method_exists($user, 'ownsTeam') && $user->ownsTeam($team))
        {
            return true;
        }
        if ($team !== null && method_exists($user, 'belongsToTeam') && $user->belongsToTeam($team))
        {
            return true;
        }

        return $user->teams()->where('teams.id', $teamId)->exists();
    }

    /**
     * @deprecated Use {@see hasFullAssistantToolAccess()} or {@see usesCustomerAssistantPrompts()}.
     */
    public function isTeamStaffMember(User $user, int $teamId): bool
    {
        return $this->hasFullAssistantToolAccess($user, $teamId);
    }

    /**
     * Whether to use the narrow "customer / WhatsApp buyer" system prompts (not tool access).
     */
    public function usesCustomerAssistantPrompts(User $user, int $teamId): bool
    {
        if ($this->hasFullAssistantToolAccess($user, $teamId))
        {
            return false;
        }

        if (! $this->userBelongsToTeam($user, $teamId) && ! $user->hasRole('root'))
        {
            return true;
        }

        $this->prepareTeamContext($user, $teamId);

        if (Gate::forUser($user)->allows('create', CalendarEvent::class))
        {
            return false;
        }

        if (Gate::forUser($user)->allows('create', Ticket::class))
        {
            return false;
        }

        return true;
    }

    /**
     * @deprecated Use {@see usesCustomerAssistantPrompts()}.
     */
    public function usesLimitedAssistantToolset(User $user, int $teamId): bool
    {
        return $this->usesCustomerAssistantPrompts($user, $teamId);
    }

    /**
     * @deprecated Use {@see usesCustomerAssistantPrompts()}.
     */
    public function isRestrictedTeamMember(User $user, int $teamId): bool
    {
        return $this->usesCustomerAssistantPrompts($user, $teamId);
    }

    /**
     * Panel staff keep invoice, task, and CRM tools even if a sales flow is sticky.
     * WhatsApp customers and limited roles stay on the catalog allowlist.
     */
    public function staffPanelKeepsOperationalTools(bool $whatsappCustomerThread, ?User $user, int $teamId): bool
    {
        if ($whatsappCustomerThread || ! $user instanceof User)
        {
            return false;
        }

        return $this->hasFullAssistantToolAccess($user, $teamId);
    }

    /**
     * Admin questions about the current team's records, not a shop follow-up.
     */
    public function messageAsksForTeamOperations(string $message): bool
    {
        $normalized = mb_strtolower(trim($message));
        if ($normalized === '')
        {
            return false;
        }

        $needles = [
            'factura',
            'impaga',
            'vencida',
            'cobranza',
            'nos deben',
            'tarea',
            'ticket',
            'contacto',
            'proyecto',
            'calendario',
            'agenda',
            'hosting',
            'campaña',
            'campana',
            'saldo',
        ];

        foreach ($needles as $needle)
        {
            if (str_contains($normalized, $needle))
            {
                return true;
            }
        }

        return false;
    }

    public function isCatalogSalesRoutingKey(?string $routingKey): bool
    {
        $key = strtolower(trim((string) $routingKey));
        if ($key === '')
        {
            return false;
        }

        return str_ends_with($key, ':assistant_catalogo')
            || str_ends_with($key, ':assistant_embudo')
            || $key === 'assistant_catalogo'
            || $key === 'assistant_embudo';
    }

    /**
     * Tool names whose schemas are sent to the model this turn.
     * WhatsApp customer threads and catalog flows omit staff CRM tools — those schemas dominate prompt tokens.
     *
     * @param  list<string>  $definedNames
     * @return list<string>
     */
    public function exposedToolNames(
        array $definedNames,
        ?User $user,
        int $teamId,
        bool $whatsappCustomerThread,
        ?string $flowRoutingKey,
        bool $excludeWhatsAppSend = false,
    ): array {
        $names = array_values(array_filter($definedNames, fn ($name) => is_string($name) && $name !== ''));

        if ($excludeWhatsAppSend)
        {
            $names = array_values(array_filter($names, fn (string $name) => $name !== 'send_whatsapp_message'));
        }

        if ($this->isCatalogSalesRoutingKey($flowRoutingKey) && ! $this->staffPanelKeepsOperationalTools($whatsappCustomerThread, $user, $teamId))
        {
            $allowed = self::WHATSAPP_CART_TOOLS;
            if ($whatsappCustomerThread || str_contains(strtolower((string) $flowRoutingKey), 'assistant_embudo'))
            {
                $allowed = array_merge($allowed, self::CATALOG_SALES_CONTACT_TOOLS);
            }
            if (! $whatsappCustomerThread)
            {
                $allowed[] = 'commit_assistant_flow';
            }

            return array_values(array_intersect($names, $allowed));
        }

        if ($whatsappCustomerThread)
        {
            $allowed = array_merge(
                self::ALWAYS_ALLOWED_TOOLS,
                self::WHATSAPP_CART_TOOLS,
                self::CMS_READ_TOOLS,
                self::WHATSAPP_INBOUND_CUSTOMER_TOOLS,
            );
            if ($excludeWhatsAppSend)
            {
                $allowed = array_values(array_filter($allowed, fn (string $name) => $name !== 'send_whatsapp_message'));
            }

            return array_values(array_intersect($names, $allowed));
        }

        if ($user === null)
        {
            return $names;
        }

        $exposed = [];
        foreach ($names as $name)
        {
            if ($this->denyReasonForTool($name, $user, $teamId, false) === null)
            {
                $exposed[] = $name;
            }
        }

        return $exposed;
    }

    /**
     * If the tool is not allowed, returns a short Spanish error for the model; otherwise null.
     */
    public function denyReasonForTool(string $toolName, User $user, int $teamId, bool $whatsappInboundCustomer = false): ?string
    {
        $this->prepareTeamContext($user, $teamId);

        if (in_array($toolName, self::ALWAYS_ALLOWED_TOOLS, true))
        {
            return null;
        }

        if (in_array($toolName, self::WHATSAPP_CART_TOOLS, true))
        {
            return null;
        }

        if (in_array($toolName, self::CMS_READ_TOOLS, true))
        {
            return null;
        }

        if ($toolName === 'search_team_knowledge')
        {
            if (! config('knowledge.rag_enabled'))
            {
                return $this->denialMessage();
            }

            if ($this->userBelongsToTeam($user, $teamId) || $user->spatieHasRole('root'))
            {
                return null;
            }

            return $this->denialMessage();
        }

        if ($whatsappInboundCustomer)
        {
            return in_array($toolName, self::WHATSAPP_INBOUND_CUSTOMER_TOOLS, true)
                ? null
                : $this->whatsappCustomerDenialMessage();
        }

        $policy = self::TOOL_POLICY[$toolName] ?? null;
        if ($policy !== null)
        {
            [$ability, $modelClass] = $policy;

            if ($this->allowsPolicyAbility($user, $ability, $modelClass))
            {
                return null;
            }

            return $this->denialMessage();
        }

        if (in_array($toolName, self::STAFF_CRM_TOOLS, true))
        {
            return $this->hasFullAssistantToolAccess($user, $teamId)
                ? null
                : $this->denialMessage();
        }

        return null;
    }

    /**
     * @param  class-string  $modelClass
     */
    private function allowsPolicyAbility(User $user, string $ability, string $modelClass): bool
    {
        if ($ability === 'update')
        {
            if ($modelClass === CalendarEvent::class)
            {
                return Gate::forUser($user)->allows('create', CalendarEvent::class);
            }

            if ($modelClass === Contact::class)
            {
                $teamId = $user->currentTeam?->id;
                if ($teamId === null)
                {
                    return false;
                }

                $probe = new Contact(['team_id' => $teamId]);

                return Gate::forUser($user)->allows('update', $probe);
            }

            if ($modelClass === Prompt::class)
            {
                return Gate::forUser($user)->allows('create', Prompt::class);
            }

            if ($modelClass === Post::class)
            {
                $teamId = $user->currentTeam?->id;
                if ($teamId === null)
                {
                    return false;
                }

                $probe = new Post(['team_id' => $teamId]);

                return Gate::forUser($user)->allows('update', $probe);
            }
        }

        return Gate::forUser($user)->allows($ability, $modelClass);
    }

    private function denialMessage(): string
    {
        return 'No disponible para tu rol en este equipo. Pedí ayuda al equipo o usá las opciones que tu cuenta tiene habilitadas.';
    }

    private function whatsappCustomerDenialMessage(): string
    {
        return 'Esa acción no está disponible en este chat. Pedile a alguien del equipo que la complete en Humano.';
    }

    /**
     * Static rule metadata for the /permissions matrix (group, policy, surfaces).
     *
     * @param  list<string>  $definedNames
     * @return list<array{
     *     name: string,
     *     group: string,
     *     group_label: string,
     *     rule: string,
     *     ability: ?string,
     *     model: ?string,
     *     surfaces: array{staff_backend_api: string, whatsapp_customer: string, catalog_flow: string}
     * }>
     */
    public function toolRuleCatalog(array $definedNames): array
    {
        $names = array_values(array_unique(array_filter(
            $definedNames,
            fn ($name) => is_string($name) && $name !== '',
        )));
        sort($names);

        $catalog = [];
        foreach ($names as $name)
        {
            $catalog[] = $this->describeToolRule($name);
        }

        return $catalog;
    }

    /**
     * @return array{
     *     name: string,
     *     group: string,
     *     group_label: string,
     *     rule: string,
     *     ability: ?string,
     *     model: ?string,
     *     surfaces: array{staff_backend_api: string, whatsapp_customer: string, catalog_flow: string}
     * }
     */
    public function describeToolRule(string $toolName): array
    {
        if (in_array($toolName, self::ALWAYS_ALLOWED_TOOLS, true))
        {
            return $this->toolRuleRow(
                $toolName,
                'always',
                'Siempre permitidas',
                'Disponible para cualquier miembro resuelto del equipo (perfil, flujo, reply WhatsApp).',
                null,
                null,
                'Permitida (misma regla session/Sanctum).',
                'Permitida si está en allowlist de cliente WhatsApp o siempre.',
                'Solo si entra en el allowlist de catálogo/embudo.',
            );
        }

        if (in_array($toolName, self::WHATSAPP_CART_TOOLS, true))
        {
            return $this->toolRuleRow(
                $toolName,
                'whatsapp_cart',
                'Carrito / catálogo WhatsApp',
                'Abierta en canales de venta WhatsApp (sin exigir ProductPolicy al cliente).',
                null,
                null,
                'Permitida en staff y API de usuario.',
                'Permitida (allowlist cliente).',
                'Núcleo del allowlist de catálogo.',
            );
        }

        if (in_array($toolName, self::CMS_READ_TOOLS, true))
        {
            return $this->toolRuleRow(
                $toolName,
                'cms_read',
                'CMS lectura',
                'Lectura CMS en todos los canales; el tool filtra contenido publicado para no-managers.',
                null,
                null,
                'Permitida.',
                'Permitida (allowlist cliente).',
                'No incluida en catálogo estrecho.',
            );
        }

        if (isset(self::TOOL_POLICY[$toolName]))
        {
            [$ability, $modelClass] = self::TOOL_POLICY[$toolName];
            $short = class_basename($modelClass);

            return $this->toolRuleRow(
                $toolName,
                'policy',
                'Policy Laravel',
                sprintf('%sPolicy::%s (Gate::forUser) — backend Blade/Livewire y API Sanctum usan la misma policy.', $short, $ability),
                $ability,
                $modelClass,
                'Permitida si Gate/policy lo permite en el currentTeam.',
                in_array($toolName, self::WHATSAPP_INBOUND_CUSTOMER_TOOLS, true)
                    ? 'Permitida vía allowlist de cliente WhatsApp (no evalúa Spatie del comprador).'
                    : 'Denegada en hilo cliente WhatsApp salvo allowlist.',
                in_array($toolName, self::CATALOG_SALES_CONTACT_TOOLS, true)
                    ? 'Incluida en embudo/catálogo WhatsApp.'
                    : 'Omitida en flujo catálogo (schemas staff no se envían).',
            );
        }

        if (in_array($toolName, self::STAFF_CRM_TOOLS, true))
        {
            return $this->toolRuleRow(
                $toolName,
                'staff_crm',
                'Staff CRM',
                'hasFullAssistantToolAccess: admin/root, pivot admin/editor/collaborator, o Contact viewAny+create.',
                null,
                null,
                'Permitida solo con perfil staff CRM completo.',
                'Denegada (no está en allowlist de cliente).',
                'Omitida en catálogo.',
            );
        }

        if (in_array($toolName, self::WHATSAPP_INBOUND_CUSTOMER_TOOLS, true))
        {
            return $this->toolRuleRow(
                $toolName,
                'whatsapp_customer',
                'Cliente WhatsApp',
                'Allowlist de inbound customer; en staff cae a “sin regla explícita” (permitida).',
                null,
                null,
                'Sin mapping policy/staff → permitida por defecto en denyReasonForTool.',
                'Permitida (allowlist).',
                'Solo contact tools de catálogo si aplica.',
            );
        }

        return $this->toolRuleRow(
            $toolName,
            'unmapped',
            'Sin regla explícita',
            'No está en always/cart/CMS/policy/staff — denyReasonForTool la deja pasar; exposedToolNames la incluye para staff.',
            null,
            null,
            'Permitida (default open).',
            'Denegada salvo que esté en allowlist de cliente.',
            'Omitida salvo allowlist de catálogo.',
        );
    }

    /**
     * @param  class-string|null  $modelClass
     * @return array{
     *     name: string,
     *     group: string,
     *     group_label: string,
     *     rule: string,
     *     ability: ?string,
     *     model: ?string,
     *     surfaces: array{staff_backend_api: string, whatsapp_customer: string, catalog_flow: string}
     * }
     */
    private function toolRuleRow(
        string $name,
        string $group,
        string $groupLabel,
        string $rule,
        ?string $ability,
        ?string $modelClass,
        string $staffSurface,
        string $whatsappSurface,
        string $catalogSurface,
    ): array {
        return [
            'name' => $name,
            'group' => $group,
            'group_label' => $groupLabel,
            'rule' => $rule,
            'ability' => $ability,
            'model' => $modelClass !== null ? class_basename($modelClass) : null,
            'surfaces' => [
                'staff_backend_api' => $staffSurface,
                'whatsapp_customer' => $whatsappSurface,
                'catalog_flow' => $catalogSurface,
            ],
        ];
    }
}
