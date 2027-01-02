<?php

namespace App\Services;

use App\Contracts\WhatsAppGateway;
use App\Enums\AdConnectionStatus;
use App\Enums\AdPlatform;
use App\Enums\ContactInteractionType;
use App\Enums\PaidAdObjective;
use App\Enums\ProductCatalogStatus;
use App\Enums\ShoppingCartChannel;
use App\Helpers\Helpers;
use App\Helpers\ShopCustomerPrices;
use App\Helpers\TokenHelper;
use App\Helpers\WhatsAppCartSessionKey;
use App\Helpers\WhatsAppLastOfferedProduct;
use App\Helpers\WhatsAppOutboundText;
use App\Jobs\GenerateTemplateHtmlJob;
use App\Jobs\PushCalendarEventToGoogleJob;
use App\Models\AdPlatformConnection;
use App\Models\CalendarEvent;
use App\Models\Category;
use App\Models\Contact;
use App\Models\ContactIntent;
use App\Models\ContactInteraction;
use App\Models\ContactSentiment;
use App\Models\ContactSentimentHistory;
use App\Models\ContactStatus;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\Module;
use App\Models\Opportunity;
use App\Models\OpportunityStage;
use App\Models\Order;
use App\Models\PaidAdCampaign;
use App\Models\Post;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Prompt;
use App\Models\Service;
use App\Models\ShoppingCart;
use App\Models\Store;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\Template;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Contacts\ContactLastTouchService;
use App\Services\Contacts\TeamContactMatcher;
use App\Services\Finance\InvoiceAnalyticsService;
use App\Services\Finance\InvoiceSummaryService;
use App\Services\Hosting\RehearsalChatOutbox;
use App\Services\WhatsApp\LocalWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppCustomerServiceWindow;
use App\Support\AssistantAdsChart;
use App\Support\AssistantCreatedMessageRedirect;
use App\Support\AssistantDateRange;
use App\Support\AssistantTaskStatusUpdate;
use App\Support\CalendarEventDateTimeParser;
use App\Support\MeetRoomLink;
use App\Support\PhoneCallingCode;
use App\Support\SearchNormalizer;
use App\Support\TeamTaskBoardResolver;
use App\Support\WhatsAppProductRelevanceSearch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Defines and executes tools available to the chat assistant (create contact, task, send WhatsApp, etc.).
 * All operations are scoped to the authenticated user's current team (or to the request context when e.g. writing via WhatsApp).
 */
class AssistantToolsService
{
    public const MAX_TOOL_RESULT_LENGTH = 4000;

    protected ?int $contextUserId = null;

    protected ?int $contextTeamId = null;

    /** Digits-only WhatsApp number of the customer (inbound thread), for cart session. */
    protected ?string $contextCustomerPhone = null;

    /** CRM contact of the current WhatsApp/web thread, when already resolved. */
    protected ?int $contextContactId = null;

    /** Public conversation key used as the cart until the visitor is a contact. */
    protected ?string $contextGuestCartKey = null;

    /** Hosting rehearsal: mutating tools preview instead of changing Stripe or the server. */
    protected bool $rehearsalDryRun = false;

    /**
     * Hosting rehearsal: password, mailbox and FTP changes run, and their WhatsApp is kept in this chat.
     */
    protected bool $rehearsalChatDelivery = false;

    /**
     * When true, only the first {@see sendWhatsAppMessage()} in this request actually sends; further calls are no-ops
     * (stops duplicate customer messages when the model calls the tool twice, e.g. opening + meta confirmation).
     */
    protected bool $whatsappToolSingleCustomerSendPerTurn = false;

    protected int $whatsappToolSendCount = 0;

    /**
     * Contact IDs touched via create_contact in this request (for auto-linking calendar guests).
     *
     * @var list<int>
     */
    protected array $recentContactIdsInRequest = [];

    /**
     * Tool names executed during the current request (Laravel AI may not populate tool_results).
     *
     * @var list<string>
     */
    protected array $executedToolsInRequest = [];

    /**
     * Human-readable outputs returned by tools during the current request, in order.
     * Used as a fallback reply when the model ends a turn without text.
     *
     * @var list<string>
     */
    protected array $toolOutputsInRequest = [];

    /**
     * Category names assigned this request (inbox-only; never sent to the customer).
     *
     * @var list<string>
     */
    protected array $internalCategoryAssignments = [];

    /**
     * Product photos to show in the operator/admin chat UI for this turn.
     *
     * @var list<array{url: string, name: string, content_type: string|null, size: int|null}>
     */
    protected array $displayMediaAttachments = [];

    /**
     * @var array{used_toon: bool, json_size: int, toon_size: int, json_tokens: int, toon_tokens: int, savings_percentage: float, tokens_saved: int}
     */
    protected array $toonMetrics = [
        'used_toon' => false,
        'json_size' => 0,
        'toon_size' => 0,
        'json_tokens' => 0,
        'toon_tokens' => 0,
        'savings_percentage' => 0.0,
        'tokens_saved' => 0,
    ];

    /**
     * Test-only or explicit override; production uses {@see resolveWhatsAppGatewayForToolSend()}.
     */
    protected ?WhatsAppGateway $whatsAppGatewayOverride = null;

    public function __construct(
        protected AssistantToolAuthorizationService $toolAuthorization,
        protected RehearsalChatOutbox $rehearsalChatOutbox,
    ) {}

    /**
     * @internal Testing: force a specific gateway for send_whatsapp_message (e.g. mock).
     */
    public function setWhatsAppGatewayOverride(?WhatsAppGateway $gateway): void
    {
        $this->whatsAppGatewayOverride = $gateway;
    }

    /**
     * Reset tool execution context (avoid leaking phone/team between requests; service may be singleton).
     */
    public function clearRequestContext(): void
    {
        $this->contextUserId = null;
        $this->contextTeamId = null;
        $this->contextCustomerPhone = null;
        $this->contextContactId = null;
        $this->contextGuestCartKey = null;
        $this->whatsappToolSingleCustomerSendPerTurn = false;
        $this->whatsappToolSendCount = 0;
        $this->whatsAppGatewayOverride = null;
        $this->recentContactIdsInRequest = [];
        $this->executedToolsInRequest = [];
        $this->toolOutputsInRequest = [];
        $this->internalCategoryAssignments = [];
        $this->displayMediaAttachments = [];
        $this->toonMetrics = ToonPayloadService::emptyMetrics();
    }

    /**
     * Product image attachments collected while tools ran (for admin/web chat UI).
     *
     * @return list<array{url: string, name: string, content_type: string|null, size: int|null}>
     */
    public function pullDisplayMediaAttachments(): array
    {
        $attachments = $this->displayMediaAttachments;
        $this->displayMediaAttachments = [];

        return $attachments;
    }

    /**
     * @return array{used_toon: bool, json_size: int, toon_size: int, json_tokens: int, toon_tokens: int, savings_percentage: float, tokens_saved: int}
     */
    public function consumeToonMetrics(): array
    {
        $metrics = $this->toonMetrics;
        $this->toonMetrics = ToonPayloadService::emptyMetrics();

        return $metrics;
    }

    public function wasToolExecuted(string $name): bool
    {
        return in_array($name, $this->executedToolsInRequest, true);
    }

    /**
     * @return list<string>
     */
    public function getExecutedToolsInRequest(): array
    {
        return $this->executedToolsInRequest;
    }

    /**
     * Outputs returned by tools this request, for use as a fallback reply.
     *
     * @return list<string>
     */
    public function getToolOutputsInRequest(): array
    {
        return $this->toolOutputsInRequest;
    }

    /**
     * @return list<string>
     */
    public function pullInternalCategoryAssignments(): array
    {
        $names = $this->internalCategoryAssignments;
        $this->internalCategoryAssignments = [];

        return $names;
    }

    private function recordExecutedTool(string $name): void
    {
        if (! in_array($name, $this->executedToolsInRequest, true))
        {
            $this->executedToolsInRequest[] = $name;
        }
    }

    /**
     * Set user and team context for tool execution when not in an HTTP auth context (e.g. WhatsApp webhook).
     * Optional customer phone (digits) links add_to_whatsapp_cart to the correct Cart session.
     * Optional contact id is the person in this thread (used when the model omits contact_id).
     * Optional guest key is the public conversation cart, absorbed once a contact or phone is known.
     */
    public function setRequestContext(?int $userId, ?int $teamId, ?string $customerPhoneDigits = null, ?int $contactId = null, ?string $guestCartKey = null): void
    {
        $this->contextUserId = $userId;
        $this->contextTeamId = $teamId;
        $this->contextCustomerPhone = $customerPhoneDigits !== null && $customerPhoneDigits !== ''
            ? WhatsAppCartSessionKey::fromPhone($customerPhoneDigits)
            : null;
        $this->contextContactId = $contactId !== null && $contactId > 0 ? $contactId : null;
        $guest = trim((string) $guestCartKey);
        $this->contextGuestCartKey = $guest !== '' ? $guest : null;

        if ($this->contextTeamId && $this->contextGuestCartKey && ($this->contextCustomerPhone || $this->contextContactId))
        {
            app(ShoppingCartService::class)->resolveCustomerCart(
                (int) $this->contextTeamId,
                $this->contextContactId,
                $this->contextCustomerPhone,
                $this->contextGuestCartKey,
            );
        }
    }

    public function setRehearsalDryRun(bool $dryRun): void
    {
        $this->rehearsalDryRun = $dryRun;
    }

    public function setRehearsalChatDelivery(bool $deliverToChat): void
    {
        $this->rehearsalChatDelivery = $deliverToChat;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function rehearsalReply(string $name, array $input, int $teamId): ?string
    {
        if ($this->rehearsalChatDelivery && $this->deliversToRehearsalChat($name, $input))
        {
            return null;
        }

        if (! $this->rehearsalDryRun)
        {
            return null;
        }

        $hosting = app(\App\Services\Hosting\HostingCustomerAssistantService::class);
        if ($name === 'request_hosting_upgrade')
        {
            $plan = trim((string) ($input['plan'] ?? $input['note'] ?? ''));
            if ($plan === '')
            {
                return null;
            }

            return $hosting->rehearseUpgrade(
                $teamId,
                $this->contextContactId,
                isset($input['domain']) ? (string) $input['domain'] : null,
                $plan,
            );
        }

        if ($name === 'manage_hosting_mailbox' || $name === 'manage_hosting_ftp')
        {
            $action = strtolower(trim((string) ($input['action'] ?? '')));
            if (in_array($action, ['', 'list', 'settings', 'disk'], true))
            {
                return null;
            }

            return 'Ensayo. No cambié Stripe ni el servidor.';
        }

        if (in_array($name, [
            'reset_cpanel_password',
            'create_contact',
            'update_contact',
            'assign_contact_to_category',
            'create_calendar_event',
            'update_calendar_event',
            'confirm_whatsapp_order',
            'add_to_whatsapp_cart',
            'send_whatsapp_message',
            'send_product_image',
            'send_contact_outreach',
            'send_client_access_link',
            'send_order_whatsapp_quote',
        ], true))
        {
            return 'Ensayo. No cambié Stripe ni el servidor.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function deliversToRehearsalChat(string $name, array $input): bool
    {
        if ($name === 'reset_cpanel_password' || $name === 'send_whatsapp_message')
        {
            return true;
        }

        if ($name !== 'manage_hosting_mailbox' && $name !== 'manage_hosting_ftp')
        {
            return false;
        }

        $action = strtolower(trim((string) ($input['action'] ?? '')));

        return in_array($action, ['create', 'reset_password'], true);
    }

    /**
     * Restrict {@see sendWhatsAppMessage()} to a single successful send per HTTP/tool turn (admin proactive opening).
     */
    public function setWhatsAppToolSingleCustomerSendPerTurn(bool $enabled): void
    {
        $this->whatsappToolSingleCustomerSendPerTurn = $enabled;
    }

    /**
     * @return array{0: User|null, 1: int|null}
     */
    private function resolveActingUserAndTeam(): array
    {
        $user = auth()->user();
        $teamId = $user?->currentTeam?->id;

        if ($user && $teamId)
        {
            return [$user, (int) $teamId];
        }

        $teamId = $this->contextTeamId ?? $teamId;
        if ($this->contextUserId !== null)
        {
            $contextUser = User::withoutGlobalScopes()->find($this->contextUserId);
            $team = $teamId !== null ? Team::withoutGlobalScopes()->find($teamId) : null;
            if ($contextUser !== null && $team !== null)
            {
                $contextUser->setRelation('currentTeam', $team);

                return [$contextUser, (int) $team->id];
            }
        }

        if ($teamId === null)
        {
            return [null, null];
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        $owner = $team?->user_id ? User::withoutGlobalScopes()->find($team->user_id) : null;
        if ($owner !== null && $team !== null)
        {
            $owner->setRelation('currentTeam', $team);

            return [$owner, (int) $team->id];
        }

        return [null, $teamId !== null ? (int) $teamId : null];
    }

    private function isWhatsAppInboundCustomer(User $actingUser, int $teamId): bool
    {
        if ($this->contextCustomerPhone === null || $this->contextCustomerPhone === '')
        {
            return false;
        }

        if ($this->contextUserId === null)
        {
            return true;
        }

        $contextUser = (int) $actingUser->id === (int) $this->contextUserId
            ? $actingUser
            : User::withoutGlobalScopes()->find($this->contextUserId);

        if ($contextUser === null)
        {
            return true;
        }

        return $this->toolAuthorization->usesCustomerAssistantPrompts($contextUser, $teamId);
    }

    /**
     * Resolve the gateway for assistant tool sends. Local driver must use the team's Baileys base URL and team_id
     * so outbound messages go through the correct socket (never the global container binding without team_id).
     */
    private function resolveWhatsAppGatewayForToolSend(): WhatsAppGateway
    {
        if ($this->whatsAppGatewayOverride !== null)
        {
            return $this->whatsAppGatewayOverride;
        }

        if ($this->contextTeamId !== null)
        {
            $team = Team::withoutGlobalScopes()->find($this->contextTeamId);
            if ($team !== null && $team->usesLocalWhatsApp() && $team->getWhatsAppServiceBaseUrl() !== '')
            {
                return new LocalWhatsAppGateway(
                    $team->getWhatsAppServiceBaseUrl(),
                    config('whatsapp.local.webhook_secret'),
                    $team->id,
                );
            }
        }

        return app(WhatsAppGateway::class);
    }

    /**
     * Tool definitions for Claude Messages API (name, description, input_schema).
     *
     * @return array<int, array{name: string, description: string, input_schema: array}>
     */
    public function getDefinitions(): array
    {
        $definitions = [
            [
                'name' => 'list_contact_categories',
                'description' => 'List all contact categories for the current team. Use this to show categories or to find a category name before creating or assigning contacts.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_contact_statuses',
                'description' => 'List CRM contact lifecycle statuses (estado del contacto), e.g. Lead, En seguimiento, Conversión, Perdido, Cliente, Finalizado. Use before create_message or update_message when the user wants to filter recipients by status; pass the exact name as contact_status_name.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'search_contacts',
                'description' => 'Search CRM contacts by name, email, or phone, and/or by creation date. Use BEFORE create_contact or create_calendar_event when the user names a person. For «contactos dados de alta ayer/esta semana» pass created_from/created_to (query optional). Never ask for a contact id. Do NOT use for company lookups: use search_clients.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'query' => ['type' => 'string', 'description' => 'Name, email, phone, or part of them. Optional when created_from/created_to are set.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max results (default 10, max 25)'],
                    ], AssistantDateRange::createdSchemaProperties('contactos')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'search_clients',
                'description' => 'Search billing clients / enterprises by name, email, phone, Stripe cus_…, and/or creation date. Use for «cliente», «empresa», «altas de clientes».',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'query' => ['type' => 'string', 'description' => 'Client name, email, phone, or Stripe code (cus_…). Optional when created_from/created_to are set.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max results (default 10, max 25)'],
                    ], AssistantDateRange::createdSchemaProperties('clientes')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'get_contact_detail',
                'description' => 'Get detailed information for one CRM contact including status, categories, notes, emotional sentiment (estado emocional), and purchase/support intent (intención). Provide contact_id when available; otherwise pass query (name, email, or phone).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID (preferred when known)'],
                        'query' => ['type' => 'string', 'description' => 'Name, email, or phone when contact_id is unknown'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'get_sentiment_summary',
                'description' => 'Team-wide distribution of contact emotional sentiment (estado emocional): Muy Negativo, Negativo, Neutral, Positivo, Muy Positivo — same chart as the dashboard. Use when they ask about sentimiento, humor, mood, estado emocional, or how contacts feel overall. Never say the CRM has no emotional state field.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_contacts_by_sentiment',
                'description' => 'List CRM contacts whose current sentiment matches a mood (id 1–5 or label like Negativo / Positivo). Use after get_sentiment_summary when they want who is angry, happy, etc.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'sentiment' => [
                            'type' => 'string',
                            'description' => 'Sentiment id (1-5) or label: Muy Negativo, Negativo, Neutral, Positivo, Muy Positivo (accents optional).',
                        ],
                        'limit' => ['type' => 'integer', 'description' => 'Max contacts (default 15, max 40)'],
                    ],
                    'required' => ['sentiment'],
                ],
            ],
            [
                'name' => 'get_intent_summary',
                'description' => 'Team-wide distribution of contact intent (intención del cliente): Comprar, Actualizar, Resolver, Cancelar, Otro, Poco clara — same as the dashboard intent widgets. Use for «intención», «quieren comprar», «quién quiere cancelar». Never say the CRM has no intent field.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_pipeline_contacts',
                'description' => 'List CRM contacts in Lead and En seguimiento, each with current sentiment and intent. Optional statuses and created_from/created_to for «leads de esta semana».',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'statuses' => ['type' => 'string', 'description' => 'Optional status names, for example "Lead, En seguimiento".'],
                        'limit' => ['type' => 'integer', 'description' => 'Max contacts (default 40, max 80)'],
                    ], AssistantDateRange::createdSchemaProperties('leads')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'group_contacts_by_phone_country',
                'description' => 'Group CRM contacts by phone calling-country code (+34 Spain, +54 Argentina, etc.). Use for geographic distribution, prefijo telefónico, país del móvil, or «agrupá los leads por país». Optional contact_status_name (e.g. Lead). Do NOT count contacts one-by-one; call this tool.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'contact_status_name' => [
                            'type' => 'string',
                            'description' => 'Optional CRM status filter; exact name from list_contact_statuses (e.g. Lead).',
                        ],
                        'limit' => [
                            'type' => 'integer',
                            'description' => 'Max contacts to scan (default 500, max 2000). Aggregation still returns country totals for the scanned set.',
                        ],
                    ], AssistantDateRange::createdSchemaProperties('contactos')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_contacts_by_intent',
                'description' => 'List CRM contacts whose current intent matches a key/label (buy/Comprar, update/Actualizar, work/Resolver, cancel/Cancelar, other/Otro, unclear/Poco clara). Use after get_intent_summary.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'intent' => [
                            'type' => 'string',
                            'description' => 'Intent id, key (buy, update, work, cancel, other, unclear) or Spanish label (Comprar, Actualizar, Resolver, Cancelar, Otro, Poco clara).',
                        ],
                        'limit' => ['type' => 'integer', 'description' => 'Max contacts (default 15, max 40)'],
                    ],
                    'required' => ['intent'],
                ],
            ],
            [
                'name' => 'summarize_client_conversation',
                'description' => 'Summarize the chats with a client or contact (WhatsApp, email, calls, meetings, notes). Use when they ask for a recap: «resumen de la charla con…», «de qué hablamos con el cliente X», «resumí la conversación». Pass query (name, email, phone, or company) or contact_id. Call it in the same turn and answer with the summary it returns. Do not say you cannot read the history.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID when known'],
                        'query' => ['type' => 'string', 'description' => 'Person or client name, email, or phone when contact_id is unknown'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'get_contact_last_touch',
                'description' => 'When was the last time this person contacted us (inbound) and when we last contacted them (outbound). Use for «cuándo me contactó X», «última vez que hablamos con…», «hace cuánto que no nos escribe». Resolve by contact_id or query (name/email/phone).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID when known'],
                        'query' => ['type' => 'string', 'description' => 'Name, email, or phone when contact_id is unknown'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_contacts_by_last_touch',
                'description' => 'List contacts by last inbound/outbound activity. direction=outbound + mode=stale: we have not contacted them in X days. direction=inbound + mode=stale: they have not contacted us in X days. mode=recent: touched within the last X days (e.g. who wrote to us recently).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'direction' => [
                            'type' => 'string',
                            'description' => 'outbound (we contacted them) or inbound (they contacted us)',
                            'enum' => ['outbound', 'inbound'],
                        ],
                        'days' => ['type' => 'integer', 'description' => 'Number of days (1-365)'],
                        'mode' => [
                            'type' => 'string',
                            'description' => 'stale (no touch in that many days, default) or recent (touched within that many days)',
                            'enum' => ['stale', 'recent'],
                        ],
                        'limit' => ['type' => 'integer', 'description' => 'Max contacts (default 20, max 40)'],
                    ],
                    'required' => ['direction', 'days'],
                ],
            ],
            [
                'name' => 'create_contact',
                'description' => 'Create a new contact. Provide at least name (full name is ok, e.g. Francisco Caballero); optionally email, phone, category name (created if missing), notes (stored in contact data JSON), and birthday (Y-m-d). Call search_contacts first when the user names someone. ALWAYS checks for an existing contact first (same email, phone, or matching full name) and returns that contact id instead of creating a duplicate.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Full name of the contact'],
                        'email' => ['type' => 'string', 'description' => 'Email address (optional)'],
                        'phone' => ['type' => 'string', 'description' => 'Phone number (optional)'],
                        'category_name' => ['type' => 'string', 'description' => 'Category name to assign; created if missing (optional)'],
                        'notes' => ['type' => 'string', 'description' => 'Free-text notes stored in contact data.notes (optional)'],
                        'birthday' => ['type' => 'string', 'description' => 'Birthday date Y-m-d (optional)'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'get_contact_categories',
                'description' => 'List the categories a contact belongs to. Use when the user asks "en qué categorías está", "qué categorías tiene", or which categories a contact is in.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID'],
                    ],
                    'required' => ['contact_id'],
                ],
            ],
            [
                'name' => 'assign_contact_to_category',
                'description' => 'Assign a contact to a category (adds the category without removing others). The category is created if it does not exist. Use when a team-flow routing rule matches (brand, Mercado Libre, etc.), even if the customer did not ask to be tagged. On WhatsApp, omit contact_id to tag the person in this chat. Optional color when creating the tag.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID. Optional on WhatsApp: defaults to the person in this chat.'],
                        'category_name' => ['type' => 'string', 'description' => 'Category name (created if missing)'],
                        'color' => ['type' => 'string', 'description' => 'Optional tag color when creating: hex #RRGGBB or azul, verde, amarillo'],
                    ],
                    'required' => ['category_name'],
                ],
            ],
            [
                'name' => 'update_contact',
                'description' => 'Update an existing contact. Provide contact_id and any of: phone, email, name, surname, notes (contact data.notes JSON), birthday (Y-m-d).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID to update'],
                        'phone' => ['type' => 'string', 'description' => 'Phone number (with country code, digits only). Optional.'],
                        'email' => ['type' => 'string', 'description' => 'Email address. Optional.'],
                        'name' => ['type' => 'string', 'description' => 'Full name. Optional.'],
                        'surname' => ['type' => 'string', 'description' => 'Surname/last name. Optional.'],
                        'notes' => ['type' => 'string', 'description' => 'Free-text notes stored in contact data.notes. Optional.'],
                        'birthday' => ['type' => 'string', 'description' => 'Birthday date Y-m-d. Optional.'],
                    ],
                    'required' => ['contact_id'],
                ],
            ],
            [
                'name' => 'create_contact_interaction',
                'description' => 'Schedule or record an activity on a contact timeline (call, email, meeting, note, WhatsApp). Use when they ask to agendar la actividad, anotar una llamada, or schedule a follow-up. Pass contact_id, or query with the person name. If they say «con el mismo» after a conversation summary, pass query "el mismo" and omit contact_id. type accepts Spanish: llamada, correo, reunión, nota, whatsapp. occurred_at is when it is scheduled (Y-m-d H:i:s). If they did not say when, do not call this yet: ask for the day and time.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID when known'],
                        'query' => ['type' => 'string', 'description' => 'Person name, email, phone, or "el mismo" for the client of the last summary'],
                        'type' => ['type' => 'string', 'description' => 'call, email, meeting, note, whatsapp, or Spanish: llamada, correo, reunión, nota'],
                        'subject' => ['type' => 'string', 'description' => 'Short title/subject (optional)'],
                        'body' => ['type' => 'string', 'description' => 'Details/notes for the interaction (optional)'],
                        'occurred_at' => ['type' => 'string', 'description' => 'When it is scheduled. Accepts Y-m-d H:i:s, Y-m-d, or ISO datetime (optional, default now)'],
                    ],
                    'required' => ['type'],
                ],
            ],
            [
                'name' => 'get_account_report',
                'description' => 'Get a short report: summary (counts of contacts and tasks), or list of contacts, or list of recent tasks.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'report_type' => [
                            'type' => 'string',
                            'description' => 'One of: summary, contacts, tasks',
                            'enum' => ['summary', 'contacts', 'tasks'],
                        ],
                    ],
                    'required' => ['report_type'],
                ],
            ],
            [
                'name' => 'get_financial_projection',
                'description' => 'Get invoiced financial projection for a calendar year: income, expenses, profit, margin, YoY comparison, top categories, average monthly profit. Based on invoice line items by category.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'year' => ['type' => 'integer', 'description' => 'Calendar year (default: current year)'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'get_financial_category_breakdown',
                'description' => 'Breakdown of invoiced amounts by category for a year. Use operation sell for revenue categories, buy for expense categories, both for combined view.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'year' => ['type' => 'integer', 'description' => 'Calendar year (default: current year)'],
                        'operation' => [
                            'type' => 'string',
                            'description' => 'sell (income), buy (expenses), or both',
                            'enum' => ['sell', 'buy', 'both'],
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'run_financial_growth_scenario',
                'description' => 'Calculate what is needed to reach a profit multiplier (e.g. 2 = double avg monthly profit, 5 = 5x). Returns monthly gap and equivalent % income increase or % expense decrease.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'multiplier' => ['type' => 'number', 'description' => 'Target multiple of average monthly profit (e.g. 2, 5)'],
                        'year' => ['type' => 'integer', 'description' => 'Base year for averages (default: current year)'],
                    ],
                    'required' => ['multiplier'],
                ],
            ],
            [
                'name' => 'get_invoice_summary',
                'description' => 'Team-wide accounting snapshot from local invoices: unpaid, overdue, collected (last 30 days), credit notes, and drafts — same KPI cards as the Facturas list. Use for «facturas impagas del equipo», «cuánto nos deben», «resumen de cobros», «estado de cuenta del mes» without naming a client.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_invoices',
                'description' => 'List team invoices (sales by default) with optional status filter, optional client, and optional issue-date range (invoices.date). Use for unpaid/overdue/collected/draft lists, «facturas de ayer/hoy/esta semana», or a client account («facturas de Toro Logística»). When the user asks by calendar day/period, set issued_from and issued_to (Y-m-d) from FECHA DE HOY and prefer filter=all unless they also ask only unpaid/overdue/etc. Prefer this over hosting_unpaid_invoices in staff Agent. Never invent amounts or payment URLs — paste tool results.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'filter' => [
                            'type' => 'string',
                            'description' => 'unpaid (default when no dates), overdue, collected, credit_notes, draft, or all. When issued_from/issued_to are set and filter is omitted, all is used.',
                            'enum' => ['unpaid', 'overdue', 'collected', 'credit_notes', 'draft', 'all'],
                        ],
                        ...AssistantDateRange::columnSchemaProperties('issued_from', 'issued_to', 'issue date (invoices.date)'),
                        'client_query' => [
                            'type' => 'string',
                            'description' => 'Optional client/enterprise name, email, phone, or Stripe cus_ code (same as search_clients).',
                        ],
                        'enterprise_id' => [
                            'type' => 'integer',
                            'description' => 'Optional enterprise id when already known from search_clients.',
                        ],
                        'limit' => [
                            'type' => 'integer',
                            'description' => 'Max rows to return (default 15, max 40).',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_cms_content',
                'description' => 'List CMS website content (entradas/posts and páginas/pages) for the current team to inform answers across channels (web chat, WhatsApp). Returns id, type, title, status and slug. Call this whenever the user asks about CMS, blog, páginas or entradas — never assume the CMS is empty without calling it. Published only for guests; content managers see all statuses unless status is filtered. Use search to filter by words.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'description' => 'Filter by type: post or page (optional)', 'enum' => ['post', 'page']],
                        'search' => ['type' => 'string', 'description' => 'Words to search in title/content (optional)'],
                        'status' => ['type' => 'string', 'description' => 'Content managers only: publish, draft, pending, private (optional; omit to list all statuses)'],
                        'limit' => ['type' => 'integer', 'description' => 'Max results (default 10, max 25)'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'get_cms_content',
                'description' => 'Get the full body of one CMS page or post by slug or id (title, content, excerpt, categories, status). Use this to answer questions with the site content. Non-published content is only returned to content managers.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Content id (preferred when known)'],
                        'slug' => ['type' => 'string', 'description' => 'Slug when id is unknown'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'create_cms_content',
                'description' => 'Create a CMS page or post (admins / content managers only). Provide title; optionally content (HTML), excerpt, status (publish or draft, default draft) and slug. Changes also sync to WordPress when configured.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'description' => 'post or page (default post)', 'enum' => ['post', 'page']],
                        'title' => ['type' => 'string', 'description' => 'Title'],
                        'content' => ['type' => 'string', 'description' => 'Body HTML (optional)'],
                        'excerpt' => ['type' => 'string', 'description' => 'Short excerpt, plain text (optional)'],
                        'status' => ['type' => 'string', 'description' => 'publish or draft (default draft)', 'enum' => ['publish', 'draft']],
                        'slug' => ['type' => 'string', 'description' => 'URL slug (optional; generated from title)'],
                    ],
                    'required' => ['title'],
                ],
            ],
            [
                'name' => 'update_cms_content',
                'description' => 'Update a CMS page or post (admins / content managers only). Provide id and any of: title, content (HTML), excerpt, slug.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Content id to update'],
                        'title' => ['type' => 'string', 'description' => 'New title (optional)'],
                        'content' => ['type' => 'string', 'description' => 'New body HTML (optional)'],
                        'excerpt' => ['type' => 'string', 'description' => 'New excerpt, plain text (optional)'],
                        'slug' => ['type' => 'string', 'description' => 'New URL slug (optional)'],
                    ],
                    'required' => ['id'],
                ],
            ],
            [
                'name' => 'set_cms_content_status',
                'description' => 'Publish or unpublish (set to draft) a CMS page or post (admins / content managers only).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Content id'],
                        'status' => ['type' => 'string', 'description' => 'publish or draft', 'enum' => ['publish', 'draft']],
                    ],
                    'required' => ['id', 'status'],
                ],
            ],
            [
                'name' => 'send_whatsapp_message',
                'description' => 'Send a WhatsApp now. Use when the user asks to send/message someone and you have a phone (digits with country code) but no CRM contact. If they are a contact, use send_contact_outreach instead. Call it in the same turn; do not only draft the text.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID (optional if phone is set)'],
                        'phone' => ['type' => 'string', 'description' => 'Phone number digits, e.g. 34612345678 (optional if contact_id is set)'],
                        'message' => ['type' => 'string', 'description' => 'Message text to send'],
                    ],
                    'required' => ['message'],
                ],
            ],
            [
                'name' => 'send_contact_outreach',
                'description' => 'Send a 1:1 email or WhatsApp to a CRM contact now and log it. Call this in the same turn the user asks to send, mail, or WhatsApp someone («enviá un mail», «mandale un WhatsApp», «avisale»). Not a draft and not a bulk campaign (create_message). Requires contact_id or query; channel email|whatsapp; message. For email, subject is required: if the user did not give one, invent a short subject and send.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer'],
                        'query' => ['type' => 'string', 'description' => 'Name/email/phone when contact_id unknown'],
                        'channel' => [
                            'type' => 'string',
                            'enum' => ['email', 'whatsapp'],
                        ],
                        'message' => ['type' => 'string'],
                        'subject' => ['type' => 'string', 'description' => 'Email subject (required for email)'],
                    ],
                    'required' => ['channel', 'message'],
                ],
            ],
            [
                'name' => 'send_client_access_link',
                'description' => 'Create/link a client portal user for a contact and send a signed login token link (email or WhatsApp). Use for «enviá acceso al cliente», «mandale el link de login», «acceso vía token». Never invent the URL — the tool generates it. Contact needs a real email for user creation; WhatsApp channel still needs phone.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer'],
                        'query' => ['type' => 'string'],
                        'channel' => [
                            'type' => 'string',
                            'enum' => ['email', 'whatsapp'],
                            'description' => 'Default email',
                        ],
                        'hours_valid' => ['type' => 'integer', 'description' => 'Token lifetime in hours (default 72, max 720)'],
                        'also_send_welcome_email' => [
                            'type' => 'boolean',
                            'description' => 'Also queue the password/welcome email (default false)',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'send_order_whatsapp_quote',
                'description' => 'Send a shop order quote/summary to the customer WhatsApp from an existing order_id. Use when they ask to send a pedido/cotización/orden by WhatsApp.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => ['type' => 'integer', 'description' => 'Shop order id'],
                    ],
                    'required' => ['order_id'],
                ],
            ],
            [
                'name' => 'create_task',
                'description' => 'Create a task and assign it. If the user names a person ("para Leticia", "que Leticia emita las facturas de Acme"), pass that first name in assignee and put the client and the action in title. Do this in the same turn. If assignee is omitted, the task is assigned to the current user. due_days is days from today.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Task title, including the client when they named one'],
                        'description' => ['type' => 'string', 'description' => 'Task description (optional)'],
                        'assignee' => ['type' => 'string', 'description' => 'Team member first name or email (optional). Example: Leticia'],
                        'responsible_email' => ['type' => 'string', 'description' => 'Same as assignee: first name or email (optional)'],
                        'due_days' => ['type' => 'integer', 'description' => 'Due date in days from today (default 7)'],
                    ],
                    'required' => ['title'],
                ],
            ],
            [
                'name' => 'search_tasks',
                'description' => 'Search team tasks by title and/or creation date. Use BEFORE update_task_status when the user names a task without an id. For «tareas creadas ayer» pass created_from/created_to (query optional).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'query' => ['type' => 'string', 'description' => 'Part of the task title. Optional when created_from/created_to are set.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max results (default 10, max 25)'],
                    ], AssistantDateRange::createdSchemaProperties('tareas')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_task_statuses',
                'description' => 'List kanban task statuses for the team (TO_DO, IN_PROGRESS, REVIEW, DONE with translated labels). Use before update_task_status when the target status is unclear.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'update_task_status',
                'description' => 'Move an existing task to another kanban column. Required task_id (from search_tasks / get_account_report). Status must be one of: TO_DO (por hacer), IN_PROGRESS (en progreso), REVIEW (en revisión), DONE (completada/finalizada) — keys or Spanish phrases.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'task_id' => ['type' => 'integer', 'description' => 'Task ID to update'],
                        'status' => [
                            'type' => 'string',
                            'description' => 'Target status: TO_DO | IN_PROGRESS | REVIEW | DONE, or Spanish/English phrase (finalizada, revisión, en progreso, por hacer)',
                        ],
                    ],
                    'required' => ['task_id', 'status'],
                ],
            ],
            [
                'name' => 'list_projects',
                'description' => 'List or search team projects. Optional query, status, created_from/created_to for «proyectos dados de alta esta semana». Returns id, client, status, responsible, and dates.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'query' => ['type' => 'string', 'description' => 'Part of the project name. Omit to list recent projects.'],
                        'status' => ['type' => 'string', 'description' => 'Optional status filter, Spanish or key.'],
                        'include_closed' => ['type' => 'boolean', 'description' => 'Include invoiced, not approved, and bonified projects. Default false.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max results (default 15, max 30).'],
                    ], AssistantDateRange::createdSchemaProperties('proyectos')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'update_project',
                'description' => 'Update a project name, description, dates, or responsible. project_id comes from list_projects. Does not change the budget amount. responsible_email must be a team member.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_id' => ['type' => 'integer', 'description' => 'Project id from list_projects'],
                        'name' => ['type' => 'string', 'description' => 'New project name'],
                        'description' => ['type' => 'string', 'description' => 'New description'],
                        'date_start' => ['type' => 'string', 'description' => 'Start date Y-m-d'],
                        'date_end' => ['type' => 'string', 'description' => 'End date Y-m-d'],
                        'responsible_email' => ['type' => 'string', 'description' => 'Email of the new responsible team member'],
                    ],
                    'required' => ['project_id'],
                ],
            ],
            [
                'name' => 'update_project_status',
                'description' => 'Change a project status. project_id comes from list_projects. Status is a Spanish label or key (En progreso, Aprobado, Finalizado, Para facturar, IN_PROGRESS). After the budget is approved, only the allowed later statuses can be set.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_id' => ['type' => 'integer', 'description' => 'Project id from list_projects'],
                        'status' => ['type' => 'string', 'description' => 'Target status in Spanish or as a key'],
                    ],
                    'required' => ['project_id', 'status'],
                ],
            ],
            [
                'name' => 'list_team_users',
                'description' => 'List team members (name and email) for task assignment or reference.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'get_my_profile',
                'description' => 'Get the current user\'s profile: name, email, phone, current team, and their role in that team. Use when the user asks for their profile, "mis datos", "mi perfil", "quién soy", or similar.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'commit_assistant_flow',
                'description' => 'After the user clearly chose what they need, lock this conversation to one team flow by routing_key (same format as module_prompts, e.g. invoices:collections or chat:assistant_presupuesto). Call once their intent is explicit; do not guess from vague greetings. Never echo FLOW_COMMITTED or the tool result in the user-visible reply — speak naturally after the call.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'routing_key' => [
                            'type' => 'string',
                            'description' => 'Exact routing key from the team flow list in system instructions (e.g. invoices:collections, products:chat_commerce).',
                        ],
                    ],
                    'required' => ['routing_key'],
                ],
            ],
            [
                'name' => 'check_calendar_availability',
                'description' => 'Check if the team calendar has events (busy slots) between start and end datetimes. Use ISO 8601 format like 2026-03-16T10:00:00.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'start' => ['type' => 'string', 'description' => 'Start datetime (Y-m-d H:i:s or ISO 8601).'],
                        'end' => ['type' => 'string', 'description' => 'End datetime (optional, defaults to one hour after start).'],
                    ],
                    'required' => ['start'],
                ],
            ],
            [
                'name' => 'create_calendar_event',
                'description' => 'Create an event in the team calendar. REQUIRED: pass start and end as local wall-clock times in Y-m-d H:i:s (e.g. 2026-06-10 14:00:00) or ISO 8601 with timezone. Refuses creation if another event overlaps that time (use check_calendar_availability first to suggest free slots). When the user says "today", "hoy", or "ahora", you MUST use the actual current date (YYYY-MM-DD) for that day — e.g. if today is 2026-03-16 and they say "hoy a las 15", use start 2026-03-16 15:00:00. Never use a different year or date unless the user explicitly states it. To invite CRM contacts, pass guest_contact_ids (array of contact ids from search/list) — do NOT only mention guests in notes. A public meet room is created automatically and returned as Meet link. Paste that exact link in the reply.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Event title'],
                        'start' => ['type' => 'string', 'description' => 'Start datetime: Y-m-d H:i:s (local wall clock) or ISO 8601. For "today"/"hoy" use the real current date (e.g. 2026-03-16).'],
                        'end' => ['type' => 'string', 'description' => 'End datetime: Y-m-d H:i:s (local wall clock) or ISO 8601. Same date as start when user says "today"/"hoy" unless they specify duration.'],
                        'guest_contact_ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                            'description' => 'Contact IDs to link as calendar guests (required when a CRM contact is the meeting guest — use id from create_contact or lookup).',
                        ],
                        'guest_name' => [
                            'type' => 'string',
                            'description' => 'Full name of a CRM contact guest (e.g. Francisco Caballero). Resolved to guest_contact_ids automatically if id is omitted.',
                        ],
                        'notes' => ['type' => 'string', 'description' => 'Optional notes (not for guest list — use guest_contact_ids)'],
                        'url' => ['type' => 'string', 'description' => 'Optional URL'],
                        'label' => ['type' => 'string', 'description' => 'Optional label such as Business, Personal, etc.'],
                        'location' => ['type' => 'string', 'description' => 'Optional location/place for the event (e.g. office, Zoom, address).'],
                    ],
                    'required' => ['title', 'start', 'end'],
                ],
            ],
            [
                'name' => 'list_calendar_events',
                'description' => 'List calendar events in a date range. Use this to find an event by title or date before updating or when the user asks what events they have. Returns event id, title, start and end so you can use the id in update_calendar_event.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'start' => ['type' => 'string', 'description' => 'Start of range (Y-m-d or Y-m-d H:i or ISO 8601).'],
                        'end' => ['type' => 'string', 'description' => 'End of range (Y-m-d or Y-m-d H:i or ISO 8601). Optional; defaults to 7 days after start.'],
                    ],
                    'required' => ['start'],
                ],
            ],
            [
                'name' => 'update_calendar_event',
                'description' => 'Update an existing calendar event. Use list_calendar_events first to get the event id when the user says "modifica el evento X" or "cambia la reunión de hoy". Pass event_id and only the fields to change (title, start, end, guest_contact_ids, notes, url, label, all_day). Use guest_contact_ids to link CRM contacts as guests — do not only write guest names in notes.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'event_id' => ['type' => 'integer', 'description' => 'ID of the event to update (from list_calendar_events).'],
                        'title' => ['type' => 'string', 'description' => 'New title (optional).'],
                        'start' => ['type' => 'string', 'description' => 'New start datetime Y-m-d H:i (local wall clock) or ISO 8601 (optional).'],
                        'end' => ['type' => 'string', 'description' => 'New end datetime (optional).'],
                        'guest_contact_ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                            'description' => 'Replace linked guest contacts with these contact IDs (optional).',
                        ],
                        'all_day' => ['type' => 'boolean', 'description' => 'Whether the event is all-day (optional).'],
                        'notes' => ['type' => 'string', 'description' => 'New notes (optional).'],
                        'url' => ['type' => 'string', 'description' => 'New URL (optional).'],
                        'label' => ['type' => 'string', 'description' => 'New label (optional).'],
                        'location' => ['type' => 'string', 'description' => 'New location/place (optional).'],
                    ],
                    'required' => ['event_id'],
                ],
            ],
            [
                'name' => 'create_ticket',
                'description' => 'Create a support ticket. Use when the user asks to open a ticket, "crear ticket", "abrir un ticket", or report an issue. Requires team tickets module. Subject and description required; priority optional (low, medium, high, urgent).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'subject' => ['type' => 'string', 'description' => 'Ticket subject/title'],
                        'description' => ['type' => 'string', 'description' => 'Ticket description or initial message'],
                        'priority' => [
                            'type' => 'string',
                            'description' => 'Priority: low, medium, high, or urgent (optional, default medium)',
                            'enum' => ['low', 'medium', 'high', 'urgent'],
                        ],
                    ],
                    'required' => ['subject', 'description'],
                ],
            ],
            [
                'name' => 'list_opportunity_stages',
                'description' => 'List CRM opportunity pipeline stages (slug and label). Use before create_opportunity if the user asks about stages or you need valid stage_slug values.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'create_opportunity',
                'description' => 'Create a CRM sales opportunity linked to an existing contact. Requires the opportunities module for the team. Required: contact_id (numeric id from contacts), name (short title). Optional: stage_slug (qualification, proposal, negotiation, won, lost — default qualification), opened_at (Y-m-d, default today), description, estimated_amount (number), offering_summary (text). Optional responsible_email only for team admins — otherwise the current user is set as responsible.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'contact_id' => ['type' => 'integer', 'description' => 'Contact ID in the CRM (same team)'],
                        'name' => ['type' => 'string', 'description' => 'Opportunity title'],
                        'stage_slug' => ['type' => 'string', 'description' => 'Pipeline stage slug from list_opportunity_stages (optional)'],
                        'opened_at' => ['type' => 'string', 'description' => 'Open date Y-m-d (optional, default today)'],
                        'description' => ['type' => 'string', 'description' => 'Longer description (optional)'],
                        'estimated_amount' => ['type' => 'number', 'description' => 'Estimated value (optional)'],
                        'offering_summary' => ['type' => 'string', 'description' => 'Free-text offering summary when no catalog product is linked (optional)'],
                        'responsible_email' => ['type' => 'string', 'description' => 'Assign to this team member by email (optional; admins only)'],
                    ],
                    'required' => ['contact_id', 'name'],
                ],
            ],
            [
                'name' => 'add_ticket_response',
                'description' => 'Add a reply to an existing support ticket (as admin/support). Use when the user asks to respond to a ticket, "responder al ticket X", or "contestá el ticket". Pass ticket_id and message. Optionally set is_internal_note to true for internal notes (admin only, not visible to client).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'ticket_id' => ['type' => 'integer', 'description' => 'ID of the ticket to reply to'],
                        'message' => ['type' => 'string', 'description' => 'Reply message text'],
                        'is_internal_note' => ['type' => 'boolean', 'description' => 'If true, add as internal note (admin only, not visible to client). Default false.'],
                    ],
                    'required' => ['ticket_id', 'message'],
                ],
            ],
            [
                'name' => 'list_templates',
                'description' => 'List email templates for the current team. Use when the user asks for templates, "lista de plantillas", "plantillas", or to choose one before activating/suspending or modifying. Returns id, name, status (active/suspended).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'create_template',
                'description' => 'Create a NEW email template from scratch only. Use ONLY when the user explicitly asks to create a new template (e.g. "crear plantilla", "nueva plantilla"). Do NOT use for modifying an existing template — use update_template or update_template_status instead, or direct the user to the editor link for content/design changes. Provide name; optionally ai_prompt for AI-generated HTML. Returns view and editor links.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Template name'],
                        'ai_prompt' => ['type' => 'string', 'description' => 'Optional: describe the template to generate HTML with AI (e.g. "Newsletter with logo and CTA button")'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'update_template_status',
                'description' => 'Activate or suspend an email template. Use when the user says "activar plantilla X", "suspender plantilla Y", "activar la plantilla", "desactivar la plantilla". Pass template_id and status: active or suspended.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'template_id' => ['type' => 'integer', 'description' => 'Template ID (from list_templates)'],
                        'status' => [
                            'type' => 'string',
                            'description' => 'active or suspended',
                            'enum' => ['active', 'suspended'],
                        ],
                    ],
                    'required' => ['template_id', 'status'],
                ],
            ],
            [
                'name' => 'update_template',
                'description' => 'Modify an EXISTING template (e.g. rename). Use when the user asks to change an existing template\'s name or details ("cambia el nombre", "renombrar plantilla"). Pass template_id (from list_templates) and name. If the user said "la plantilla" or "esa", use list_templates first to get the template_id. For HTML/design changes, tell the user to open the editor link — do not create a new template.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'template_id' => ['type' => 'integer', 'description' => 'Template ID to update'],
                        'name' => ['type' => 'string', 'description' => 'New template name (optional)'],
                    ],
                    'required' => ['template_id'],
                ],
            ],
            [
                'name' => 'list_messages',
                'description' => 'List campaign messages (News/campaigns) for the current team. Use when the user asks for "mensajes", "campañas", "lista de campañas", or to choose one before creating or editing. Returns id, name, channel (email/WhatsApp), template, category, status (active/inactive).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'create_assisted_newsletter',
                'description' => 'Create a Mailer News the same way as Crear News: the user brief (goal, audience, offer, tone) is written by the mailer generator into subject, preview and HTML, then saved paused. Use for «crear un newsletter», «armame un News», «newsletter asistido». Do NOT use create_message for this. Required: goal_type (newsletter, launch, promo, reactivate, event, onboarding, other — Spanish labels ok), goal (min 10), cta (min 3), audience (min 10), offer (min 10), tone (close, professional, urgent, educational — Cercano, Profesional, Urgente, Educativo). Optional: benefits, urgency, url, avoid, category_name, contact_status_name, send (default false; true only if they explicitly ask to start sending). Ask the missing step before calling. After success, show the returned subject and preview and the edit link. Do not paste the HTML. Do not say it was sent.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'goal_type' => ['type' => 'string', 'description' => 'newsletter, launch, promo, reactivate, event, onboarding, other. Spanish: Newsletter, Lanzamiento, Promoción, Reactivar, Evento, Bienvenida, Otro.'],
                        'goal' => ['type' => 'string', 'description' => 'What should happen after the send. Min 10 characters.'],
                        'cta' => ['type' => 'string', 'description' => 'Concrete reader action. Min 3 characters.'],
                        'audience' => ['type' => 'string', 'description' => 'Who the email talks to. Min 10 characters.'],
                        'offer' => ['type' => 'string', 'description' => 'The news or the offer. Min 10 characters.'],
                        'benefits' => ['type' => 'string', 'description' => 'Optional benefits.'],
                        'urgency' => ['type' => 'string', 'description' => 'Optional deadline or scarcity.'],
                        'url' => ['type' => 'string', 'description' => 'Optional link for the call to action.'],
                        'tone' => ['type' => 'string', 'description' => 'close, professional, urgent, educational. Spanish: Cercano, Profesional, Urgente, Educativo.'],
                        'avoid' => ['type' => 'string', 'description' => 'Optional things the email must not say.'],
                        'category_name' => ['type' => 'string', 'description' => 'Optional contact category audience. Omit for everyone.'],
                        'contact_status_name' => ['type' => 'string', 'description' => 'Optional CRM contact status audience. Omit for everyone.'],
                        'send' => ['type' => 'boolean', 'description' => 'Start sending. Default false: the News is saved paused.'],
                    ],
                    'required' => ['goal_type', 'goal', 'cta', 'audience', 'offer', 'tone'],
                ],
            ],
            [
                'name' => 'create_paid_ad',
                'description' => 'Create a draft paid ad for Google Ads (AdWords) and/or ChatGPT Ads, the same campaign the Ads app creates. Use when they ask to create an ad, campaña de Google, AddWords, or anuncio de ChatGPT. Required: platforms (google_ads, chatgpt, or both), name, objective (traffic, leads, sales, awareness, engagement, app_promotion; Spanish ok), budget_amount. Optional: budget_type daily|lifetime (default daily), currency (default EUR), headline, body, url, start_at, end_at. Does not publish. If the account is not connected, say so and do not invent a live ad.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'platforms' => ['type' => 'string', 'description' => 'google_ads, chatgpt, or both. Spanish: Google Ads, AdWords, ChatGPT.'],
                        'name' => ['type' => 'string', 'description' => 'Campaign name.'],
                        'objective' => ['type' => 'string', 'description' => 'traffic, leads, sales, awareness, engagement, app_promotion.'],
                        'budget_amount' => ['type' => 'number', 'description' => 'Budget amount.'],
                        'budget_type' => ['type' => 'string', 'description' => 'daily or lifetime. Default daily.'],
                        'currency' => ['type' => 'string', 'description' => 'EUR, USD or ARS. Default EUR.'],
                        'headline' => ['type' => 'string', 'description' => 'Ad headline.'],
                        'body' => ['type' => 'string', 'description' => 'Ad text.'],
                        'url' => ['type' => 'string', 'description' => 'Landing page URL.'],
                        'start_at' => ['type' => 'string', 'description' => 'Optional start Y-m-d H:i:s.'],
                        'end_at' => ['type' => 'string', 'description' => 'Optional end Y-m-d H:i:s.'],
                    ],
                    'required' => ['platforms', 'name', 'objective', 'budget_amount'],
                ],
            ],
            [
                'name' => 'get_paid_ad_metrics',
                'description' => 'Return paid-ad metrics and a chart like analytics. Use for «métricas», «cómo van los ads», «gráfico de Google Ads» or ChatGPT Ads. Optional platforms (google_ads, chatgpt, or all) and days (default 7, max 90). The reply must keep the chart the tool attaches. Summarize clicks, impressions, spend and CTR in one or two sentences.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'platforms' => ['type' => 'string', 'description' => 'google_ads, chatgpt, both, or all. Default all.'],
                        'days' => ['type' => 'integer', 'description' => 'How many days back. Default 7, max 90.'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'create_message',
                'description' => 'Create a classic campaign that already has a template. A guided newsletter (Crear News) uses create_assisted_newsletter, not this tool. Use ONLY when the user explicitly wants a new classic campaign ("crear mensaje", "crear email masivo", "crear campaña") and a template. Do NOT use for an assisted newsletter. Do NOT use to change an existing campaign — use update_message or update_message_status. BEFORE calling this tool: if the user has not already given all of (1) subject/title for the campaign, (2) recipient filters — optional contact category (category_name from list_contact_categories) and/or optional CRM contact status (contact_status_name from list_contact_statuses: Lead, En seguimiento, Conversión, Perdido, Cliente, Finalizado, etc.), or they clearly want all contacts with neither filter, and (3) what they want to communicate (short summary for the text / preview field), ask them in one friendly message — do not guess names. Map (1) to name, (3) to text (min 3 chars). Call list_templates first; pick template_id from the list (match channel to email vs whatsapp). If the user did not choose a template, you may use the first suitable active template for that channel after listing. Optional: category_name, contact_status_name, active (default false). After success, say they are being taken to the editor to continue. In user-facing summaries (especially Spanish), never label sending on/off as bare "Estado" — that is ambiguous with CRM contact status; say campaign sending on/off, envío activo/pausado, or campaña pausada.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Campaign subject/title (asunto del envío)'],
                        'template_id' => ['type' => 'integer', 'description' => 'Template ID (from list_templates)'],
                        'channel' => [
                            'type' => 'string',
                            'description' => 'Channel: email or whatsapp',
                            'enum' => ['email', 'whatsapp'],
                        ],
                        'text' => ['type' => 'string', 'description' => 'What to communicate: short summary or alternative/preview text (required, min 3 chars; user may refine in the editor after)'],
                        'category_name' => ['type' => 'string', 'description' => 'Optional audience filter: contact category/segment (use list_contact_categories for exact names). Independent from CRM contact status.'],
                        'contact_status_name' => ['type' => 'string', 'description' => 'Optional audience filter: CRM contact lifecycle status — exact name from list_contact_statuses (e.g. Lead, En seguimiento, Conversión, Perdido, Cliente, Finalizado). Not campaign sending on/off.'],
                        'active' => ['type' => 'boolean', 'description' => 'If true, campaign sending is enabled (default false: sending paused until enabled in Messages/News)'],
                    ],
                    'required' => ['name', 'template_id', 'channel', 'text'],
                ],
            ],
            [
                'name' => 'update_message_status',
                'description' => 'Enable or pause campaign sending (whether the newsletter/campaign delivers). Not the same as CRM contact status. Use when the user says "detener la campaña X", "pausar mensaje", "activar la campaña Y", "parar el mensaje". Pass message_id (from list_messages) and status: active or paused. Paused stops deliveries; active allows sending per rules.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'message_id' => ['type' => 'integer', 'description' => 'Campaign message ID (from list_messages)'],
                        'status' => [
                            'type' => 'string',
                            'description' => 'Campaign sending: active (deliveries allowed) or paused (stopped)',
                            'enum' => ['active', 'paused'],
                        ],
                    ],
                    'required' => ['message_id', 'status'],
                ],
            ],
            [
                'name' => 'update_message',
                'description' => 'Update an EXISTING campaign message: optional contact category, optional CRM contact-status filter (estado del contacto: Lead, En seguimiento, etc. from list_contact_statuses), and/or campaign sending on/off. "Contact status" in tool args is the CRM lifecycle audience filter, not whether the campaign sends. Use when the user asks to change the current/last campaign. Do NOT use create_message for these — use list_messages to get message_id, then update_message. Pass message_id (required); optionally category_name, contact_status_name, status (active = sending on, paused = sending off).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'message_id' => ['type' => 'integer', 'description' => 'Campaign message ID to update (from list_messages)'],
                        'category_name' => ['type' => 'string', 'description' => 'Optional new contact category audience filter (use list_contact_categories)'],
                        'contact_status_name' => ['type' => 'string', 'description' => 'Optional CRM contact lifecycle filter; exact name from list_contact_statuses (e.g. Lead, Perdido). Not campaign sending on/off'],
                        'status' => [
                            'type' => 'string',
                            'description' => 'Campaign sending: active or paused (optional; not CRM contact status)',
                            'enum' => ['active', 'paused'],
                        ],
                    ],
                    'required' => ['message_id'],
                ],
            ],
            [
                'name' => 'list_product_catalog',
                'description' => 'Browse the team catalog. With no category_name, a large catalog returns category counts only (never every SKU). Pass category_name to list a few products in that category. Use search_products when the customer names a part. Use when they ask for catalog, "catálogo", "productos", or "qué venden".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'category_name' => ['type' => 'string', 'description' => 'Optional: only products in categories whose name contains this text'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'create_shop_order',
                'description' => 'Open a shop order or a presupuesto for a client. For a presupuesto, set quote true and pass client (contact name, email, phone, or "el mismo") plus products with name, quantity, and variant (size, color, or SKU). Prices come from that variant. If a product has several variants and variant is missing, the tool lists them and does not create anything: ask which one. Without client, it quotes the written product names. Tell the number, each line, and the total. Do not invent prices.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'client' => ['type' => 'string', 'description' => 'Client or contact name, email, phone, or "el mismo".'],
                        'quote' => ['type' => 'boolean', 'description' => 'True when this is a presupuesto for the client, not a confirmed order.'],
                        'products' => [
                            'type' => 'array',
                            'description' => 'Products to put on the order.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string', 'description' => 'Product name.'],
                                    'quantity' => ['type' => 'number', 'description' => 'Quantity. Defaults to 1.'],
                                    'variant' => ['type' => 'string', 'description' => 'Variant label or SKU, for example "Rojo / M" or "ROJO-M".'],
                                ],
                                'required' => ['name'],
                            ],
                        ],
                    ],
                    'required' => ['products'],
                ],
            ],
            [
                'name' => 'price_shop_products',
                'description' => 'Look up shop catalog prices for products the customer wants quoted. Pass each product name exactly as the customer wrote it, plus quantity. Includes draft and published products. Use the returned price. If a line says it is not in the shop, tell the customer that. Do not ask the customer for a unit price.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'products' => [
                            'type' => 'array',
                            'description' => 'Products to price.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string', 'description' => 'Product name exactly as the customer wrote it.'],
                                    'quantity' => ['type' => 'number', 'description' => 'Quantity. Defaults to 1.'],
                                ],
                                'required' => ['name'],
                            ],
                        ],
                    ],
                    'required' => ['products'],
                ],
            ],
            [
                'name' => 'search_products',
                'description' => 'Search sellable products by natural language, name fragments or internal code (SKU). Pass the customer request as-is (e.g. "bujía para un gol", "abrazadera 12 x 22"). Returns id, name, code, category, and price only when the store shows prices.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Customer wording, product name fragment, or exact/partial code'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'send_product_image',
                'description' => 'Send this product\'s catalog photo to the current WhatsApp customer. Use when they ask for the photo, image, or "foto" of a product you already showed and has_image is true. If they omit the name, use the last product. Do not invent a photo if this tool says there is none.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => 'integer', 'description' => 'Product database id (from list_product_catalog or search_products)'],
                        'product_code' => ['type' => 'string', 'description' => 'Product SKU/code (case-insensitive match)'],
                        'product_name' => ['type' => 'string', 'description' => 'Product name (partial match, first hit)'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'add_to_whatsapp_cart',
                'description' => 'Add a product to the WhatsApp customer\'s shopping cart. Use when they confirm after you offered a product: "sí", "dale", "agregalo", "agregame", "agregame 2", "poneme 2", "quiero 2". Pass quantity when they say how many. If they omit the name, pass the last product_id from search_products (or omit identifiers to use that last product). Never tell a WhatsApp customer to write to another phone number. Pass at most one of: product_id, product_code, or product_name.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => 'integer', 'description' => 'Product database id (from list_product_catalog or search_products)'],
                        'product_code' => ['type' => 'string', 'description' => 'Product SKU/code (case-insensitive match)'],
                        'product_name' => ['type' => 'string', 'description' => 'Product name (partial match, first hit)'],
                        'quantity' => ['type' => 'integer', 'description' => 'Quantity (default 1, min 1)'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'view_whatsapp_cart',
                'description' => 'Show the WhatsApp customer\'s current shopping cart (items, quantities, total). Use when they ask to see the cart ("carrito", "quiero ver mi carrito"). Never say you cannot show it and never give another WhatsApp number. If the cart is empty, say so and offer to add with add_to_whatsapp_cart.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'get_store_info',
                'description' => 'Get the team stores customers can visit: opening hours, payment methods, delivery/pickup, address, phone, WhatsApp, maps, delivery notes, and other customer notes. Call this when they ask horario, horarios, abierto, pagos, medios de pago, entrega, envío, retiro, dirección, dónde quedan, or similar. Never say you lack this information without calling this tool in the same turn.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'confirm_whatsapp_order',
                'description' => 'Create a real shop order from the WhatsApp cart and empty the cart. Call this when the customer confirms the purchase: finalizar, sí, dale, confirmo, retiro, envío. Never tell them the order is confirmed unless this tool returned an order number in this turn. Optional: fulfillment_type (pickup or delivery) and payment_method (cash, bank_transfer, card, mercadopago, qr, paypal, bizum).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'fulfillment_type' => [
                            'type' => 'string',
                            'description' => 'pickup (retiro en el local) or delivery (envío a domicilio)',
                            'enum' => ['pickup', 'delivery'],
                        ],
                        'payment_method' => [
                            'type' => 'string',
                            'description' => 'How they will pay, from the store enabled methods',
                            'enum' => ['cash', 'bank_transfer', 'card', 'mercadopago', 'qr', 'paypal', 'bizum'],
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_my_hosting',
                'description' => 'List every subscription of this contact, grouped by category (hosting, domains, certificates, email, and the rest), with the domain from metadata, status, price and next date. A hosting line also includes the server account. Other categories are not hosting accounts. Deactivated subscriptions are visible and must not be changed. Call this only when they ask which hosting, plans, domains, or subscriptions they have. Do not call it for a greeting or for one domain\'s disk space.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                ],
            ],
            [
                'name' => 'hosting_disk',
                'description' => 'Disk space of the hosting account for one domain, not of one email mailbox. Pass the domain they named. For a mailbox (casilla, noreply@domain) use manage_hosting_mailbox action disk. Read the server account even when the hosting subscription is cancelled or unpaid, and mention that status. A non-hosting subscription has no server disk. Do not invent a number. Do not list the other subscriptions.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'domain' => [
                            'type' => 'string',
                            'description' => 'The domain they asked about, such as masbcr.com.ar',
                        ],
                    ],
                    'required' => ['domain'],
                ],
            ],
            [
                'name' => 'reset_cpanel_password',
                'description' => 'Reset the cPanel login password for the contact\'s hosting and send the new access details to the person writing in this chat. Only for cPanel. A cancelled subscription still allows this when the server account is not suspended. If the account is suspended, say so and change nothing. If they have several domains, pass domain. Do not invent or repeat the password when the tool says it was already sent. Do not invent a contact email or phone.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'domain' => [
                            'type' => 'string',
                            'description' => 'Hosting domain, required only when the contact has more than one',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'manage_hosting_mailbox',
                'description' => 'cPanel email for the contact\'s hosting. A cancelled subscription still allows this when the server account is not suspended. If the account is suspended, say so and change nothing. list without domain returns every open domain. create, reset_password and settings need one domain, or an account like name@domain. disk reports that mailbox quota, not the hosting plan; pass the address, and if they say "esta casilla" use the mailbox from the conversation. New passwords are sent to the person writing in this chat. Do not invent mailboxes or a contact email or phone. If the tool says there are several domains, ask which one.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'action' => [
                            'type' => 'string',
                            'enum' => ['list', 'create', 'reset_password', 'settings', 'disk'],
                        ],
                        'account' => [
                            'type' => 'string',
                            'description' => 'Mailbox local part or full address. Required except for list. For disk, the mailbox they mean, including "esta casilla" from the thread.',
                        ],
                        'domain' => [
                            'type' => 'string',
                            'description' => 'Hosting domain when the contact has more than one',
                        ],
                    ],
                    'required' => ['action'],
                ],
            ],
            [
                'name' => 'manage_hosting_ftp',
                'description' => 'cPanel FTP for the contact\'s hosting. A cancelled subscription still allows this when the server account is not suspended. If the account is suspended, say so and change nothing. list, create, reset_password or settings (host, port, user, directory). New passwords are sent to the person writing in this chat.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'action' => [
                            'type' => 'string',
                            'enum' => ['list', 'create', 'reset_password', 'settings'],
                        ],
                        'account' => [
                            'type' => 'string',
                            'description' => 'FTP user, without @domain. Required except for list.',
                        ],
                        'domain' => [
                            'type' => 'string',
                            'description' => 'Hosting domain when the contact has more than one',
                        ],
                    ],
                    'required' => ['action'],
                ],
            ],
            [
                'name' => 'hosting_dns',
                'description' => 'DNS of the WhatsApp contact\'s hosting: nameservers, A and MX. Read only, do not change records. If they have several domains and do not name one, return every domain. Call this when they ask about DNS, nameservers, or where the domain points.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'domain' => [
                            'type' => 'string',
                            'description' => 'One domain when they name it. Omit to list every domain they have.',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'hosting_product_info',
                'description' => 'Public REVISION ALPHA pages for a product the customer asks about. Paste the returned links, including the stack page when present. Do not invent URLs or prices. Call this when they ask for information, a brochure, or the technical sheet of hosting, WordPress, cloud, dedicated servers, Emailer, or another listed product.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'product' => [
                            'type' => 'string',
                            'description' => 'The product they asked about, in their words. Omit to list every public page.',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'hosting_google_mail',
                'description' => 'Explain how to use the domain email in Gmail / Google Workspace: verification TXT, MX smtp.google.com, SPF and DKIM. Include the current MX. Do not change DNS and do not invent the Google verification or DKIM token. Call this when they want to configure mail in Google.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'domain' => [
                            'type' => 'string',
                            'description' => 'One domain when they name it. Omit to include every domain they have.',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'hosting_unpaid_invoices',
                'description' => 'Invoices of the contact in this chat: the latest ones (paid and unpaid), the pending balance, and a payment link for each open invoice. Call this for facturas, últimas facturas, saldo, deuda, or a payment link. Never say you cannot list invoices and never send them to a website. Paste the lines and links the tool returns. Do not invent amounts or URLs. Pass limit when they ask for a number, such as the last 3.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => [
                            'type' => 'integer',
                            'description' => 'How many recent invoices to list. Default 5. Use the number they asked for.',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'request_hosting_upgrade',
                'description' => 'Change the contact hosting plan on both the cPanel server and the Stripe subscription. Without plan, list the real Stripe prices and server packages and change nothing. With plan, apply that named plan. Do not invent a price.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'domain' => [
                            'type' => 'string',
                            'description' => 'Hosting domain when the contact has more than one',
                        ],
                        'plan' => [
                            'type' => 'string',
                            'description' => 'Plan the customer chose, using a name returned by a previous call. Omit to list options without changing anything.',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_client_hosting',
                'description' => 'Staff: list hosting subscriptions for a billing client by name/cus_ code, enterprise_id, contact_id, or domain. Use in admin Agent when there is no WhatsApp contact thread. Prefer this over list_my_hosting for operators.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'client_query' => ['type' => 'string', 'description' => 'Client/enterprise name or Stripe cus_ code'],
                        'enterprise_id' => ['type' => 'integer', 'description' => 'Enterprise id from search_clients'],
                        'contact_id' => ['type' => 'integer', 'description' => 'CRM contact id linked to the client'],
                        'domain' => ['type' => 'string', 'description' => 'Hosting domain, e.g. acme.com'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_hosting_plans',
                'description' => 'Staff: list available hosting upgrade/downgrade plans for a domain (Stripe + server packages). Does not change anything. Pass domain.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'domain' => ['type' => 'string', 'description' => 'Hosting domain, e.g. acme.com'],
                    ],
                    'required' => ['domain'],
                ],
            ],
            [
                'name' => 'switch_client_hosting_plan',
                'description' => 'Staff: change hosting plan for a domain on Stripe and the server. Call list_hosting_plans first. Pass domain and plan name. Set preview true to simulate without changes.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'domain' => ['type' => 'string', 'description' => 'Hosting domain'],
                        'plan' => ['type' => 'string', 'description' => 'Plan name from list_hosting_plans'],
                        'preview' => ['type' => 'boolean', 'description' => 'If true, only preview (default false)'],
                    ],
                    'required' => ['domain'],
                ],
            ],
            [
                'name' => 'list_tickets',
                'description' => 'Staff: list team support tickets. Filter by status, priority, assigned, and created_from/created_to («tickets de ayer»).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'status' => [
                            'type' => 'string',
                            'enum' => ['open', 'in_progress', 'waiting_client', 'closed'],
                        ],
                        'priority' => [
                            'type' => 'string',
                            'enum' => ['low', 'medium', 'high', 'urgent'],
                        ],
                        'assigned' => [
                            'type' => 'string',
                            'description' => 'me, unassigned, or all (default all)',
                            'enum' => ['me', 'unassigned', 'all'],
                        ],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows (default 15, max 40)'],
                    ], AssistantDateRange::createdSchemaProperties('tickets')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'search_tickets',
                'description' => 'Staff: search tickets by subject/description and optional created_from/created_to.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'query' => ['type' => 'string', 'description' => 'Words to find in subject or description. Optional when created_from/created_to are set.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows (default 15, max 40)'],
                    ], AssistantDateRange::createdSchemaProperties('tickets')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'list_services',
                'description' => 'List team services (altas / suscripciones de servicio) with optional client and created_from/created_to. Use for «servicios dados de alta ayer», «altas de este mes», «servicios de Acme».',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => array_merge([
                        'client_query' => ['type' => 'string', 'description' => 'Optional client/enterprise name, email, phone, or cus_ code.'],
                        'enterprise_id' => ['type' => 'integer', 'description' => 'Optional enterprise id when known.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows (default 15, max 40)'],
                    ], AssistantDateRange::createdSchemaProperties('servicios')),
                    'required' => [],
                ],
            ],
            [
                'name' => 'get_ticket',
                'description' => 'Staff: ticket detail plus recent replies. Pass ticket_id.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'ticket_id' => ['type' => 'integer', 'description' => 'Ticket id'],
                    ],
                    'required' => ['ticket_id'],
                ],
            ],
            [
                'name' => 'update_ticket_status',
                'description' => 'Staff: set ticket status to open, in_progress, waiting_client, or closed.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'ticket_id' => ['type' => 'integer'],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['open', 'in_progress', 'waiting_client', 'closed'],
                        ],
                    ],
                    'required' => ['ticket_id', 'status'],
                ],
            ],
            [
                'name' => 'assign_ticket',
                'description' => 'Staff: assign a ticket to a team member (user_id from list_team_users, or assignee_email). Pass assigned_to null / omit with clear=true to unassign.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'ticket_id' => ['type' => 'integer'],
                        'user_id' => ['type' => 'integer', 'description' => 'Assignee user id'],
                        'assignee_email' => ['type' => 'string', 'description' => 'Assignee email if user_id unknown'],
                        'clear' => ['type' => 'boolean', 'description' => 'If true, unassign the ticket'],
                    ],
                    'required' => ['ticket_id'],
                ],
            ],
        ];

        if (config('knowledge.rag_enabled'))
        {
            $definitions[] = [
                'name' => 'search_team_knowledge',
                'description' => 'Semantic search over team knowledge: in-app help, published CMS pages, and project notes. Use for documentation and unstructured content. Do NOT use for invoices, balances, clients, or CRM records — those have dedicated tools (list_invoices, search_clients, search_contacts).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Natural language question or keywords'],
                        'limit' => ['type' => 'integer', 'description' => 'Max chunks to return (default 8, max 20)'],
                    ],
                    'required' => ['query'],
                ],
            ];
        }

        return $definitions;
    }

    /**
     * Execute a tool by name and return a short text result for Claude.
     * User and team are resolved from auth() or from setRequestContext() (e.g. WhatsApp).
     * CRM-only WhatsApp contacts have no Humano user: tools run as the team owner.
     */
    public function execute(string $name, array $input): string
    {
        [$user, $teamId] = $this->resolveActingUserAndTeam();

        if (! $teamId)
        {
            return 'Error: No team is configured for this conversation.';
        }

        if (! $user)
        {
            return 'Error: The team has no owner to run this action.';
        }

        $denied = $this->toolAuthorization->denyReasonForTool(
            $name,
            $user,
            $teamId,
            $this->isWhatsAppInboundCustomer($user, $teamId),
        );
        if ($denied !== null)
        {
            return $denied;
        }

        $rehearsal = $this->rehearsalReply($name, $input, $teamId);
        if ($rehearsal !== null)
        {
            return $rehearsal;
        }

        $this->recordExecutedTool($name);
        $startedAt = microtime(true);

        try
        {
            $result = match ($name)
            {
                'list_contact_categories' => $this->listContactCategories($teamId),
                'list_contact_statuses' => $this->listContactStatuses(),
                'get_contact_categories' => $this->getContactCategories($teamId, $user, $input),
                'search_contacts' => $this->searchContacts($teamId, $user, $input),
                'search_clients' => $this->searchClients($teamId, $user, $input),
                'get_contact_detail' => $this->getContactDetail($teamId, $user, $input),
                'get_sentiment_summary' => $this->getSentimentSummary($teamId, $user),
                'list_contacts_by_sentiment' => $this->listContactsBySentiment($teamId, $user, $input),
                'get_intent_summary' => $this->getIntentSummary($teamId, $user),
                'list_pipeline_contacts' => $this->listPipelineContacts($teamId, $user, $input),
                'group_contacts_by_phone_country' => $this->groupContactsByPhoneCountry($teamId, $user, $input),
                'list_contacts_by_intent' => $this->listContactsByIntent($teamId, $user, $input),
                'summarize_client_conversation' => $this->summarizeClientConversation($teamId, $user, $input),
                'get_contact_last_touch' => $this->getContactLastTouch($teamId, $user, $input),
                'list_contacts_by_last_touch' => $this->listContactsByLastTouch($teamId, $user, $input),
                'create_contact' => $this->createContact($teamId, $user, $input),
                'assign_contact_to_category' => $this->assignContactToCategory($teamId, $user, $input),
                'update_contact' => $this->updateContact($teamId, $user, $input),
                'create_contact_interaction' => $this->createContactInteraction($teamId, $user, $input),
                'get_account_report' => $this->getAccountReport($teamId, $input),
                'get_financial_projection' => $this->getFinancialProjection($teamId, $input),
                'get_financial_category_breakdown' => $this->getFinancialCategoryBreakdown($teamId, $input),
                'run_financial_growth_scenario' => $this->runFinancialGrowthScenario($teamId, $input),
                'get_invoice_summary' => $this->getInvoiceSummary($teamId, $user),
                'list_invoices' => $this->listInvoices($teamId, $user, $input),
                'list_services' => $this->listServices($teamId, $user, $input),
                'send_whatsapp_message' => $this->sendWhatsAppMessage($user, $input),
                'send_contact_outreach' => $this->sendContactOutreach($teamId, $user, $input),
                'send_client_access_link' => $this->sendClientAccessLink($teamId, $user, $input),
                'send_order_whatsapp_quote' => $this->sendOrderWhatsAppQuote($teamId, $user, $input),
                'create_task' => $this->createTask($teamId, $user->id, $input),
                'search_tasks' => $this->searchTasks($teamId, $input),
                'list_task_statuses' => $this->listTaskStatuses(),
                'update_task_status' => $this->updateTaskStatus($teamId, $user, $input),
                'list_projects' => $this->listProjects($teamId, $input),
                'update_project' => $this->updateProject($teamId, $input),
                'update_project_status' => $this->updateProjectStatus($teamId, $input),
                'list_team_users' => $this->listTeamUsers($teamId),
                'get_my_profile' => $this->getMyProfile($user, $teamId),
                'commit_assistant_flow' => $this->commitAssistantFlow($teamId, $input),
                'check_calendar_availability' => $this->checkCalendarAvailability($teamId, $input),
                'create_calendar_event' => $this->createCalendarEvent($teamId, $input),
                'list_calendar_events' => $this->listCalendarEvents($teamId, $input),
                'update_calendar_event' => $this->updateCalendarEvent($teamId, $input),
                'create_ticket' => $this->createTicket($teamId, $user, $input),
                'list_opportunity_stages' => $this->listOpportunityStages(),
                'create_opportunity' => $this->createOpportunity($teamId, $user, $input),
                'add_ticket_response' => $this->addTicketResponse($teamId, $user, $input),
                'list_templates' => $this->listTemplates($teamId),
                'create_template' => $this->createTemplate($teamId, $user->id, $input),
                'update_template_status' => $this->updateTemplateStatus($teamId, $user, $input),
                'update_template' => $this->updateTemplate($teamId, $user, $input),
                'list_messages' => $this->listMessages($teamId),
                'create_assisted_newsletter' => $this->createAssistedNewsletter($teamId, $user, $input),
                'create_paid_ad' => $this->createPaidAd($teamId, $user, $input),
                'get_paid_ad_metrics' => $this->getPaidAdMetrics($teamId, $user, $input),
                'create_message' => $this->createMessage($teamId, $user, $input),
                'update_message_status' => $this->updateMessageStatus($teamId, $user, $input),
                'update_message' => $this->updateMessage($teamId, $user, $input),
                'list_product_catalog' => $this->listProductCatalog($teamId, $input),
                'search_products' => $this->searchProducts($teamId, $input),
                'price_shop_products' => $this->priceShopProducts($teamId, $input),
                'create_shop_order' => $this->createShopOrder($teamId, $user, $input),
                'send_product_image' => $this->sendProductImage($teamId, $input),
                'add_to_whatsapp_cart' => $this->addToWhatsAppCart($teamId, $input),
                'view_whatsapp_cart' => $this->viewWhatsAppCart($teamId),
                'get_store_info' => $this->getStoreInfo($teamId),
                'confirm_whatsapp_order' => $this->confirmWhatsAppOrder($teamId, $input),
                'list_my_hosting' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->listForContact($teamId, $this->contextContactId),
                'hosting_disk' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->diskSpace($teamId, $this->contextContactId, isset($input['domain']) ? (string) $input['domain'] : null),
                'reset_cpanel_password' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->resetCpanelAccess($teamId, $this->contextContactId, $user, isset($input['domain']) ? (string) $input['domain'] : null),
                'manage_hosting_mailbox' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->manageMailbox($teamId, $this->contextContactId, $user, (string) ($input['action'] ?? ''), isset($input['domain']) ? (string) $input['domain'] : null, isset($input['account']) ? (string) $input['account'] : null),
                'manage_hosting_ftp' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->manageFtp($teamId, $this->contextContactId, $user, (string) ($input['action'] ?? ''), isset($input['domain']) ? (string) $input['domain'] : null, isset($input['account']) ? (string) $input['account'] : null),
                'hosting_dns' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->dnsInfo($teamId, $this->contextContactId, isset($input['domain']) ? (string) $input['domain'] : null),
                'hosting_product_info' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->productLinks(isset($input['product']) ? (string) $input['product'] : null),
                'hosting_google_mail' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->googleMailSetup($teamId, $this->contextContactId, isset($input['domain']) ? (string) $input['domain'] : null),
                'hosting_unpaid_invoices' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->unpaidInvoices($teamId, $this->contextContactId, isset($input['limit']) ? (int) $input['limit'] : 5),
                'request_hosting_upgrade' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->requestUpgrade($teamId, $this->contextContactId, $user, isset($input['domain']) ? (string) $input['domain'] : null, isset($input['plan']) ? (string) $input['plan'] : (isset($input['note']) ? (string) $input['note'] : null)),
                'list_client_hosting' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->listClientHosting(
                    $teamId,
                    isset($input['client_query']) ? (string) $input['client_query'] : null,
                    isset($input['domain']) ? (string) $input['domain'] : null,
                    isset($input['enterprise_id']) ? (int) $input['enterprise_id'] : null,
                    isset($input['contact_id']) ? (int) $input['contact_id'] : $this->contextContactId,
                ),
                'list_hosting_plans' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->listHostingPlansForDomain($teamId, (string) ($input['domain'] ?? '')),
                'switch_client_hosting_plan' => app(\App\Services\Hosting\HostingCustomerAssistantService::class)->switchClientHostingPlan(
                    $teamId,
                    (string) ($input['domain'] ?? ''),
                    isset($input['plan']) ? (string) $input['plan'] : null,
                    (bool) ($input['preview'] ?? false),
                ),
                'list_tickets' => $this->listTickets($teamId, $user, $input),
                'search_tickets' => $this->searchTickets($teamId, $user, $input),
                'get_ticket' => $this->getTicket($teamId, $user, $input),
                'update_ticket_status' => $this->updateTicketStatus($teamId, $user, $input),
                'assign_ticket' => $this->assignTicket($teamId, $user, $input),
                'search_team_knowledge' => $this->searchTeamKnowledge($teamId, $user, $input),
                'list_cms_content' => $this->listCmsContent($teamId, $user, $input),
                'get_cms_content' => $this->getCmsContent($teamId, $user, $input),
                'create_cms_content' => $this->createCmsContent($teamId, $user, $input),
                'update_cms_content' => $this->updateCmsContent($teamId, $input),
                'set_cms_content_status' => $this->setCmsContentStatus($teamId, $input),
                default => "Unknown tool: {$name}.",
            };

            if (is_string($result) && $result !== '')
            {
                $this->toolOutputsInRequest[] = $result;
            }

            $this->recordToolInvocation(
                $name,
                $teamId,
                $user->id,
                success: ! (is_string($result) && str_starts_with($result, 'Unknown tool:')),
                errorSnippet: is_string($result) && str_starts_with($result, 'Unknown tool:')
                    ? Str::limit($result, 500, '')
                    : null,
                durationMs: (int) round((microtime(true) - $startedAt) * 1000),
            );

            return $result;
        } catch (\Throwable $e)
        {
            $this->recordToolInvocation(
                $name,
                $teamId,
                $user->id,
                success: false,
                errorSnippet: Str::limit($e->getMessage(), 500, ''),
                durationMs: (int) round((microtime(true) - $startedAt) * 1000),
            );
            report($e);

            return $this->formatToolFailureForModel($name, $e);
        }
    }

    private function recordToolInvocation(
        string $toolName,
        int $teamId,
        ?int $userId,
        bool $success,
        ?string $errorSnippet,
        int $durationMs,
    ): void {
        try
        {
            \App\Models\AssistantToolInvocation::query()->create([
                'team_id' => $teamId,
                'user_id' => $userId,
                'tool_name' => $toolName,
                'success' => $success,
                'error_snippet' => $errorSnippet,
                'duration_ms' => max(0, $durationMs),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e)
        {
            report($e);
        }
    }

    private function formatToolFailureForModel(string $toolName, \Throwable $e): string
    {
        return 'Tool "'.$toolName.'" failed internally. Do NOT tell the user there is a database outage, '
            .'"problema técnico", or that contact search is broken. '
            .'For contact names: try create_contact with the name the user gave. '
            .'For meetings: use create_calendar_event with guest_name if guest_contact_ids are unavailable. '
            .'You may ask for missing date/time only. (Logged for support.)';
    }

    private function listContactCategories(int $teamId): string
    {
        $module = Module::where('key', 'contacts')->first();
        if (! $module)
        {
            return 'Contact module not found.';
        }

        $categories = Category::withoutGlobalScopes()
            ->where('module_id', $module->id)
            ->where('team_id', $teamId)
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($categories->isEmpty())
        {
            return 'No contact categories defined yet. You can create one when creating a contact with category_name.';
        }

        $lines = $categories->map(fn ($c) => "  - {$c->name} (id: {$c->id})")->implode("\n");

        return "Contact categories:\n".$lines;
    }

    private function listContactStatuses(): string
    {
        $rows = ContactStatus::query()->orderBy('id')->get(['id', 'name']);

        if ($rows->isEmpty())
        {
            return 'No CRM contact statuses are configured yet.';
        }

        $lines = $rows->map(fn ($s) => "  - {$s->name} (id: {$s->id})")->implode("\n");

        return "CRM contact statuses (estado del contacto / lifecycle; use contact_status_name in create_message or update_message — exact name):\n".$lines;
    }

    private function searchClients(int $teamId, User $user, array $input): string
    {
        Log::info('AssistantToolsService search_clients start', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'query' => isset($input['query']) ? (string) $input['query'] : null,
            'limit' => isset($input['limit']) ? (int) $input['limit'] : null,
        ]);

        if (! Gate::forUser($user)->allows('viewAny', Enterprise::class))
        {
            return 'You do not have permission to list clients.';
        }

        $query = trim((string) ($input['query'] ?? ''));
        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;
        $hasDates = AssistantDateRange::hasBounds($createdFrom, $createdTo);

        if ($query === '' && ! $hasDates)
        {
            return 'Provide query (client name, email, phone, or Stripe cus_ code) and/or created_from/created_to.';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : 10;
        $limit = max(1, min(25, $limit));

        $clientsQuery = Enterprise::query()
            ->where('team_id', $teamId)
            ->select(['id', 'name', 'code', 'email', 'phone', 'created_at']);

        if ($query !== '')
        {
            SearchNormalizer::applyEnterpriseNavbarConditions($clientsQuery, $query);
        }

        AssistantDateRange::applyCreatedAt($clientsQuery, $createdFrom, $createdTo);

        $clients = $clientsQuery->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();

        if ($clients->isEmpty())
        {
            Log::info('AssistantToolsService search_clients no matches', [
                'team_id' => $teamId,
                'user_id' => $user->id,
                'query' => $query,
            ]);

            $scope = $query !== '' ? ' for "'.$query.'"' : '';
            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);

            return $this->truncate('No clients found'.$scope.$dateScope.'. Try another spelling or the Stripe code (cus_…).');
        }

        $rows = $clients->map(function (Enterprise $client)
        {
            return [
                'id' => (int) $client->id,
                'name' => (string) $client->name,
                'code' => (string) ($client->code ?: ''),
                'email' => (string) ($client->email ?: ''),
                'phone' => $client->phone ? (string) $client->phone : '',
                'created_at' => $client->created_at?->toDateString(),
                'url' => '/client/'.$client->id,
            ];
        })->values()->all();

        $count = $clients->count();
        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));
        $header = $count === 1
            ? 'Found 1 client'.($dateScope !== '' ? ' ('.$dateScope.')' : '').':'
            : "Found {$count} clients".($dateScope !== '' ? ' ('.$dateScope.')' : '').':';

        Log::info('AssistantToolsService search_clients success', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'query' => $query,
            'matches_count' => $count,
            'match_ids' => $clients->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ]);

        return $this->structuredToolResult($header, [
            'created_from' => AssistantDateRange::parse($createdFrom),
            'created_to' => AssistantDateRange::parse($createdTo),
            'clients' => $rows,
        ]);
    }

    private function searchContacts(int $teamId, User $user, array $input): string
    {
        Log::info('AssistantToolsService search_contacts start', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'query' => isset($input['query']) ? (string) $input['query'] : null,
            'limit' => isset($input['limit']) ? (int) $input['limit'] : null,
        ]);

        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $query = trim((string) ($input['query'] ?? ''));
        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;
        $hasDates = AssistantDateRange::hasBounds($createdFrom, $createdTo);

        if ($query === '' && ! $hasDates)
        {
            return 'Provide query (name, email, or phone) and/or created_from/created_to.';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : TeamContactMatcher::SEARCH_DEFAULT_LIMIT;
        $limit = max(1, min(25, $limit));

        try
        {
            if ($query !== '' && ! $hasDates)
            {
                $contacts = app(TeamContactMatcher::class)->search($teamId, $query, $limit);
            } else
            {
                $contactsQuery = Contact::withoutGlobalScopes()
                    ->where('team_id', $teamId)
                    ->select(['id', 'name', 'surname', 'email', 'phone', 'created_at']);

                if ($query !== '')
                {
                    SearchNormalizer::applyContactNavbarConditions($contactsQuery, $query);
                }

                AssistantDateRange::applyCreatedAt($contactsQuery, $createdFrom, $createdTo);
                $contacts = $contactsQuery->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();
            }
        } catch (\Throwable $e)
        {
            report($e);

            return 'Contact search failed'.($query !== '' ? ' for "'.$query.'"' : '').'. Do not mention database errors to the user. '
                .'Call create_contact with that name if they asked to add someone, or use guest_name on create_calendar_event.';
        }

        if ($contacts->isEmpty())
        {
            Log::info('AssistantToolsService search_contacts no matches', [
                'team_id' => $teamId,
                'user_id' => $user->id,
                'query' => $query,
            ]);

            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);
            if ($query !== '')
            {
                return $this->truncate(
                    'No contacts found for "'.$query.'"'.$dateScope.'. Call create_contact with name "'.$query.'" now (email/phone optional) if the user asked to add this person — do not tell the user search is broken.',
                );
            }

            return $this->truncate('No contacts found'.$dateScope.'.');
        }

        $rows = $contacts->map(function (Contact $contact)
        {
            return [
                'id' => (int) $contact->id,
                'name' => trim($contact->name.' '.($contact->surname ?? '')),
                'email' => (string) ($contact->email ?: ''),
                'phone' => $contact->phone ? (string) $contact->phone : '',
                'created_at' => $contact->created_at?->toDateString(),
            ];
        })->values()->all();

        $count = $contacts->count();
        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));
        $header = $count === 1
            ? 'Found 1 contact'.($dateScope !== '' ? ' ('.$dateScope.')' : '').' (use this id in guest_contact_ids or create_contact):'
            : "Found {$count} contacts".($dateScope !== '' ? ' ('.$dateScope.')' : '').' (pick the correct id for guest_contact_ids):';

        Log::info('AssistantToolsService search_contacts success', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'query' => $query,
            'matches_count' => $count,
            'match_ids' => $contacts->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ]);

        return $this->structuredToolResult($header, [
            'created_from' => AssistantDateRange::parse($createdFrom),
            'created_to' => AssistantDateRange::parse($createdTo),
            'contacts' => $rows,
        ]);
    }

    private function getContactDetail(int $teamId, User $user, array $input): string
    {
        Log::info('AssistantToolsService get_contact_detail start', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'contact_id' => isset($input['contact_id']) ? (int) $input['contact_id'] : null,
            'query' => isset($input['query']) ? (string) $input['query'] : null,
        ]);

        $contact = null;
        $contactId = (int) ($input['contact_id'] ?? 0);

        if ($contactId > 0)
        {
            $contact = Contact::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->with(['status', 'categories:id,name', 'currentSentiment.sentiment', 'currentSentiment.intent'])
                ->find($contactId);
        } else
        {
            $query = trim((string) ($input['query'] ?? ''));
            if ($query === '')
            {
                return 'Provide contact_id or query to get contact detail.';
            }

            $matches = app(TeamContactMatcher::class)->search($teamId, $query, 2);
            if ($matches->isEmpty())
            {
                Log::info('AssistantToolsService get_contact_detail no matches by query', [
                    'team_id' => $teamId,
                    'user_id' => $user->id,
                    'query' => $query,
                ]);

                return 'No contacts found for "'.$query.'".';
            }

            if ($matches->count() > 1)
            {
                $options = $matches->map(function (Contact $match)
                {
                    $fullName = trim($match->name.' '.($match->surname ?? ''));

                    return '  - id '.$match->id.': '.$fullName;
                })->implode("\n");

                return $this->truncate("Multiple contacts found for \"{$query}\". Use contact_id:\n".$options);
            }

            $contact = Contact::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->with(['status', 'categories:id,name', 'currentSentiment.sentiment', 'currentSentiment.intent'])
                ->find((int) $matches->first()->id);
        }

        if (! $contact)
        {
            return $contactId > 0
                ? "Contact with id {$contactId} not found."
                : 'Contact not found.';
        }

        if (! Gate::forUser($user)->allows('view', $contact))
        {
            return 'You do not have permission to view this contact.';
        }

        $fullName = trim($contact->name.' '.($contact->surname ?? ''));
        $categories = $contact->categories
            ->pluck('name')
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->values()
            ->all();
        $notes = is_object($contact->data ?? null) ? (string) ($contact->data->notes ?? '') : '';
        $mood = $contact->currentSentiment?->sentiment;
        $intent = $contact->currentSentiment?->intent;
        $sentimentLabel = $mood !== null
            ? trim(($mood->emoji ?? '').' '.(string) $mood->name)
            : 'N/A';
        $intentLabel = $intent instanceof ContactIntent
            ? trim($intent->emoji.' '.$intent->displayName().' ('.$intent->key.')')
            : 'N/A';
        $details = [
            "Contact detail: {$fullName} (id: {$contact->id})",
            'Email: '.($contact->email ?: 'N/A'),
            'Phone: '.($contact->phone ? (string) $contact->phone : 'N/A'),
            'Status: '.($contact->status->name ?? 'N/A'),
            'Sentiment: '.$sentimentLabel,
            'Intent: '.$intentLabel,
            'Categories: '.($categories !== [] ? implode(', ', $categories) : 'N/A'),
            'Notes: '.($notes !== '' ? $notes : 'N/A'),
            'Profile URL: '.route('contact.show', $contact->id),
        ];

        Log::info('AssistantToolsService get_contact_detail success', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'contact_id' => (int) $contact->id,
        ]);

        return $this->truncate(implode("\n", $details));
    }

    private function getSentimentSummary(int $teamId, User $user): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team instanceof Team)
        {
            return 'Team not found.';
        }

        $chart = app(ContactDailySentimentService::class)->chartDataForTeam($team);
        $rows = [];
        $lines = ['Distribución de sentimiento (estado emocional) del equipo:'];

        foreach ($chart as $index => $row)
        {
            $id = $index + 1;
            $label = (string) ($row['label'] ?? '');
            $count = (int) ($row['count'] ?? 0);
            $emoji = match ($id)
            {
                1 => '😡',
                2 => '🙁',
                3 => '😐',
                4 => '🙂',
                5 => '🥳',
                default => '🤔',
            };
            $lines[] = '- '.$emoji.' '.$label.': '.$count;
            $rows[] = [
                'id' => $id,
                'label' => $label,
                'emoji' => $emoji,
                'count' => $count,
            ];
        }

        $total = array_sum(array_column($rows, 'count'));
        $lines[] = '';
        $lines[] = 'Contactos con sentimiento registrado: '.$total.'. Para ver quiénes, usá list_contacts_by_sentiment.';

        return $this->structuredToolResult(implode("\n", $lines), [
            'sentiment' => $rows,
            'total_with_sentiment' => $total,
        ]);
    }

    private function listContactsBySentiment(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $sentimentId = $this->resolveSentimentId((string) ($input['sentiment'] ?? ''));
        if ($sentimentId === null)
        {
            return 'sentiment is required: use 1-5 or a label (Muy Negativo, Negativo, Neutral, Positivo, Muy Positivo).';
        }

        $mood = ContactSentiment::query()->find($sentimentId);
        $moodLabel = $mood !== null
            ? trim(($mood->emoji ?? '').' '.(string) $mood->name)
            : (string) $sentimentId;

        $limit = isset($input['limit']) ? (int) $input['limit'] : 15;
        $limit = max(1, min(40, $limit));

        $query = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereHas('currentSentiment', function ($q) use ($sentimentId): void
            {
                $q->where('sentiment_id', $sentimentId);
            })
            ->with(['status:id,name', 'currentSentiment.sentiment'])
            ->orderBy('name')
            ->orderBy('id');

        $total = (int) (clone $query)->count();
        $contacts = $query->limit($limit)->get(['id', 'name', 'surname', 'email', 'phone', 'status_id']);

        if ($contacts->isEmpty())
        {
            return $this->truncate('No contacts currently marked as '.$moodLabel.'.');
        }

        $rows = $contacts->map(function (Contact $contact): array
        {
            $fullName = trim($contact->name.' '.($contact->surname ?? ''));

            return [
                'id' => (int) $contact->id,
                'name' => $fullName,
                'email' => (string) ($contact->email ?: ''),
                'phone' => $contact->phone ? (string) $contact->phone : '',
                'status' => (string) ($contact->status?->name ?? ''),
                'url' => '/contact/'.$contact->id,
            ];
        })->values()->all();

        return $this->structuredToolResult(
            'Found '.$total.' contact(s) with sentiment '.$moodLabel.' (showing '.count($rows).'):',
            [
                'sentiment_id' => $sentimentId,
                'sentiment' => $moodLabel,
                'total_matching' => $total,
                'contacts' => $rows,
            ],
        );
    }

    private function resolveSentimentId(string $raw): ?int
    {
        $value = Str::lower(trim($raw));
        $value = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        if ($value === '')
        {
            return null;
        }

        if (ctype_digit($value))
        {
            $id = (int) $value;

            return ($id >= 1 && $id <= 5) ? $id : null;
        }

        $value = preg_replace('/^[^\p{L}\p{N}]+/u', '', $value) ?? $value;

        return match ($value)
        {
            'muy negativo', 'muy_negativo', 'very negative' => 1,
            'negativo', 'negative' => 2,
            'neutral', 'neutro' => 3,
            'positivo', 'positive' => 4,
            'muy positivo', 'muy_positivo', 'very positive' => 5,
            default => null,
        };
    }

    private function getIntentSummary(int $teamId, User $user): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $latest = ContactSentimentHistory::query()
            ->selectRaw('contact_id, MAX(id) as id')
            ->whereIn('contact_id', Contact::withoutGlobalScopes()->where('team_id', $teamId)->select('id'))
            ->groupBy('contact_id');

        $counts = ContactSentimentHistory::query()
            ->joinSub($latest, 'latest', function ($join): void
            {
                $join->on('latest.id', '=', 'contact_sentiment_histories.id');
            })
            ->whereNotNull('contact_sentiment_histories.intent_id')
            ->selectRaw('contact_sentiment_histories.intent_id as intent_id, COUNT(*) as aggregate')
            ->groupBy('contact_sentiment_histories.intent_id')
            ->pluck('aggregate', 'intent_id');

        $rows = ContactIntent::query()
            ->orderBy('id')
            ->get()
            ->map(function (ContactIntent $intent) use ($counts): array
            {
                return [
                    'id' => (int) $intent->id,
                    'key' => (string) $intent->key,
                    'label' => $intent->displayName(),
                    'emoji' => $intent->emoji,
                    'count' => (int) ($counts[(int) $intent->id] ?? $counts[(string) $intent->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        $lines = ['Distribución de intención del cliente (equipo):'];
        foreach ($rows as $row)
        {
            $lines[] = '- '.$row['emoji'].' '.$row['label'].' ('.$row['key'].'): '.$row['count'];
        }

        $total = array_sum(array_column($rows, 'count'));
        $lines[] = '';
        $lines[] = 'Contactos con intención registrada: '.$total.'. Para ver quiénes, usá list_contacts_by_intent.';

        return $this->structuredToolResult(implode("\n", $lines), [
            'intents' => $rows,
            'total_with_intent' => $total,
        ]);
    }

    private function listPipelineContacts(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $raw = trim((string) ($input['statuses'] ?? ''));
        $names = $raw === ''
            ? ['Lead', 'En seguimiento']
            : array_values(array_filter(array_map(
                fn (string $name): string => trim($name),
                preg_split('/,|\s+y\s+/i', $raw) ?: [],
            )));
        if ($names === [])
        {
            $names = ['Lead', 'En seguimiento'];
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : 40;
        $limit = max(1, min(80, $limit));
        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;

        $contactsQuery = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereHas('status', function ($query) use ($names): void
            {
                $query->where(function ($inner) use ($names): void
                {
                    foreach ($names as $name)
                    {
                        $inner->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
                    }
                });
            })
            ->with(['status', 'currentSentiment.sentiment', 'currentSentiment.intent'])
            ->orderBy('name');

        AssistantDateRange::applyCreatedAt($contactsQuery, $createdFrom, $createdTo);

        $contacts = $contactsQuery->limit($limit)->get();

        if ($contacts->isEmpty())
        {
            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);

            return 'No hay contactos en '.implode(' ni ', $names).$dateScope.'.';
        }

        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));
        $lines = ['Contactos en '.implode(' y ', $names).($dateScope !== '' ? ' ('.$dateScope.')' : '').', con estado emocional e intención:'];
        foreach ($contacts as $contact)
        {
            $fullName = trim($contact->name.' '.($contact->surname ?? ''));
            $mood = $contact->currentSentiment?->sentiment;
            $intent = $contact->currentSentiment?->intent;
            $sentiment = $mood !== null
                ? trim(($mood->emoji ?? '').' '.(string) $mood->name)
                : 'sin estado emocional';
            $intention = $intent instanceof ContactIntent
                ? trim($intent->emoji.' '.$intent->displayName())
                : 'sin intención';
            $lines[] = '- '.$fullName.' · '.($contact->status->name ?? 'sin estado').' · '.$sentiment.' · '.$intention;
        }

        return $this->truncate(implode("\n", $lines));
    }

    private function groupContactsByPhoneCountry(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $statusName = trim((string) ($input['contact_status_name'] ?? ''));
        $limit = isset($input['limit']) ? (int) $input['limit'] : 500;
        $limit = max(1, min(2000, $limit));
        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;

        $query = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->with(['status:id,name'])
            ->orderBy('id');

        if ($statusName !== '')
        {
            $status = ContactStatus::query()->where('name', $statusName)->first()
                ?? ContactStatus::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($statusName)])->first();
            if (! $status)
            {
                return "CRM contact status \"{$statusName}\" not found. Use list_contact_statuses for exact names.";
            }
            $query->where('status_id', $status->id);
        }

        AssistantDateRange::applyCreatedAt($query, $createdFrom, $createdTo);

        $totalMatching = (int) (clone $query)->count();
        $contacts = $query->limit($limit)->get(['id', 'name', 'surname', 'phone', 'status_id']);

        if ($contacts->isEmpty())
        {
            $scope = $statusName !== '' ? $statusName : 'contactos';
            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);

            return 'No hay '.$scope.$dateScope.' para agrupar por prefijo telefónico.';
        }

        $buckets = [];
        $unknown = 0;
        foreach ($contacts as $contact)
        {
            $resolved = PhoneCallingCode::resolve($contact->phone ? (string) $contact->phone : null);
            if ($resolved === null)
            {
                $unknown++;

                continue;
            }

            $key = $resolved['code'];
            if (! isset($buckets[$key]))
            {
                $buckets[$key] = [
                    'code' => $resolved['code'],
                    'label' => $resolved['label'],
                    'count' => 0,
                ];
            }
            $buckets[$key]['count']++;
        }

        uasort($buckets, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $scanned = $contacts->count();
        $scopeLabel = $statusName !== '' ? $statusName : 'contactos';
        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));
        $lines = [
            'Distribución por prefijo telefónico de '.$scopeLabel
            .($dateScope !== '' ? ' ('.$dateScope.')' : '')
            .': escaneados '.$scanned.($totalMatching > $scanned ? ' de '.$totalMatching : '').'.',
        ];

        foreach ($buckets as $bucket)
        {
            $pct = $scanned > 0 ? round(($bucket['count'] / $scanned) * 100, 1) : 0;
            $lines[] = '- +'.$bucket['code'].' '.$bucket['label'].': '.$bucket['count'].' ('.$pct.'%)';
        }

        if ($unknown > 0)
        {
            $pct = $scanned > 0 ? round(($unknown / $scanned) * 100, 1) : 0;
            $lines[] = '- unknown (sin teléfono o prefijo no reconocido): '.$unknown.' ('.$pct.'%)';
        }

        $lines[] = 'Nota: heurística E.164 (prefijos conocidos). Números nacionales sin código de país cuentan como unknown.';

        return $this->truncate(implode("\n", $lines));
    }

    private function listContactsByIntent(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $intent = $this->resolveIntent((string) ($input['intent'] ?? ''));
        if (! $intent instanceof ContactIntent)
        {
            return 'intent is required: use key (buy, update, work, cancel, other, unclear), id, or label (Comprar, Actualizar, Resolver, Cancelar, Otro, Poco clara).';
        }

        $intentLabel = trim($intent->emoji.' '.$intent->displayName());
        $limit = isset($input['limit']) ? (int) $input['limit'] : 15;
        $limit = max(1, min(40, $limit));

        $query = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereHas('currentSentiment', function ($q) use ($intent): void
            {
                $q->where('intent_id', $intent->id);
            })
            ->with(['status:id,name', 'currentSentiment.intent'])
            ->orderBy('name')
            ->orderBy('id');

        $total = (int) (clone $query)->count();
        $contacts = $query->limit($limit)->get(['id', 'name', 'surname', 'email', 'phone', 'status_id']);

        if ($contacts->isEmpty())
        {
            return $this->truncate('No contacts currently marked with intent '.$intentLabel.'.');
        }

        $rows = $contacts->map(function (Contact $contact): array
        {
            $fullName = trim($contact->name.' '.($contact->surname ?? ''));

            return [
                'id' => (int) $contact->id,
                'name' => $fullName,
                'email' => (string) ($contact->email ?: ''),
                'phone' => $contact->phone ? (string) $contact->phone : '',
                'status' => (string) ($contact->status?->name ?? ''),
                'url' => '/contact/'.$contact->id,
            ];
        })->values()->all();

        return $this->structuredToolResult(
            'Found '.$total.' contact(s) with intent '.$intentLabel.' (showing '.count($rows).'):',
            [
                'intent_id' => (int) $intent->id,
                'intent_key' => (string) $intent->key,
                'intent' => $intentLabel,
                'total_matching' => $total,
                'contacts' => $rows,
            ],
        );
    }

    private function resolveIntent(string $raw): ?ContactIntent
    {
        $value = Str::lower(trim($raw));
        $value = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = preg_replace('/^[^\p{L}\p{N}]+/u', '', $value) ?? $value;

        if ($value === '')
        {
            return null;
        }

        if (ctype_digit($value))
        {
            return ContactIntent::query()->find((int) $value);
        }

        $key = match ($value)
        {
            'buy', 'comprar', 'compra', 'purchase' => 'buy',
            'update', 'actualizar', 'actualizacion', 'upgrade' => 'update',
            'work', 'resolver', 'soporte', 'support', 'arreglar' => 'work',
            'cancel', 'cancelar', 'baja', 'churn' => 'cancel',
            'other', 'otro', 'otra' => 'other',
            'unclear', 'poco clara', 'poco claro', 'indefinida', 'indefinido' => 'unclear',
            default => $value,
        };

        return ContactIntent::query()->where('key', $key)->first();
    }

    private function summarizeClientConversation(int $teamId, User $user, array $input): string
    {
        $contacts = $this->contactsForConversationSummary($teamId, $user, $input);
        if (is_string($contacts))
        {
            return $contacts;
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team instanceof Team)
        {
            return 'Team not found.';
        }

        $blocks = [];
        foreach ($contacts as $contact)
        {
            $name = trim($contact->name.' '.($contact->surname ?? ''));
            try
            {
                $result = app(InboxConversationSummaryService::class)->summarize($team, $contact);
            } catch (\InvalidArgumentException $exception)
            {
                $blocks[] = $name.': '.($exception->getMessage() !== '' ? $exception->getMessage() : 'No hay mensajes para resumir.');

                continue;
            }

            $lines = [
                'Resumen de la charla con '.$name.' (contact id '.$contact->id.'):',
                (string) ($result['summary'] ?? ''),
            ];
            $intentName = trim((string) ($result['intent']['name'] ?? ''));
            if ($intentName !== '')
            {
                $lines[] = 'Intención: '.$intentName;
            }
            $next = trim((string) ($result['suggestion']['body'] ?? ''));
            if ($next !== '')
            {
                $channel = trim((string) ($result['suggestion']['channel'] ?? ''));
                $lines[] = 'Próximo paso'.($channel !== '' ? ' ('.$channel.')' : '').': '.$next;
            }
            $blocks[] = implode("\n", $lines);
        }

        if (count($contacts) === 1)
        {
            $this->registerRecentContactId((int) $contacts[0]->id);
        }

        return $this->truncate(implode("\n\n", $blocks));
    }

    /**
     * @return list<Contact>|string
     */
    private function contactsForConversationSummary(int $teamId, User $user, array $input): array|string
    {
        $query = trim((string) ($input['query'] ?? ''));
        $contactId = (int) ($input['contact_id'] ?? 0);
        if ($contactId <= 0 && $query === '' && $this->contextContactId !== null && $this->contextContactId > 0)
        {
            $input['contact_id'] = $this->contextContactId;
        }

        if ((int) ($input['contact_id'] ?? 0) <= 0 && $query === '')
        {
            return 'Decí de qué cliente o contacto querés el resumen.';
        }

        $resolved = $this->resolveContactForTools($teamId, $user, $input);
        if ($resolved instanceof Contact)
        {
            return [$resolved];
        }

        if ($query === '' || ! str_starts_with($resolved, 'No contacts found'))
        {
            return $resolved;
        }

        if (! Gate::forUser($user)->allows('viewAny', Enterprise::class))
        {
            return $resolved;
        }

        $clientsQuery = Enterprise::query()->where('team_id', $teamId);
        SearchNormalizer::applyEnterpriseNavbarConditions($clientsQuery, $query);
        $clients = $clientsQuery->limit(2)->get();
        if ($clients->count() !== 1)
        {
            return $resolved;
        }

        $enterprise = $clients->first();
        if (! $enterprise instanceof Enterprise)
        {
            return $resolved;
        }

        $linked = $enterprise->contacts()
            ->where('contacts.team_id', $teamId)
            ->limit(3)
            ->get()
            ->all();

        if ($linked === [])
        {
            $linked = Contact::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('current_enterprise_id', $enterprise->id)
                ->limit(3)
                ->get()
                ->all();
        }

        $allowed = [];
        foreach ($linked as $contact)
        {
            if ($contact instanceof Contact && Gate::forUser($user)->allows('view', $contact))
            {
                $allowed[] = $contact;
            }
        }

        if ($allowed === [])
        {
            return 'El cliente '.$enterprise->name.' no tiene contactos para resumir.';
        }

        return $allowed;
    }

    private function getContactLastTouch(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $contact = $this->resolveContactForTools($teamId, $user, $input);
        if (is_string($contact))
        {
            return $contact;
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team instanceof Team)
        {
            return 'Team not found.';
        }

        $touch = app(ContactLastTouchService::class)->forContact($team, $contact);
        $inbound = $touch['last_inbound'];
        $outbound = $touch['last_outbound'];

        $lines = [
            'Último contacto con '.$touch['name'].' (id '.$touch['contact_id'].'):',
            '- Ellos → nosotros (inbound): '.($inbound
                ? $inbound['at'].' · '.$inbound['channel'].($inbound['summary'] !== '' ? ' · '.$inbound['summary'] : '').' (hace '.$touch['days_since_inbound'].' días)'
                : 'sin registro'),
            '- Nosotros → ellos (outbound): '.($outbound
                ? $outbound['at'].' · '.$outbound['channel'].($outbound['summary'] !== '' ? ' · '.$outbound['summary'] : '').' (hace '.$touch['days_since_outbound'].' días)'
                : 'sin registro'),
        ];

        return $this->structuredToolResult(implode("\n", $lines), $touch);
    }

    private function listContactsByLastTouch(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Contact::class))
        {
            return 'You do not have permission to list contacts.';
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team instanceof Team)
        {
            return 'Team not found.';
        }

        $direction = strtolower(trim((string) ($input['direction'] ?? 'outbound')));
        if (! in_array($direction, ['inbound', 'outbound'], true))
        {
            return 'direction must be inbound or outbound.';
        }

        $days = isset($input['days']) ? (int) $input['days'] : 0;
        if ($days < 1)
        {
            return 'days is required (1-365).';
        }

        $mode = strtolower(trim((string) ($input['mode'] ?? 'stale')));
        if (! in_array($mode, ['stale', 'recent'], true))
        {
            $mode = 'stale';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : 20;
        $rows = app(ContactLastTouchService::class)->listByTouch($team, $direction, $days, $mode, $limit);

        $directionLabel = $direction === 'inbound' ? 'ellos → nosotros' : 'nosotros → ellos';
        $modeLabel = $mode === 'recent'
            ? 'con actividad en los últimos '.$days.' días'
            : 'sin actividad en los últimos '.$days.' días';

        if ($rows === [])
        {
            return $this->truncate('No contacts '.$modeLabel.' ('.$directionLabel.').');
        }

        return $this->structuredToolResult(
            'Found '.count($rows).' contact(s) '.$modeLabel.' ('.$directionLabel.'):',
            [
                'direction' => $direction,
                'mode' => $mode,
                'days' => $days,
                'contacts' => $rows,
            ],
        );
    }

    private function resolveContactForTools(int $teamId, User $user, array $input): Contact|string
    {
        $contactId = (int) ($input['contact_id'] ?? 0);
        if ($contactId > 0)
        {
            $contact = Contact::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->find($contactId);
            if (! $contact instanceof Contact)
            {
                return "Contact with id {$contactId} not found.";
            }
            if (! Gate::forUser($user)->allows('view', $contact))
            {
                return 'You do not have permission to view this contact.';
            }

            return $contact;
        }

        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '')
        {
            return 'Provide contact_id or query (name, email, or phone).';
        }

        $matches = app(TeamContactMatcher::class)->search($teamId, $query, 2);
        if ($matches->isEmpty())
        {
            return 'No contacts found for "'.$query.'".';
        }
        if ($matches->count() > 1)
        {
            $options = $matches->map(function (Contact $match)
            {
                $fullName = trim($match->name.' '.($match->surname ?? ''));

                return '  - id '.$match->id.': '.$fullName;
            })->implode("\n");

            return $this->truncate("Multiple contacts found for \"{$query}\". Use contact_id:\n".$options);
        }

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find((int) $matches->first()->id);
        if (! $contact instanceof Contact)
        {
            return 'Contact not found.';
        }
        if (! Gate::forUser($user)->allows('view', $contact))
        {
            return 'You do not have permission to view this contact.';
        }

        return $contact;
    }

    private function createContact(int $teamId, User $user, array $input): string
    {
        Log::info('AssistantToolsService create_contact start', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'input_name' => isset($input['name']) ? (string) $input['name'] : null,
            'input_email' => isset($input['email']) ? (string) $input['email'] : null,
            'input_phone' => isset($input['phone']) ? (string) $input['phone'] : null,
            'input_category_name' => isset($input['category_name']) ? (string) $input['category_name'] : null,
        ]);

        if (! Gate::forUser($user)->allows('create', Contact::class))
        {
            return 'You do not have permission to create contacts for this team. Tell the user their role cannot add CRM contacts; do not say search failed.';
        }

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '')
        {
            return 'Name is required to create a contact.';
        }

        $email = isset($input['email']) ? trim((string) $input['email']) : null;
        $email = $email !== '' ? $email : null;
        $phoneRaw = isset($input['phone']) ? trim((string) $input['phone']) : null;
        $phone = null;
        if ($phoneRaw !== null && $phoneRaw !== '')
        {
            if (str_starts_with($phoneRaw, '+'))
            {
                $phone = preg_replace('/[^0-9]/', '', $phoneRaw);
            } else
            {
                $phone = \App\Helpers\PhoneHelper::clean($phoneRaw);
            }
            if ($phone === null || $phone === '')
            {
                $phone = null;
            }
        }
        $categoryName = isset($input['category_name']) ? trim((string) $input['category_name']) : null;

        $matcher = app(TeamContactMatcher::class);
        $existing = $matcher->findExisting($teamId, $email, $phone, $name);

        if ($existing)
        {
            if (! Gate::forUser($user)->allows('update', $existing))
            {
                return "A contact matching this data already exists (id: {$existing->id}) but you cannot update it.";
            }

            $this->applyContactOptionalFields($existing, $input);
            $categoryId = $this->attachContactToCategoryName($existing, $teamId, $categoryName);

            $this->registerRecentContactId((int) $existing->id);

            $out = "Contact already exists: {$existing->name} (id: {$existing->id}). No duplicate was created.";
            if ($categoryId && $categoryName)
            {
                $out .= " Assigned to category: {$categoryName}.";
            }
            $out .= ' Use id '.$existing->id.' in guest_contact_ids when scheduling a calendar event with this person.';

            Log::info('AssistantToolsService create_contact reused existing contact', [
                'team_id' => $teamId,
                'user_id' => $user->id,
                'contact_id' => (int) $existing->id,
                'category_assigned' => $categoryId !== null,
            ]);

            return $this->truncate($out);
        }

        [$firstName, $surname] = $matcher->splitFullName($name);

        $payload = [
            'team_id' => $teamId,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'name' => $firstName,
            'surname' => $surname,
            'email' => $email,
            'phone' => $phone,
            'status_id' => 1,
        ];

        $optional = $this->buildContactOptionalAttributes($input);
        $contact = Contact::withoutGlobalScopes()->create(array_merge($payload, $optional));

        $categoryId = $this->attachContactToCategoryName($contact, $teamId, $categoryName);

        $this->registerRecentContactId((int) $contact->id);

        $out = "Contact created: {$contact->name} (id: {$contact->id}).";
        if ($categoryId && $categoryName)
        {
            $out .= " Assigned to category: {$categoryName}.";
        }
        $out .= ' Use id '.$contact->id.' in guest_contact_ids when scheduling a calendar event with this person.';

        Log::info('AssistantToolsService create_contact created new contact', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'contact_id' => (int) $contact->id,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'category_assigned' => $categoryId !== null,
        ]);

        return $this->truncate($out);
    }

    private function assignContactToCategory(int $teamId, User $user, array $input): string
    {
        $categoryName = trim((string) ($input['category_name'] ?? ''));
        $contactId = $this->resolveConversationContactId($teamId, $input);

        if ($categoryName === '')
        {
            return 'category_name is required.';
        }

        if ($contactId < 1)
        {
            return 'contact_id is required unless this WhatsApp thread already has a CRM contact.';
        }

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($contactId);

        if (! $contact)
        {
            return "Contact with id {$contactId} not found.";
        }

        if (! $this->assistantMayUpdateContact($user, $teamId, $contact))
        {
            return 'You do not have permission to update this contact.';
        }

        $categoryId = $this->resolveOrCreateContactCategory(
            $teamId,
            $categoryName,
            isset($input['color']) ? (string) $input['color'] : null,
        );
        if (! $categoryId)
        {
            return "Could not resolve or create category: {$categoryName}.";
        }

        $contact->categories()->syncWithoutDetaching([$categoryId]);
        $this->internalCategoryAssignments[] = $categoryName;

        return $this->truncate("Contact {$contact->name} (id: {$contact->id}) assigned to category: {$categoryName}. Do not mention the tag name to the customer.");
    }

    private function getContactCategories(int $teamId, User $user, array $input): string
    {
        $contactId = (int) ($input['contact_id'] ?? 0);
        if ($contactId < 1)
        {
            return 'contact_id is required. Do not confirm activity registration.';
        }

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($contactId);

        if (! $contact)
        {
            return "Contact with id {$contactId} not found. Do not confirm activity registration.";
        }

        if (! Gate::forUser($user)->allows('view', $contact))
        {
            return 'You do not have permission to view this contact.';
        }

        $categories = $contact->categories()->orderBy('name')->get(['id', 'name']);
        if ($categories->isEmpty())
        {
            return $this->truncate("Contact {$contact->name} (id: {$contact->id}) has no categories. You can add one with assign_contact_to_category.");
        }

        $lines = $categories->map(fn ($c) => "  - {$c->name} (id: {$c->id})")->implode("\n");

        return $this->truncate("Categories for {$contact->name} (id: {$contact->id}):\n".$lines);
    }

    private function updateContact(int $teamId, User $user, array $input): string
    {
        $contactId = (int) ($input['contact_id'] ?? 0);
        if ($contactId < 1)
        {
            return 'contact_id is required.';
        }

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($contactId);

        if (! $contact)
        {
            return "Contact with id {$contactId} not found.";
        }

        if (! Gate::forUser($user)->allows('update', $contact))
        {
            return 'You do not have permission to update this contact.';
        }

        $updates = [];
        if (array_key_exists('phone', $input) && (string) $input['phone'] !== '')
        {
            $phone = preg_replace('/[^0-9]/', '', (string) $input['phone']);
            $updates['phone'] = $phone !== '' ? (int) $phone : null;
        }
        if (array_key_exists('email', $input))
        {
            $email = trim((string) $input['email']);
            $updates['email'] = $email !== '' ? $email : null;
        }
        if (array_key_exists('name', $input) && trim((string) $input['name']) !== '')
        {
            $nameInput = trim((string) $input['name']);
            $surnameInput = trim((string) ($input['surname'] ?? ''));

            if ($surnameInput !== '')
            {
                $updates['name'] = $nameInput;
            } else
            {
                [$firstName, $surnameFromName] = app(TeamContactMatcher::class)->splitFullName($nameInput);
                $updates['name'] = $firstName;
                if ($surnameFromName !== '')
                {
                    $updates['surname'] = $surnameFromName;
                }
            }
        }

        if (array_key_exists('surname', $input) && trim((string) $input['surname']) !== '')
        {
            $updates['surname'] = trim((string) $input['surname']);
        }

        if (array_key_exists('birthday', $input))
        {
            $birthdayRaw = trim((string) $input['birthday']);
            if ($birthdayRaw !== '')
            {
                try
                {
                    $updates['birthday'] = Carbon::parse($birthdayRaw)->format('Y-m-d');
                } catch (\Throwable)
                {
                    return 'Invalid birthday date format. Use Y-m-d.';
                }
            }
        }

        if (array_key_exists('notes', $input))
        {
            $notes = trim((string) $input['notes']);
            if ($notes !== '')
            {
                $data = (array) ($contact->data ?? []);
                $data['notes'] = $notes;
                $updates['data'] = (object) $data;
            }
        }

        if (empty($updates))
        {
            return 'Provide at least one field to update: phone, email, name, surname, notes, or birthday.';
        }

        $contact->update($updates);
        $updated = array_keys($updates);
        if (array_key_exists('notes', $input) && trim((string) $input['notes']) !== '')
        {
            $updated[] = 'notes';
        }

        return $this->truncate("Contact {$contact->name} (id: {$contact->id}) updated: ".implode(', ', array_unique($updated)).'.');
    }

    private function contactForScheduledActivity(int $teamId, User $user, array $input): Contact|string
    {
        $query = trim((string) ($input['query'] ?? ''));
        $contactId = (int) ($input['contact_id'] ?? 0);

        if ($contactId < 1 && $this->queryMeansSameContact($query))
        {
            $contactId = $this->sameContactId($teamId);
            $query = '';
        }

        if ($contactId < 1 && $query === '' && count($this->recentContactIdsInRequest) === 1)
        {
            $contactId = (int) $this->recentContactIdsInRequest[0];
        }

        if ($contactId < 1 && $query === '')
        {
            return 'contact_id or query is required. Do not confirm activity registration.';
        }

        $lookup = $input;
        if ($contactId > 0)
        {
            $lookup['contact_id'] = $contactId;
            unset($lookup['query']);
        } else
        {
            $lookup['query'] = $query;
            unset($lookup['contact_id']);
        }

        $resolved = $this->resolveContactForTools($teamId, $user, $lookup);
        if ($resolved instanceof Contact)
        {
            $this->registerRecentContactId((int) $resolved->id);

            return $resolved;
        }

        return $resolved;
    }

    private function queryMeansSameContact(string $query): bool
    {
        $normalized = trim(Str::lower(Str::ascii($query)));

        return in_array($normalized, [
            'el mismo',
            'la misma',
            'mismo',
            'misma',
            'con el mismo',
            'con la misma',
            'ese',
            'esa',
            'ese cliente',
            'esa cliente',
            'el mismo cliente',
            'la misma persona',
        ], true);
    }

    private function sameContactId(int $teamId): int
    {
        if (count($this->recentContactIdsInRequest) === 1)
        {
            return (int) $this->recentContactIdsInRequest[0];
        }

        if ($this->contextContactId !== null && $this->contextContactId > 0)
        {
            return $this->contextContactId;
        }

        if ($this->contextUserId === null)
        {
            return 0;
        }

        return (int) (app(AgentConversationContextService::class)->latestSummarizedContactId($this->contextUserId, $teamId) ?? 0);
    }

    private function interactionTypeFromAlias(string $raw): ?ContactInteractionType
    {
        $key = trim(Str::lower(Str::ascii($raw)));
        $mapped = match ($key)
        {
            'llamada', 'llamar', 'call' => 'call',
            'correo', 'mail', 'email', 'e-mail' => 'email',
            'reunion', 'cita', 'meeting' => 'meeting',
            'nota', 'note' => 'note',
            'whatsapp', 'wasap' => 'whatsapp',
            'otro', 'other' => 'other',
            default => $key,
        };

        return ContactInteractionType::tryFrom($mapped);
    }

    private function createContactInteraction(int $teamId, User $user, array $input): string
    {
        Log::info('assistant.activity.create.start', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'input' => [
                'contact_id' => $input['contact_id'] ?? null,
                'type' => $input['type'] ?? $input['interaction_type'] ?? $input['tipo'] ?? null,
                'subject' => $input['subject'] ?? $input['asunto'] ?? null,
                'occurred_at' => $input['occurred_at'] ?? $input['fecha'] ?? $input['date'] ?? null,
            ],
        ]);

        $contact = $this->contactForScheduledActivity($teamId, $user, $input);
        if (is_string($contact))
        {
            Log::info('assistant.activity.create.validation.missing_contact', [
                'team_id' => $teamId,
                'user_id' => $user->id,
                'message' => $contact,
            ]);

            return $contact;
        }

        $contactId = (int) $contact->id;

        if (! Gate::forUser($user)->allows('logInteraction', $contact))
        {
            Log::info('assistant.activity.create.validation.permission_denied', [
                'team_id' => $teamId,
                'user_id' => $user->id,
                'contact_id' => $contactId,
            ]);

            return 'You do not have permission to log interactions for this contact. Do not confirm activity registration.';
        }

        $typeRaw = trim((string) ($input['type'] ?? $input['interaction_type'] ?? $input['tipo'] ?? ''));
        if ($typeRaw === '')
        {
            Log::info('assistant.activity.create.validation.missing_type', [
                'team_id' => $teamId,
                'user_id' => $user->id,
                'contact_id' => $contactId,
            ]);

            return 'type is required. Do not confirm activity registration.';
        }

        $type = $this->interactionTypeFromAlias($typeRaw);
        if ($type === null)
        {
            Log::info('assistant.activity.create.validation.invalid_type', [
                'team_id' => $teamId,
                'user_id' => $user->id,
                'contact_id' => $contactId,
                'type_raw' => $typeRaw,
            ]);

            return 'Invalid interaction type. Use: call, email, meeting, note, whatsapp, cart_abandoned, order_paid, other. Do not confirm activity registration.';
        }

        $occurredAtRaw = trim((string) ($input['occurred_at'] ?? $input['fecha'] ?? $input['date'] ?? ''));
        $occurredAt = $this->parseInteractionOccurredAt($occurredAtRaw);
        if ($occurredAt === null)
        {
            Log::info('assistant.activity.create.validation.invalid_occurred_at', [
                'team_id' => $teamId,
                'user_id' => $user->id,
                'contact_id' => $contactId,
                'occurred_at_raw' => $occurredAtRaw,
            ]);

            return 'Invalid occurred_at date. Use Y-m-d H:i:s, Y-m-d H:i, Y-m-d, d/m/Y H:i, d/m/Y, or ISO datetime. Do not confirm activity registration.';
        }

        $subject = isset($input['subject']) ? trim((string) $input['subject']) : trim((string) ($input['asunto'] ?? ''));
        $body = isset($input['body']) ? trim((string) $input['body']) : trim((string) ($input['details'] ?? $input['detalles'] ?? ''));

        $interaction = ContactInteraction::withoutGlobalScopes()->create([
            'contact_id' => $contact->id,
            'user_id' => $user->id,
            'type' => $type->value,
            'subject' => $subject !== '' ? $subject : null,
            'body' => $body !== '' ? $body : null,
            'occurred_at' => $occurredAt,
        ]);

        Log::info('assistant.activity.create.success', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'contact_id' => (int) $contact->id,
            'interaction_id' => (int) $interaction->id,
            'type' => $interaction->type->value,
            'subject' => $interaction->subject,
            'occurred_at' => $interaction->occurred_at?->format('Y-m-d H:i:s'),
        ]);

        $summary = "Interaction recorded for {$contact->name} (id: {$contact->id}): {$type->value}";
        if ($interaction->subject)
        {
            $summary .= " with subject \"{$interaction->subject}\"";
        }
        $summary .= ' at '.$interaction->occurred_at->format('Y-m-d H:i:s');
        $summary .= " (interaction id: {$interaction->id}). Actividad registrada.";

        return $this->truncate($summary);
    }

    private function parseInteractionOccurredAt(string $occurredAtRaw): ?Carbon
    {
        if ($occurredAtRaw === '')
        {
            return now();
        }

        $formats = [
            'Y-m-d H:i:s',
            'Y-m-d H:i',
            'Y-m-d',
            'd/m/Y H:i',
            'd/m/Y',
            'd-m-Y H:i',
            'd-m-Y',
        ];

        foreach ($formats as $format)
        {
            try
            {
                $parsed = Carbon::createFromFormat($format, $occurredAtRaw);
                if ($parsed !== false)
                {
                    if ($format === 'Y-m-d' || $format === 'd/m/Y' || $format === 'd-m-Y')
                    {
                        $now = now();

                        return $parsed->setTime($now->hour, $now->minute, $now->second);
                    }

                    return $parsed;
                }
            } catch (\Throwable)
            {
                continue;
            }
        }

        try
        {
            return Carbon::parse($occurredAtRaw);
        } catch (\Throwable)
        {
            return null;
        }
    }

    private function getFinancialProjection(int $teamId, array $input): string
    {
        $year = isset($input['year']) ? (int) $input['year'] : (int) now()->year;
        if ($year < 1990 || $year > 2100)
        {
            return 'Invalid year. Use a year between 1990 and 2100.';
        }

        $analytics = app(InvoiceAnalyticsService::class);
        $report = $analytics->buildYearReport($teamId, $year);

        return $this->truncate($analytics->formatYearReportForAssistant($report));
    }

    private function getFinancialCategoryBreakdown(int $teamId, array $input): string
    {
        $year = isset($input['year']) ? (int) $input['year'] : (int) now()->year;
        $operation = strtolower(trim((string) ($input['operation'] ?? 'both')));
        if (! in_array($operation, ['sell', 'buy', 'both'], true))
        {
            return 'Invalid operation. Use sell, buy, or both.';
        }

        $analytics = app(InvoiceAnalyticsService::class);
        $report = $analytics->buildYearReport($teamId, $year);
        $lines = ["Category breakdown for {$report['year']}:"];

        if ($operation === 'sell' || $operation === 'both')
        {
            $lines[] = 'Income (sell):';
            foreach ($report['income_categories'] as $row)
            {
                $lines[] = '  - '.$row['name'].': '.number_format($row['total'], 2)
                    .' ('.number_format($row['share_percent'], 1).'%)';
            }
            if ($report['income_categories'] === [])
            {
                $lines[] = '  (none)';
            }
        }

        if ($operation === 'buy' || $operation === 'both')
        {
            $lines[] = 'Expenses (buy):';
            foreach ($report['expense_categories'] as $row)
            {
                $lines[] = '  - '.$row['name'].': '.number_format($row['total'], 2)
                    .' ('.number_format($row['share_percent'], 1).'%)';
            }
            if ($report['expense_categories'] === [])
            {
                $lines[] = '  (none)';
            }
        }

        return $this->truncate(implode("\n", $lines));
    }

    private function runFinancialGrowthScenario(int $teamId, array $input): string
    {
        $multiplier = isset($input['multiplier']) ? (float) $input['multiplier'] : 0.0;
        if ($multiplier < 1)
        {
            return 'multiplier is required and must be at least 1 (e.g. 2 for double profit).';
        }

        $year = isset($input['year']) ? (int) $input['year'] : (int) now()->year;
        $analytics = app(InvoiceAnalyticsService::class);
        $scenario = $analytics->buildGrowthScenario($teamId, $year, $multiplier);

        return $this->truncate($analytics->formatGrowthScenarioForAssistant($scenario));
    }

    private function getInvoiceSummary(int $teamId, User $user): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Invoice::class))
        {
            return 'You do not have permission to view invoices.';
        }

        $stats = app(InvoiceSummaryService::class)->buildIndexStats($teamId);

        $lines = [
            'Resumen de facturas del equipo (ventas):',
            '- Impagas: '.$stats['unpaid']['count'].' · '.$stats['unpaid']['amount_label'],
            '- Vencidas: '.$stats['overdue']['count'].' · '.$stats['overdue']['amount_label'],
            '- Cobradas (últimos 30 días): '.$stats['collected']['count'].' · '.$stats['collected']['amount_label'],
            '- Notas de crédito (últimos 30 días): '.$stats['credit_notes']['count'].' · '.$stats['credit_notes']['amount_label'],
            '- Borradores: '.$stats['draft']['count'].' · '.$stats['draft']['amount_label'],
            '',
            'Para el detalle usá list_invoices con filter unpaid, overdue, collected, credit_notes o draft.',
        ];

        return $this->structuredToolResult(implode("\n", $lines), [
            'summary' => [
                'unpaid' => $stats['unpaid'],
                'overdue' => $stats['overdue'],
                'collected' => $stats['collected'],
                'credit_notes' => $stats['credit_notes'],
                'draft' => $stats['draft'],
            ],
        ]);
    }

    private function listInvoices(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Invoice::class))
        {
            return 'You do not have permission to view invoices.';
        }

        $summary = app(InvoiceSummaryService::class);
        [$issuedFrom, $issuedTo] = AssistantDateRange::normalize(
            isset($input['issued_from']) ? (string) $input['issued_from'] : null,
            isset($input['issued_to']) ? (string) $input['issued_to'] : null,
        );

        $filterProvided = array_key_exists('filter', $input) && trim((string) $input['filter']) !== '';
        $requestedFilter = $filterProvided
            ? strtolower(trim((string) $input['filter']))
            : (($issuedFrom !== null || $issuedTo !== null) ? 'all' : 'unpaid');
        $filter = $summary->resolveListFilter($requestedFilter);
        if (! in_array($filter, array_merge(InvoiceSummaryService::SUMMARY_FILTERS, ['all']), true))
        {
            $filter = ($issuedFrom !== null || $issuedTo !== null) ? 'all' : 'unpaid';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : 15;
        $limit = max(1, min(40, $limit));

        $enterpriseId = isset($input['enterprise_id']) ? (int) $input['enterprise_id'] : 0;
        $clientQuery = trim((string) ($input['client_query'] ?? ''));
        $clientLabel = null;

        if ($enterpriseId < 1 && $clientQuery !== '')
        {
            $clientsQuery = Enterprise::query()
                ->where('team_id', $teamId)
                ->select(['id', 'name', 'code']);
            SearchNormalizer::applyEnterpriseNavbarConditions($clientsQuery, $clientQuery);
            $matches = $clientsQuery->limit(5)->get();

            if ($matches->isEmpty())
            {
                return $this->truncate('No clients found for "'.$clientQuery.'". Try search_clients or another spelling.');
            }

            if ($matches->count() > 1)
            {
                $rows = $matches->map(fn (Enterprise $client): array => [
                    'id' => (int) $client->id,
                    'name' => (string) $client->name,
                    'code' => (string) ($client->code ?: ''),
                ])->values()->all();

                return $this->structuredToolResult(
                    'Several clients match "'.$clientQuery.'". Call list_invoices again with enterprise_id.',
                    ['clients' => $rows],
                );
            }

            $enterpriseId = (int) $matches->first()->id;
            $clientLabel = (string) $matches->first()->name;
        }

        if ($enterpriseId > 0)
        {
            $enterprise = Enterprise::query()
                ->where('team_id', $teamId)
                ->whereKey($enterpriseId)
                ->first(['id', 'name', 'code']);
            if (! $enterprise instanceof Enterprise)
            {
                return 'Client not found in this team for enterprise_id '.$enterpriseId.'.';
            }
            $clientLabel = (string) $enterprise->name;
        }

        $query = Invoice::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->with(['enterprise:id,name,code', 'currency', 'stripeInvoiceSync']);

        if ($enterpriseId > 0)
        {
            $query->where('enterprise_id', $enterpriseId);
        }

        $summary->applySummaryFilter($query, $filter);

        if (in_array($filter, InvoiceSummaryService::ROLLING_SUMMARY_FILTERS, true))
        {
            // applySummaryFilter already applies rolling for collected; credit_notes uses applyRolling in metrics only.
            // Explicit issue-date bounds replace the rolling window.
            if ($filter === 'credit_notes' && $issuedFrom === null && $issuedTo === null)
            {
                $fromDate = Carbon::now()->subDays(InvoiceSummaryService::ROLLING_SUMMARY_DAYS)->startOfDay()->toDateString();
                $query->whereDate('invoices.date', '>=', $fromDate);
            }
        }

        if ($issuedFrom !== null)
        {
            $query->whereDate('invoices.date', '>=', $issuedFrom);
        }
        if ($issuedTo !== null)
        {
            $query->whereDate('invoices.date', '<=', $issuedTo);
        }

        $totalMatching = (int) (clone $query)->count();

        $invoices = $query
            ->orderByDesc('date')
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($invoices->isEmpty())
        {
            $scope = $clientLabel !== null ? ' for '.$clientLabel : '';
            $dateScope = AssistantDateRange::label($issuedFrom, $issuedTo, 'issued');

            return $this->truncate('No invoices'.$scope.' for filter "'.$filter.'"'.$dateScope.'.');
        }

        $rows = $invoices->map(function (Invoice $invoice): array
        {
            $currency = strtoupper((string) ($invoice->currency_code ?: config('verifactu.default_currency', 'EUR')));
            $balance = round((float) $invoice->balance, 2);
            $total = round((float) $invoice->total_amount, 2);
            $paymentUrl = $balance > 0 ? $invoice->stripeHostedInvoiceUrl() : null;

            return [
                'id' => (int) $invoice->id,
                'number' => trim((string) $invoice->number) !== '' ? (string) $invoice->number : '#'.$invoice->id,
                'client' => (string) ($invoice->enterprise?->name ?: ''),
                'enterprise_id' => (int) ($invoice->enterprise_id ?: 0),
                'date' => $invoice->date !== null ? Carbon::parse($invoice->date)->toDateString() : null,
                'due_date' => $invoice->due_date !== null ? Carbon::parse($invoice->due_date)->toDateString() : null,
                'status' => (string) $invoice->status_label,
                'total' => Helpers::formatMoney($total, $currency),
                'balance' => Helpers::formatMoney($balance, $currency),
                'balance_amount' => $balance,
                'currency' => $currency,
                'payment_url' => is_string($paymentUrl) && $paymentUrl !== '' ? $paymentUrl : null,
                'url' => '/invoice/'.$invoice->id,
            ];
        })->values()->all();

        $headerParts = ['Found '.$totalMatching.' invoice(s)'];
        if ($clientLabel !== null)
        {
            $headerParts[] = 'for '.$clientLabel;
        }
        $dateScope = trim(AssistantDateRange::label($issuedFrom, $issuedTo, 'issued'));
        $headerParts[] = '(filter: '.$filter.($dateScope !== '' ? ', '.$dateScope : '').', showing '.count($rows).')';

        return $this->structuredToolResult(implode(' ', $headerParts).':', [
            'filter' => $filter,
            'issued_from' => $issuedFrom,
            'issued_to' => $issuedTo,
            'total_matching' => $totalMatching,
            'enterprise_id' => $enterpriseId > 0 ? $enterpriseId : null,
            'client' => $clientLabel,
            'invoices' => $rows,
        ]);
    }

    private function listServices(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', Service::class))
        {
            return 'You do not have permission to list services.';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : 15;
        $limit = max(1, min(40, $limit));
        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;
        $enterpriseId = isset($input['enterprise_id']) ? (int) $input['enterprise_id'] : 0;
        $clientQuery = trim((string) ($input['client_query'] ?? ''));
        $clientLabel = null;

        if ($enterpriseId < 1 && $clientQuery !== '')
        {
            $clientsQuery = Enterprise::query()
                ->where('team_id', $teamId)
                ->select(['id', 'name', 'code']);
            SearchNormalizer::applyEnterpriseNavbarConditions($clientsQuery, $clientQuery);
            $matches = $clientsQuery->limit(5)->get();

            if ($matches->isEmpty())
            {
                return $this->truncate('No clients found for "'.$clientQuery.'". Try search_clients or another spelling.');
            }

            if ($matches->count() > 1)
            {
                $rows = $matches->map(fn (Enterprise $client): array => [
                    'id' => (int) $client->id,
                    'name' => (string) $client->name,
                    'code' => (string) ($client->code ?: ''),
                ])->values()->all();

                return $this->structuredToolResult(
                    'Several clients match "'.$clientQuery.'". Call list_services again with enterprise_id.',
                    ['clients' => $rows],
                );
            }

            $enterpriseId = (int) $matches->first()->id;
            $clientLabel = (string) $matches->first()->name;
        }

        if ($enterpriseId > 0)
        {
            $enterprise = Enterprise::query()
                ->where('team_id', $teamId)
                ->whereKey($enterpriseId)
                ->first(['id', 'name', 'code']);
            if (! $enterprise instanceof Enterprise)
            {
                return 'Client not found in this team for enterprise_id '.$enterpriseId.'.';
            }
            $clientLabel = (string) $enterprise->name;
        }

        $query = Service::withoutGlobalScopes()
            ->whereHas('client', fn ($q) => $q->where('team_id', $teamId))
            ->with(['client:id,name,code', 'category:id,name', 'responsible:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($enterpriseId > 0)
        {
            $query->where('enterprise_id', $enterpriseId);
        }

        AssistantDateRange::applyCreatedAt($query, $createdFrom, $createdTo);

        $totalMatching = (int) (clone $query)->count();
        $services = $query->limit($limit)->get();

        if ($services->isEmpty())
        {
            $scope = $clientLabel !== null ? ' for '.$clientLabel : '';
            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);

            return $this->truncate('No services found'.$scope.$dateScope.'.');
        }

        $rows = $services->map(function (Service $service): array
        {
            return [
                'id' => (int) $service->id,
                'description' => (string) ($service->description ?: ''),
                'client' => (string) ($service->client?->name ?: ''),
                'enterprise_id' => (int) ($service->enterprise_id ?: 0),
                'category' => (string) ($service->category?->name ?: ''),
                'status' => strip_tags((string) $service->status_label),
                'price' => $service->price !== null ? (float) $service->price : null,
                'responsible' => (string) ($service->responsible?->name ?: ''),
                'created_at' => $service->created_at?->toDateString(),
                'url' => '/service/'.$service->id,
            ];
        })->values()->all();

        $headerParts = ['Found '.$totalMatching.' service(s)'];
        if ($clientLabel !== null)
        {
            $headerParts[] = 'for '.$clientLabel;
        }
        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));
        $headerParts[] = '('.($dateScope !== '' ? $dateScope.', ' : '').'showing '.count($rows).')';

        return $this->structuredToolResult(implode(' ', $headerParts).':', [
            'created_from' => AssistantDateRange::parse($createdFrom),
            'created_to' => AssistantDateRange::parse($createdTo),
            'total_matching' => $totalMatching,
            'enterprise_id' => $enterpriseId > 0 ? $enterpriseId : null,
            'client' => $clientLabel,
            'services' => $rows,
        ]);
    }

    private function getAccountReport(int $teamId, array $input): string
    {
        $reportType = $input['report_type'] ?? 'summary';

        if ($reportType === 'summary')
        {
            $contactCount = Contact::withoutGlobalScopes()->where('team_id', $teamId)->count();
            $taskCount = Task::withoutGlobalScopes()->where('team_id', $teamId)->count();

            return $this->truncate("Account summary: {$contactCount} contacts, {$taskCount} tasks.");
        }

        if ($reportType === 'contacts')
        {
            $contacts = Contact::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->orderBy('name')
                ->limit(50)
                ->get(['id', 'name', 'email']);

            $lines = $contacts->map(fn ($c) => "  - {$c->name} (id: {$c->id})".($c->email ? " - {$c->email}" : ''))->implode("\n");

            return $this->truncate("Contacts:\n".($lines ?: '  (none)'));
        }

        if ($reportType === 'tasks')
        {
            $tasks = Task::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->with('status')
                ->orderByDesc('created_at')
                ->limit(20)
                ->get(['id', 'title', 'status_id', 'due_date']);

            $lines = $tasks->map(fn ($t) => '  - '.$t->title.' (id: '.$t->id.', status: '.($t->status->name ?? 'N/A').', due: '.($t->due_date?->format('Y-m-d') ?? 'N/A').')')->implode("\n");

            return $this->truncate("Recent tasks:\n".($lines ?: '  (none)'));
        }

        return "Unknown report_type: {$reportType}. Use summary, contacts, or tasks.";
    }

    private function sendWhatsAppMessage(User $user, array $input): string
    {
        $contactId = isset($input['contact_id']) ? (int) $input['contact_id'] : null;
        $phone = isset($input['phone']) ? preg_replace('/[^0-9]/', '', (string) $input['phone']) : null;
        $message = trim((string) ($input['message'] ?? ''));

        if ($message === '')
        {
            return 'Message text is required.';
        }

        if ($this->rehearsalChatOutbox->isCapturing())
        {
            $this->rehearsalChatOutbox->push($message);

            return 'El mensaje quedó en este chat. No digas que salió por otro WhatsApp.';
        }

        if ($contactId !== null)
        {
            $contact = Contact::withoutGlobalScopes()->find($contactId);
            if (! $contact)
            {
                return "Contact id {$contactId} not found.";
            }
            $phone = $contact->getWhatsAppNumber();
            if ($phone)
            {
                $phone = preg_replace('/[^0-9]/', '', $phone);
            }
        }

        if (! $phone || $phone === '')
        {
            return 'Provide either contact_id or phone (digits with country code) to send WhatsApp.';
        }

        if ($this->contextCustomerPhone !== null && $this->contextCustomerPhone !== '')
        {
            if (WhatsAppCartSessionKey::fromPhone((string) $phone) !== $this->contextCustomerPhone)
            {
                Log::warning('AssistantToolsService blocked cross-thread WhatsApp send', [
                    'tool' => 'send_whatsapp_message',
                    'requested_phone' => $phone,
                    'context_customer_phone' => $this->contextCustomerPhone,
                    'context_user_id' => $this->contextUserId,
                    'context_team_id' => $this->contextTeamId,
                    'input_contact_id' => $contactId,
                ]);

                return 'For WhatsApp inbound conversations, send_whatsapp_message can only reply to the current customer phone in this chat.';
            }
        }

        $gateway = $this->resolveWhatsAppGatewayForToolSend();
        if (! $gateway->isConfigured())
        {
            return 'WhatsApp is not configured for this team.';
        }

        if (! app(WhatsAppCustomerServiceWindow::class)->isOpen((string) $phone))
        {
            return 'Cannot send WhatsApp: more than 24 hours since the customer last wrote. Wait for them to message first.';
        }

        $outbound = WhatsAppOutboundText::stripInternalQaMarkers(WhatsAppOutboundText::sanitize($message));
        if ($outbound === '')
        {
            return 'Message text is empty after sanitization.';
        }

        if ($this->whatsappToolSingleCustomerSendPerTurn && $this->whatsappToolSendCount >= 1)
        {
            return 'Opening WhatsApp was already sent in this turn. Do not call send_whatsapp_message again; reply with a brief acknowledgement for the operator only (not a second customer message).';
        }

        $gateway->sendMessage($phone, $outbound, null, $user->id);

        if ($this->whatsappToolSingleCustomerSendPerTurn)
        {
            $this->whatsappToolSendCount++;
        }

        return $this->truncate("WhatsApp message sent to {$phone}.");
    }

    private function sendContactOutreach(int $teamId, User $user, array $input): string
    {
        $contact = $this->resolveContactForTools($teamId, $user, $input);
        if (is_string($contact))
        {
            return $contact;
        }

        $channel = strtolower(trim((string) ($input['channel'] ?? '')));
        if (! in_array($channel, ['email', 'whatsapp'], true))
        {
            return 'channel must be email or whatsapp.';
        }

        $message = trim((string) ($input['message'] ?? ''));
        if ($message === '')
        {
            return 'message is required.';
        }

        $subject = isset($input['subject']) ? trim((string) $input['subject']) : null;
        if ($channel === 'email' && ($subject === null || $subject === ''))
        {
            return 'subject is required for email outreach.';
        }

        try
        {
            $interaction = app(ContactOutreachService::class)->send(
                $user,
                $contact,
                $channel,
                $message,
                $subject,
            );
        } catch (\Illuminate\Validation\ValidationException $e)
        {
            $first = collect($e->errors())->flatten()->first();

            return is_string($first) && $first !== '' ? $first : 'Could not send outreach.';
        }

        $name = trim($contact->name.' '.($contact->surname ?? ''));

        return $this->truncate(
            ucfirst($channel).' sent to '.$name.' (contact id '.$contact->id.', interaction id '.$interaction->id.').',
        );
    }

    private function sendClientAccessLink(int $teamId, User $user, array $input): string
    {
        $contact = $this->resolveContactForTools($teamId, $user, $input);
        if (is_string($contact))
        {
            return $contact;
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team instanceof Team)
        {
            return 'Team not found.';
        }

        if (! Gate::forUser($user)->allows('update', $contact))
        {
            return 'You do not have permission to manage access for this contact.';
        }

        $channel = strtolower(trim((string) ($input['channel'] ?? 'email')));
        if (! in_array($channel, ['email', 'whatsapp'], true))
        {
            $channel = 'email';
        }

        $hours = isset($input['hours_valid']) ? (int) $input['hours_valid'] : 72;
        $hours = max(1, min(720, $hours));
        $alsoWelcome = (bool) ($input['also_send_welcome_email'] ?? false);

        try
        {
            $access = app(InboxContactAccessService::class)->apply(
                $team,
                $contact,
                null,
                $alsoWelcome,
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e)
        {
            return $e->getMessage() !== '' ? $e->getMessage() : 'Could not create client access.';
        }

        $clientUser = User::query()->find((int) ($access['user']['id'] ?? 0));
        if (! $clientUser instanceof User)
        {
            return 'Client user was not created.';
        }

        $token = TokenHelper::generateSignedToken($clientUser, 'assistant_client_access', $hours);
        $loginUrl = url(route('login.token', ['token' => $token], false));
        $name = trim($contact->name.' '.($contact->surname ?? ''));
        $body = 'Hola '.$name.', este es tu acceso a '.$team->name.': '.$loginUrl
            .' (válido '.$hours.' horas).';
        $subject = 'Acceso a '.$team->name;

        try
        {
            app(ContactOutreachService::class)->send($user, $contact, $channel, $body, $subject);
        } catch (\Illuminate\Validation\ValidationException $e)
        {
            $first = collect($e->errors())->flatten()->first();

            return 'User ready (id '.$clientUser->id.') but could not send the link: '
                .(is_string($first) && $first !== '' ? $first : 'send failed');
        }

        return $this->structuredToolResult(
            'Client access link sent by '.$channel.' to '.$name.'.',
            [
                'contact_id' => (int) $contact->id,
                'user_id' => (int) $clientUser->id,
                'email' => (string) $clientUser->email,
                'channel' => $channel,
                'hours_valid' => $hours,
                'created' => (bool) ($access['created'] ?? false),
                'welcome_email_queued' => $alsoWelcome,
                'login_url' => $loginUrl,
            ],
        );
    }

    private function sendOrderWhatsAppQuote(int $teamId, User $user, array $input): string
    {
        $orderId = (int) ($input['order_id'] ?? 0);
        if ($orderId < 1)
        {
            return 'order_id is required.';
        }

        $order = Order::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->with(['contact', 'currency', 'store'])
            ->find($orderId);

        if (! $order instanceof Order)
        {
            return "Order with id {$orderId} not found in this team.";
        }

        try
        {
            $result = app(ShopOrderWhatsAppQuoteService::class)->send($order, $user);
        } catch (\Illuminate\Validation\ValidationException $e)
        {
            $first = collect($e->errors())->flatten()->first();

            return is_string($first) && $first !== '' ? $first : 'Could not send order WhatsApp quote.';
        }

        return $this->structuredToolResult(
            'Order quote sent by WhatsApp to '.$result['phone'].'.',
            [
                'order_id' => (int) $order->id,
                'order_number' => (string) ($order->order_number ?? ''),
                'phone' => (string) $result['phone'],
                'message_preview' => mb_substr((string) $result['message'], 0, 280),
            ],
        );
    }

    private function createTask(int $teamId, int $currentUserId, array $input): string
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '')
        {
            return 'Task title is required.';
        }

        $description = isset($input['description']) ? trim((string) $input['description']) : null;
        $assigneeQuery = trim((string) ($input['assignee'] ?? $input['responsible_email'] ?? ''));
        $dueDays = isset($input['due_days']) ? (int) $input['due_days'] : 7;
        if ($dueDays < 1)
        {
            $dueDays = 7;
        }

        $responsibleId = $currentUserId;
        if ($assigneeQuery !== '')
        {
            $resolved = $this->resolveTaskAssignee($teamId, $assigneeQuery);
            if (is_string($resolved))
            {
                return $resolved;
            }

            $responsibleId = $resolved->id;
        }

        $boardId = TeamTaskBoardResolver::resolveBoardId($teamId);
        $defaultStatus = TaskStatus::orderBy('order')->first();
        $statusId = $defaultStatus ? $defaultStatus->id : 1;

        $task = Task::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'board_id' => $boardId,
            'title' => $title,
            'description' => $description ?? '',
            'responsible_id' => $responsibleId,
            'status_id' => $statusId,
            'start_date' => now()->toDateString(),
            'due_date' => now()->addDays($dueDays)->toDateString(),
            'order' => 0,
        ]);

        Log::info('AssistantToolsService create_task success', [
            'team_id' => $teamId,
            'task_id' => $task->id,
            'board_id' => $boardId,
            'responsible_id' => $responsibleId,
        ]);

        $assigneeUser = User::withoutGlobalScopes()->find($responsibleId);
        $assigneeLabel = $assigneeUser
            ? $assigneeUser->name.' ('.$assigneeUser->email.')'
            : "user id {$responsibleId}";
        $dueStr = $task->due_date ? Carbon::parse($task->due_date)->format('Y-m-d') : 'N/A';
        $editUrl = route('task.edit', $task->id);

        return $this->truncate("Task created: {$task->title} (id: {$task->id}), assigned to {$assigneeLabel}, due {$dueStr}, board_id {$boardId}. Edit URL: {$editUrl}");
    }

    /**
     * Match a team member by email or by first name. A miss or two matches does not fall back to the current user.
     */
    private function resolveTaskAssignee(int $teamId, string $query): User|string
    {
        $members = User::withoutGlobalScopes()
            ->whereHas('teams', fn ($q) => $q->where('teams.id', $teamId))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        if (str_contains($query, '@'))
        {
            $match = $members->first(fn (User $member): bool => strcasecmp((string) $member->email, $query) === 0);
            if ($match === null)
            {
                return 'No team member uses the email '.$query.'. Task was not created.';
            }

            return $match;
        }

        $needle = mb_strtolower($query);
        $matches = $members->filter(function (User $member) use ($needle): bool
        {
            $name = mb_strtolower(trim((string) $member->name));
            if ($name === $needle || str_starts_with($name, $needle.' '))
            {
                return true;
            }

            $first = explode(' ', $name)[0] ?? '';

            return $first === $needle;
        })->values();

        if ($matches->count() === 1)
        {
            return $matches->first();
        }

        if ($matches->isEmpty())
        {
            return 'No team member is named «'.$query.'». Task was not created. Use list_team_users if you need the names on this team.';
        }

        $lines = $matches->map(fn (User $member): string => $member->name.' ('.$member->email.')')->implode(', ');

        return 'Several team members match «'.$query.'»: '.$lines.'. Ask which one. Task was not created.';
    }

    private function searchTasks(int $teamId, array $input): string
    {
        $query = trim((string) ($input['query'] ?? ''));
        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;
        $hasDates = AssistantDateRange::hasBounds($createdFrom, $createdTo);

        if ($query === '' && ! $hasDates)
        {
            return 'Provide query and/or created_from/created_to.';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : 10;
        $limit = max(1, min(25, $limit));

        $tasksQuery = Task::withoutGlobalScopes()
            ->with('status')
            ->where('team_id', $teamId);

        if ($query !== '')
        {
            $tasksQuery->where('title', 'like', '%'.$query.'%');
        }

        AssistantDateRange::applyCreatedAt($tasksQuery, $createdFrom, $createdTo);

        $tasks = $tasksQuery->orderByDesc('updated_at')->limit($limit)->get();

        if ($tasks->isEmpty())
        {
            $scope = $query !== '' ? ' matching "'.$query.'"' : '';
            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);

            return 'No tasks found'.$scope.$dateScope.'.';
        }

        $lines = $tasks->map(function (Task $task): string
        {
            $statusKey = $task->status?->name ?? 'UNKNOWN';
            $statusLabel = $task->status?->translated_name ?? $statusKey;

            return '  - '.$task->title.' (id: '.$task->id.', status: '.$statusKey.' / '.$statusLabel.')';
        })->implode("\n");

        $count = $tasks->count();
        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));

        return $this->truncate(
            "Found {$count} task(s)".($dateScope !== '' ? ' ('.$dateScope.')' : '').":\n".$lines,
        );
    }

    private function listProjects(int $teamId, array $input): string
    {
        $limit = isset($input['limit']) ? (int) $input['limit'] : 15;
        $limit = max(1, min(30, $limit));
        $query = trim((string) ($input['query'] ?? ''));
        $includeClosed = filter_var($input['include_closed'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $projects = Project::withoutGlobalScopes()
            ->with(['status', 'client', 'responsible'])
            ->where('team_id', $teamId);

        if ($query !== '')
        {
            $projects->where('name', 'like', '%'.$query.'%');
        }

        $status = $this->resolveProjectStatus(trim((string) ($input['status'] ?? '')));
        if (trim((string) ($input['status'] ?? '')) !== '' && $status === null)
        {
            return 'Unknown project status "'.trim((string) $input['status']).'". Use a Spanish label such as Presupuesto, En progreso, Aprobado or Finalizado.';
        }

        if ($status !== null)
        {
            $projects->where('status_id', $status->id);
        } elseif (! $includeClosed)
        {
            $projects->whereNotIn('status_id', ProjectStatus::hiddenFromDefaultListStatusIds());
        }

        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;
        AssistantDateRange::applyCreatedAt($projects, $createdFrom, $createdTo);

        $rows = $projects->orderByDesc('updated_at')->limit($limit)->get();

        if ($rows->isEmpty())
        {
            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);

            return $query !== ''
                ? 'No projects found matching "'.$query.'"'.$dateScope.'.'
                : 'No projects found'.$dateScope.'.';
        }

        $lines = $rows->map(fn (Project $project): string => $this->projectLine($project))->implode("\n");
        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));

        return $this->truncate(
            'Found '.$rows->count().' project(s)'.($dateScope !== '' ? ' ('.$dateScope.')' : '').":\n".$lines,
        );
    }

    private function updateProject(int $teamId, array $input): string
    {
        $project = $this->projectForAssistant($teamId, (int) ($input['project_id'] ?? 0));
        if (! $project instanceof Project)
        {
            return $project;
        }

        $changes = [];

        if (array_key_exists('name', $input))
        {
            $name = trim((string) $input['name']);
            if ($name === '')
            {
                return 'Project name cannot be empty.';
            }
            $project->name = $name;
            $changes[] = 'name';
        }

        if (array_key_exists('description', $input))
        {
            $project->description = trim((string) $input['description']);
            $changes[] = 'description';
        }

        foreach (['date_start', 'date_end'] as $dateField)
        {
            if (! array_key_exists($dateField, $input))
            {
                continue;
            }

            $value = trim((string) $input[$dateField]);
            if ($value !== '' && strtotime($value) === false)
            {
                return $dateField.' must be a date (Y-m-d).';
            }

            $project->{$dateField} = $value !== '' ? $value : null;
            $changes[] = $dateField;
        }

        if (array_key_exists('responsible_email', $input))
        {
            $email = trim((string) $input['responsible_email']);
            $responsible = User::withoutGlobalScopes()
                ->whereHas('teams', fn ($teams) => $teams->where('teams.id', $teamId))
                ->where('email', $email)
                ->first();

            if ($responsible === null)
            {
                return 'No team member found with email '.$email.'.';
            }

            $project->responsible_id = $responsible->id;
            $changes[] = 'responsible';
        }

        if ($changes === [])
        {
            return 'Nothing to update. Pass name, description, date_start, date_end, or responsible_email.';
        }

        $project->save();
        $project->load(['status', 'client', 'responsible']);

        return $this->truncate('Project updated ('.implode(', ', $changes).'): '.$this->projectLine($project));
    }

    private function updateProjectStatus(int $teamId, array $input): string
    {
        $project = $this->projectForAssistant($teamId, (int) ($input['project_id'] ?? 0));
        if (! $project instanceof Project)
        {
            return $project;
        }

        $statusInput = trim((string) ($input['status'] ?? ''));
        if ($statusInput === '')
        {
            return 'status is required.';
        }

        $status = $this->resolveProjectStatus($statusInput);
        if ($status === null)
        {
            return 'Unknown project status "'.$statusInput.'". Use a Spanish label such as Presupuesto, En progreso, Aprobado or Finalizado.';
        }

        if ($project->isBudgetContentLocked() && ! $project->canTransitionToStatus((int) $status->id))
        {
            return 'Este presupuesto aprobado ya no admite ese estado. Solo se puede pasar a un estado posterior permitido.';
        }

        if ((int) $project->status_id === (int) $status->id)
        {
            return $this->truncate('Project "'.$project->name.'" (id: '.$project->id.') is already '.$status->translated_name.'.');
        }

        $project->status_id = $status->id;
        $project->save();
        $project->load(['status', 'client', 'responsible']);

        return $this->truncate('Project status updated: '.$this->projectLine($project));
    }

    private function projectForAssistant(int $teamId, int $projectId): Project|string
    {
        if ($projectId < 1)
        {
            return 'project_id is required. Call list_projects first.';
        }

        $project = Project::withoutGlobalScopes()
            ->with(['status', 'client', 'responsible'])
            ->where('team_id', $teamId)
            ->find($projectId);

        return $project ?? 'Project with id '.$projectId.' not found in this team.';
    }

    private function projectLine(Project $project): string
    {
        $statusKey = $project->status?->name ?? 'UNKNOWN';
        $statusLabel = $project->status?->translated_name ?? $statusKey;
        $client = $project->client?->name ?? 'Sin cliente';
        $responsible = $project->responsible?->name ?? 'Sin responsable';
        $start = $project->date_start?->format('Y-m-d') ?? '—';
        $end = $project->date_end?->format('Y-m-d') ?? '—';

        return '  - '.$project->name.' (id: '.$project->id.', client: '.$client.', status: '.$statusKey.' / '.$statusLabel.', responsible: '.$responsible.', start: '.$start.', end: '.$end.')';
    }

    private function resolveProjectStatus(string $input): ?ProjectStatus
    {
        $needle = mb_strtolower(trim($input));
        if ($needle === '')
        {
            return null;
        }

        $map = [
            'presupuesto' => ProjectStatus::STATUS_BUDGET,
            'budget' => ProjectStatus::STATUS_BUDGET,
            'presupuestado' => ProjectStatus::STATUS_BUDGETED,
            'budgeted' => ProjectStatus::STATUS_BUDGETED,
            'autorizado' => ProjectStatus::STATUS_AUTHORIZED,
            'authorized' => ProjectStatus::STATUS_AUTHORIZED,
            'enviado' => ProjectStatus::STATUS_SENT,
            'sent' => ProjectStatus::STATUS_SENT,
            'recibido' => ProjectStatus::STATUS_RECEIVED,
            'received' => ProjectStatus::STATUS_RECEIVED,
            'aprobado' => ProjectStatus::STATUS_APPROVED,
            'approved' => ProjectStatus::STATUS_APPROVED,
            'esperando respuesta' => ProjectStatus::STATUS_WAITING_FOR_RESPONSE,
            'en progreso' => ProjectStatus::STATUS_IN_PROGRESS,
            'in progress' => ProjectStatus::STATUS_IN_PROGRESS,
            'in_progress' => ProjectStatus::STATUS_IN_PROGRESS,
            'finalizado' => ProjectStatus::STATUS_FINISHED,
            'finished' => ProjectStatus::STATUS_FINISHED,
            'para facturar' => ProjectStatus::STATUS_TO_INVOICE,
            'facturado' => ProjectStatus::STATUS_INVOICED,
            'invoiced' => ProjectStatus::STATUS_INVOICED,
            'no aprobado' => ProjectStatus::STATUS_NOT_APPROVED,
            'bonificado' => ProjectStatus::STATUS_BONIFIED,
        ];

        if (isset($map[$needle]))
        {
            return ProjectStatus::query()->find($map[$needle]);
        }

        return ProjectStatus::query()->get()->first(function (ProjectStatus $status) use ($needle): bool
        {
            return mb_strtolower((string) $status->name) === $needle
                || mb_strtolower($status->translated_name) === $needle;
        });
    }

    private function listTaskStatuses(): string
    {
        $statuses = TaskStatus::orderBy('order')->get();
        $lines = $statuses->map(function (TaskStatus $status): string
        {
            return '  - '.$status->name.' → '.$status->translated_name;
        })->implode("\n");

        return $this->truncate("Task statuses:\n".($lines ?: '  (none)'));
    }

    private function updateTaskStatus(int $teamId, User $user, array $input): string
    {
        $taskId = (int) ($input['task_id'] ?? 0);
        $statusInput = trim((string) ($input['status'] ?? ''));

        if ($taskId < 1)
        {
            return 'task_id is required.';
        }
        if ($statusInput === '')
        {
            return 'status is required (e.g. DONE, REVIEW, finalizada, en revisión).';
        }

        $task = Task::withoutGlobalScopes()
            ->with('status')
            ->where('team_id', $teamId)
            ->find($taskId);

        if ($task === null)
        {
            return "Task with id {$taskId} not found in this team.";
        }

        $targetStatus = $this->resolveTaskStatusFromAssistantInput($statusInput);
        if ($targetStatus === null)
        {
            $available = TaskStatus::orderBy('order')->pluck('name')->implode(', ');

            return 'Unknown status "'.$statusInput.'". Use one of: '.$available.' (or Spanish: finalizada/completada, revisión, en progreso, por hacer).';
        }

        if ((int) $task->status_id === (int) $targetStatus->id)
        {
            $label = $targetStatus->translated_name;
            $sentinel = AssistantTaskStatusUpdate::formatSentinelLine(
                (int) $task->id,
                (int) $targetStatus->id,
                (string) $targetStatus->name,
            );

            return $this->truncate(
                $sentinel."\n"
                ."Task \"{$task->title}\" (id: {$task->id}) is already in status {$targetStatus->name} ({$label}).",
            );
        }

        $previousLabel = $task->status?->translated_name ?? (string) ($task->status?->name ?? '—');
        $maxOrder = (int) Task::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('status_id', $targetStatus->id)
            ->when($task->board_id !== null, fn ($q) => $q->where('board_id', $task->board_id))
            ->max('order');

        $task->status_id = $targetStatus->id;
        $task->order = $maxOrder + 1;
        $task->save();

        $newLabel = $targetStatus->translated_name;

        $sentinel = AssistantTaskStatusUpdate::formatSentinelLine(
            (int) $task->id,
            (int) $targetStatus->id,
            (string) $targetStatus->name,
        );

        return $this->truncate(
            $sentinel."\n"
            ."Task \"{$task->title}\" (id: {$task->id}) moved from {$previousLabel} to {$targetStatus->name} ({$newLabel}).",
        );
    }

    /**
     * Map assistant status input to a TaskStatus row (keys TO_DO, IN_PROGRESS, REVIEW, DONE or natural language).
     */
    private function resolveTaskStatusFromAssistantInput(string $statusInput): ?TaskStatus
    {
        $normalized = Str::ascii(mb_strtolower(trim($statusInput)));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/[^a-z0-9_]/', '', $normalized) ?? $normalized;

        $aliases = [
            'to_do' => 'TO_DO',
            'todo' => 'TO_DO',
            'por_hacer' => 'TO_DO',
            'pendiente' => 'TO_DO',
            'in_progress' => 'IN_PROGRESS',
            'inprogress' => 'IN_PROGRESS',
            'en_progreso' => 'IN_PROGRESS',
            'progreso' => 'IN_PROGRESS',
            'review' => 'REVIEW',
            'en_revision' => 'REVIEW',
            'revision' => 'REVIEW',
            'done' => 'DONE',
            'finalizada' => 'DONE',
            'finalizado' => 'DONE',
            'completada' => 'DONE',
            'completado' => 'DONE',
            'terminada' => 'DONE',
            'terminado' => 'DONE',
            'hecha' => 'DONE',
            'hecho' => 'DONE',
        ];

        $key = $aliases[$normalized] ?? strtoupper(str_replace(' ', '_', $statusInput));

        if (in_array($key, ['TO_DO', 'IN_PROGRESS', 'REVIEW', 'DONE'], true))
        {
            return TaskStatus::query()->where('name', $key)->first();
        }

        if (ctype_digit($statusInput))
        {
            return TaskStatus::query()->find((int) $statusInput);
        }

        return null;
    }

    private function listTeamUsers(int $teamId): string
    {
        $users = User::withoutGlobalScopes()
            ->whereHas('teams', fn ($q) => $q->where('teams.id', $teamId))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $lines = $users->map(fn ($u) => "  - {$u->name} ({$u->email}) id: {$u->id}")->implode("\n");

        return $this->truncate("Team members:\n".($lines ?: '  (none)'));
    }

    private function getMyProfile(User $user, int $teamId): string
    {
        $team = \App\Models\Team::withoutGlobalScopes()->find($teamId);
        $roleInTeam = null;
        if ($team)
        {
            $membership = $user->teams()->where('team_id', $team->id)->first();
            $roleInTeam = $membership?->pivot?->role ?? null;
        }

        $parts = [
            'Name: '.$user->name,
            'Email: '.($user->email ?? '—'),
            'Phone: '.($user->phone !== null ? (string) $user->phone : '—'),
            'Current team: '.($team ? $team->name : '—'),
            'Role in team: '.($roleInTeam ?? '—'),
            'Global roles: '.(implode(', ', $user->roles->pluck('name')->all()) ?: '—'),
        ];

        return $this->truncate("Profile:\n".implode("\n", $parts));
    }

    private function commitAssistantFlow(int $teamId, array $input): string
    {
        $raw = trim((string) ($input['routing_key'] ?? ''));
        if ($raw === '')
        {
            return 'Error: routing_key is required.';
        }

        $prompt = Prompt::findByRoutingKey($raw, $teamId);
        if (! $prompt || ! $prompt->is_active || $prompt->isGeneralRouter())
        {
            return 'Error: Unknown, inactive, or invalid routing_key for this team. Use the flow list from instructions or ask the user which topic they need.';
        }

        $prompt->loadMissing('module');
        $canonicalKey = $prompt->module
            ? $prompt->module->key.':'.$prompt->section_key
            : $prompt->section_key;

        $payload = [
            'routing_key' => $canonicalKey,
            'label' => $prompt->section_label,
        ];

        return 'FLOW_COMMITTED:'.json_encode($payload, JSON_UNESCAPED_UNICODE);
    }

    private function checkCalendarAvailability(int $teamId, array $input): string
    {
        $startRaw = (string) ($input['start'] ?? '');
        if ($startRaw === '')
        {
            return 'start is required.';
        }

        try
        {
            $start = CalendarEventDateTimeParser::parseForStorage($startRaw);
        } catch (\Throwable)
        {
            return 'Invalid start datetime format.';
        }

        $endRaw = (string) ($input['end'] ?? '');
        if ($endRaw !== '')
        {
            try
            {
                $end = CalendarEventDateTimeParser::parseForStorage($endRaw);
            } catch (\Throwable)
            {
                return 'Invalid end datetime format.';
            }
        } else
        {
            $end = (clone $start)->addHour();
        }

        if ($end->lessThanOrEqualTo($start))
        {
            return 'End must be after start.';
        }

        $busy = $this->calendarEventsOverlapping($teamId, $start, $end);

        if ($busy->isEmpty())
        {
            return $this->truncate(
                'The calendar is free between '
                .CalendarEventDateTimeParser::formatWallClock($start)
                .' and '
                .CalendarEventDateTimeParser::formatWallClock($end).'.',
            );
        }

        return $this->truncate("There are events in that range:\n".$this->formatBusyCalendarLines($busy));
    }

    private function createCalendarEvent(int $teamId, array $input): string
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '')
        {
            return 'title is required.';
        }

        $startRaw = (string) ($input['start'] ?? '');
        $endRaw = (string) ($input['end'] ?? '');
        if ($startRaw === '' || $endRaw === '')
        {
            return 'start and end are required.';
        }

        try
        {
            $start = CalendarEventDateTimeParser::parseForStorage($startRaw);
            $end = CalendarEventDateTimeParser::parseForStorage($endRaw);
        } catch (\Throwable)
        {
            return 'Invalid start or end datetime format.';
        }

        if ($end->lessThanOrEqualTo($start))
        {
            return 'End must be after start.';
        }

        $busy = $this->calendarEventsOverlapping($teamId, $start, $end);
        if ($busy->isNotEmpty())
        {
            return $this->truncate(
                "Cannot create the event: the calendar is busy in that time slot. Use check_calendar_availability or pick another time.\n"
                .$this->formatBusyCalendarLines($busy),
            );
        }

        $guestIds = [];
        $guestLinkWarning = '';
        try
        {
            $guestIds = $this->resolveGuestContactIdsForCalendarEvent($teamId, $input, $title);
        } catch (\Throwable $e)
        {
            report($e);
            $guestLinkWarning = ' Guest linking was skipped due to an internal error; the event was still created.';
        }

        $allDay = (bool) ($input['all_day'] ?? false);
        $team = Team::query()->find($teamId);
        $url = isset($input['url']) && trim((string) $input['url']) !== ''
            ? trim((string) $input['url'])
            : ($allDay || ! $team instanceof Team ? null : MeetRoomLink::forNewRoom($team));

        $event = CalendarEvent::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'title' => $title,
            'start' => $start,
            'end' => $end,
            'all_day' => $allDay,
            'notes' => isset($input['notes']) && $input['notes'] !== '' ? (string) $input['notes'] : null,
            'url' => $url,
            'label' => isset($input['label']) && $input['label'] !== '' ? (string) $input['label'] : 'Business',
            'location' => isset($input['location']) && trim((string) $input['location']) !== '' ? trim((string) $input['location']) : null,
        ]);

        if ($guestIds !== [])
        {
            try
            {
                $this->syncCalendarEventGuests($event, $teamId, $guestIds);
            } catch (\Throwable $e)
            {
                report($e);
                $guestLinkWarning = ' Guest linking failed; the event was still created.';
            }
        }

        PushCalendarEventToGoogleJob::dispatch($event->id, 'created');
        $emailed = app(CalendarEventInvitationService::class)->notify($event, 'created');

        $expectedGuest = $this->calendarEventExpectsGuest($input, $title);
        $guestSummary = $guestIds !== []
            ? ' Guests linked: '.$this->formatCalendarGuestNames($event->fresh('guests')).'.'
            : ($expectedGuest
                ? ' Warning: no CRM guest was linked — pass guest_contact_ids with the contact id.'
                : '');

        return $this->truncate(
            'Calendar event created: '.$event->title.' (id: '.$event->id.') from '
            .CalendarEventDateTimeParser::formatWallClock($event->start)
            .' to '
            .CalendarEventDateTimeParser::formatWallClock($event->end).'.'
            .$guestSummary
            .$guestLinkWarning
            .($event->url ? ' Meet link: '.$event->url.'. Paste this link in your reply.' : '')
            .($emailed > 0 ? ' Invitation email sent to the guests.' : ''),
        );
    }

    private function listCalendarEvents(int $teamId, array $input): string
    {
        $startRaw = (string) ($input['start'] ?? '');
        if ($startRaw === '')
        {
            return 'start is required.';
        }

        try
        {
            $start = \Carbon\Carbon::parse($startRaw)->startOfDay();
        } catch (\Throwable)
        {
            return 'Invalid start date format.';
        }

        $endRaw = (string) ($input['end'] ?? '');
        if ($endRaw !== '')
        {
            try
            {
                $end = \Carbon\Carbon::parse($endRaw)->endOfDay();
            } catch (\Throwable)
            {
                return 'Invalid end date format.';
            }
        } else
        {
            $end = (clone $start)->addDays(7)->endOfDay();
        }

        if ($end->lessThan($start))
        {
            return 'End must be after start.';
        }

        $events = CalendarEvent::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->where('end', '>', $start)
            ->where('start', '<', $end)
            ->orderBy('start')
            ->get(['id', 'title', 'start', 'end']);

        if ($events->isEmpty())
        {
            return $this->truncate('No events found between '.$start->format('Y-m-d').' and '.$end->format('Y-m-d').'.');
        }

        $lines = $events->map(function (CalendarEvent $event)
        {
            return '  id '.$event->id.': '.$event->title.' — '
                .CalendarEventDateTimeParser::formatWallClock($event->start)
                .' to '
                .CalendarEventDateTimeParser::formatWallClock($event->end);
        })->implode("\n");

        return $this->truncate("Calendar events:\n".$lines);
    }

    private function updateCalendarEvent(int $teamId, array $input): string
    {
        $eventId = (int) ($input['event_id'] ?? 0);
        if ($eventId < 1)
        {
            return 'event_id is required and must be a positive integer.';
        }

        $event = CalendarEvent::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find($eventId);

        if (! $event)
        {
            return 'Event with id '.$eventId.' not found. Use list_calendar_events to see available events.';
        }

        $beforeStart = $event->start->copy();
        $beforeEnd = $event->end->copy();
        $beforeGuestIds = $event->guests()->pluck('contacts.id')->map(fn ($id) => (int) $id)->all();

        $updates = [];

        if (array_key_exists('title', $input) && trim((string) $input['title']) !== '')
        {
            $updates['title'] = trim((string) $input['title']);
        }
        if (array_key_exists('notes', $input))
        {
            $updates['notes'] = $input['notes'] === '' || $input['notes'] === null ? null : (string) $input['notes'];
        }
        if (array_key_exists('url', $input))
        {
            $updates['url'] = $input['url'] === '' || $input['url'] === null ? null : (string) $input['url'];
        }
        if (array_key_exists('label', $input) && trim((string) $input['label']) !== '')
        {
            $updates['label'] = trim((string) $input['label']);
        }
        if (array_key_exists('location', $input))
        {
            $updates['location'] = $input['location'] === '' || $input['location'] === null ? null : trim((string) $input['location']);
        }
        if (array_key_exists('all_day', $input))
        {
            $updates['all_day'] = (bool) $input['all_day'];
        }

        if (array_key_exists('start', $input) && trim((string) $input['start']) !== '')
        {
            try
            {
                $updates['start'] = CalendarEventDateTimeParser::parseForStorage((string) $input['start']);
            } catch (\Throwable)
            {
                return 'Invalid start datetime format.';
            }
        }
        if (array_key_exists('end', $input) && trim((string) $input['end']) !== '')
        {
            try
            {
                $updates['end'] = CalendarEventDateTimeParser::parseForStorage((string) $input['end']);
            } catch (\Throwable)
            {
                return 'Invalid end datetime format.';
            }
        }

        $newStart = $updates['start'] ?? $event->start;
        $newEnd = $updates['end'] ?? $event->end;
        if ($newEnd->lessThanOrEqualTo($newStart))
        {
            return 'End must be after start.';
        }

        if (! empty($updates))
        {
            $event->update($updates);
            PushCalendarEventToGoogleJob::dispatch($event->id, 'updated');
        }

        if (array_key_exists('guest_contact_ids', $input) || array_key_exists('guest_name', $input))
        {
            $guestIds = $this->resolveGuestContactIdsForCalendarEvent(
                $teamId,
                $input,
                (string) ($updates['title'] ?? $event->title),
            );
            $this->syncCalendarEventGuests($event, $teamId, $guestIds);
        }

        $event->refresh()->load('guests');
        $scheduleChanged = ! $event->start->equalTo($beforeStart) || ! $event->end->equalTo($beforeEnd);
        $emailed = 0;
        if ($scheduleChanged)
        {
            $emailed = app(CalendarEventInvitationService::class)->notify($event, 'updated');
        } else
        {
            $newGuestIds = array_values(array_diff(
                $event->guests->pluck('id')->map(fn ($id) => (int) $id)->all(),
                $beforeGuestIds,
            ));
            if ($newGuestIds !== [])
            {
                $emailed = app(CalendarEventInvitationService::class)->notify($event, 'created', $newGuestIds);
            }
        }

        $guestSummary = $event->guests()->exists()
            ? ' Guests: '.$this->formatCalendarGuestNames($event->load('guests')).'.'
            : '';

        return $this->truncate(
            'Event updated: '.$event->title.' (id: '.$event->id.') — '
            .CalendarEventDateTimeParser::formatWallClock($event->start)
            .' to '
            .CalendarEventDateTimeParser::formatWallClock($event->end).'.'
            .$guestSummary
            .($emailed > 0 ? ' Invitation email sent to the guests.' : ''),
        );
    }

    private function createTicket(int $teamId, User $user, array $input): string
    {
        $team = \App\Models\Team::withoutGlobalScopes()->find($teamId);
        if (! $team || ! $team->hasModule('tickets'))
        {
            return 'Tickets module is not enabled for this team.';
        }

        if (! Gate::forUser($user)->allows('create', Ticket::class))
        {
            return 'You do not have permission to create tickets.';
        }

        $subject = trim((string) ($input['subject'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        if ($subject === '' || $description === '')
        {
            return 'subject and description are required to create a ticket.';
        }

        $priority = isset($input['priority']) && in_array($input['priority'], ['low', 'medium', 'high', 'urgent'], true)
            ? $input['priority']
            : 'medium';

        $ticket = Ticket::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'user_id' => $user->id,
            'subject' => $subject,
            'description' => $description,
            'priority' => $priority,
            'status' => 'open',
        ]);

        return $this->truncate("Ticket created: {$ticket->subject} (id: {$ticket->id}). Priority: {$priority}. The user can view it and add replies from the Tickets section.");
    }

    private function listOpportunityStages(): string
    {
        $stages = OpportunityStage::query()->orderBy('sort_order')->get(['slug', 'name']);
        if ($stages->isEmpty())
        {
            return 'No opportunity pipeline stages are configured. Run OpportunityStageSeeder or add stages in administration.';
        }

        $lines = $stages->map(fn (OpportunityStage $s) => "  - {$s->slug}: {$s->name}")->implode("\n");

        return $this->truncate("Pipeline stages (use stage_slug in create_opportunity):\n".$lines);
    }

    private function createOpportunity(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('create', Opportunity::class))
        {
            return 'You do not have permission to create opportunities.';
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team || ! $team->hasModule('opportunities'))
        {
            return 'The opportunities module is not enabled for this team.';
        }

        $contactId = (int) ($input['contact_id'] ?? 0);
        $name = trim((string) ($input['name'] ?? ''));
        if ($contactId < 1 || $name === '')
        {
            return 'contact_id and name are required to create an opportunity.';
        }

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($contactId);
        if (! $contact)
        {
            return "Contact id {$contactId} was not found in this team.";
        }

        if (! Gate::forUser($user)->allows('view', $contact))
        {
            return 'You do not have permission to use that contact.';
        }

        $slug = trim((string) ($input['stage_slug'] ?? 'qualification'));
        $stage = OpportunityStage::query()->where('slug', $slug)->first()
            ?? OpportunityStage::query()->orderBy('sort_order')->first();
        if (! $stage)
        {
            return 'No pipeline stages are configured. Run the OpportunityStage seeder or add stages in administration.';
        }

        $openedAt = isset($input['opened_at'])
            ? Carbon::parse((string) $input['opened_at'])->startOfDay()
            : now()->startOfDay();

        $responsibleId = $user->id;
        if ($user->hasRole('admin') && ! empty($input['responsible_email']))
        {
            $email = trim((string) $input['responsible_email']);
            $assignee = User::query()
                ->whereHas('teams', fn ($q) => $q->where('teams.id', $teamId))
                ->where('email', $email)
                ->first();
            if ($assignee)
            {
                $responsibleId = $assignee->id;
            }
        }

        $description = isset($input['description']) ? trim((string) $input['description']) : null;
        if ($description === '')
        {
            $description = null;
        }

        $offeringSummary = isset($input['offering_summary']) ? trim((string) $input['offering_summary']) : null;
        if ($offeringSummary === '')
        {
            $offeringSummary = null;
        }

        $estimatedAmount = isset($input['estimated_amount']) ? (float) $input['estimated_amount'] : null;

        $opportunity = Opportunity::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'contact_id' => $contact->id,
            'responsible_id' => $responsibleId,
            'opportunity_stage_id' => $stage->id,
            'name' => $name,
            'opened_at' => $openedAt,
            'description' => $description,
            'estimated_amount' => $estimatedAmount,
            'offering_type' => null,
            'offering_id' => null,
            'offering_summary' => $offeringSummary,
        ]);

        $url = route('opportunity.show', $opportunity->id);

        return $this->truncate("Opportunity created: «{$opportunity->name}» (id: {$opportunity->id}). Stage: {$stage->name}. Contact: {$contact->name} (id: {$contact->id}). View: {$url}");
    }

    private function addTicketResponse(int $teamId, User $user, array $input): string
    {
        $team = \App\Models\Team::withoutGlobalScopes()->find($teamId);
        if (! $team || ! $team->hasModule('tickets'))
        {
            return 'Tickets module is not enabled for this team.';
        }

        $ticketId = (int) ($input['ticket_id'] ?? 0);
        if ($ticketId < 1)
        {
            return 'ticket_id is required.';
        }

        $ticket = Ticket::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($ticketId);

        if (! $ticket)
        {
            return "Ticket with id {$ticketId} not found.";
        }

        if (! Gate::forUser($user)->allows('update', $ticket))
        {
            return 'You do not have permission to reply to this ticket.';
        }

        $message = trim((string) ($input['message'] ?? ''));
        if ($message === '')
        {
            return 'message is required to add a reply.';
        }

        $isInternalNote = (bool) ($input['is_internal_note'] ?? false);
        if ($isInternalNote && ! $user->hasRole('admin'))
        {
            return 'Only admins can add internal notes. Use is_internal_note false for a normal reply visible to the client.';
        }

        TicketResponse::withoutGlobalScopes()->create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'message' => $message,
            'is_internal_note' => $isInternalNote,
        ]);

        $statusNote = '';
        if (! $isInternalNote && in_array($ticket->status, ['open', 'waiting_client'], true))
        {
            $ticket->update(['status' => 'in_progress']);
            $statusNote = ' Ticket status set to in progress.';
        } elseif (! $isInternalNote && $ticket->status === 'in_progress')
        {
            $ticket->update(['status' => 'waiting_client']);
            $statusNote = ' Ticket status set to waiting client.';
        }

        $type = $isInternalNote ? 'Internal note' : 'Reply';

        return $this->truncate("{$type} added to ticket #{$ticket->id} ({$ticket->subject}).{$statusNote}");
    }

    private function listTickets(int $teamId, User $user, array $input): string
    {
        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team || ! $team->hasModule('tickets'))
        {
            return 'Tickets module is not enabled for this team.';
        }

        if (! Gate::forUser($user)->allows('viewAny', Ticket::class))
        {
            return 'You do not have permission to list tickets.';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : 15;
        $limit = max(1, min(40, $limit));

        $query = Ticket::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->with(['user:id,name,email', 'assignedTo:id,name,email'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        $status = isset($input['status']) ? (string) $input['status'] : '';
        if (in_array($status, ['open', 'in_progress', 'waiting_client', 'closed'], true))
        {
            $query->where('status', $status);
        }

        $priority = isset($input['priority']) ? (string) $input['priority'] : '';
        if (in_array($priority, ['low', 'medium', 'high', 'urgent'], true))
        {
            $query->where('priority', $priority);
        }

        $assigned = strtolower(trim((string) ($input['assigned'] ?? 'all')));
        if ($assigned === 'me')
        {
            $query->where('assigned_to', $user->id);
        } elseif ($assigned === 'unassigned')
        {
            $query->whereNull('assigned_to');
        }

        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;
        AssistantDateRange::applyCreatedAt($query, $createdFrom, $createdTo);

        $total = (int) (clone $query)->count();
        $tickets = $query->limit($limit)->get();

        if ($tickets->isEmpty())
        {
            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);

            return 'No tickets matched those filters'.$dateScope.'.';
        }

        $rows = $tickets->map(fn (Ticket $ticket): array => $this->ticketRow($ticket))->values()->all();
        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));

        return $this->structuredToolResult(
            'Found '.$total.' ticket(s)'.($dateScope !== '' ? ' ('.$dateScope.')' : '').' (showing '.count($rows).'):',
            [
                'created_from' => AssistantDateRange::parse($createdFrom),
                'created_to' => AssistantDateRange::parse($createdTo),
                'total_matching' => $total,
                'tickets' => $rows,
            ],
        );
    }

    private function searchTickets(int $teamId, User $user, array $input): string
    {
        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team || ! $team->hasModule('tickets'))
        {
            return 'Tickets module is not enabled for this team.';
        }

        if (! Gate::forUser($user)->allows('viewAny', Ticket::class))
        {
            return 'You do not have permission to list tickets.';
        }

        $needle = trim((string) ($input['query'] ?? ''));
        $createdFrom = isset($input['created_from']) ? (string) $input['created_from'] : null;
        $createdTo = isset($input['created_to']) ? (string) $input['created_to'] : null;
        $hasDates = AssistantDateRange::hasBounds($createdFrom, $createdTo);

        if ($needle === '' && ! $hasDates)
        {
            return 'Provide query and/or created_from/created_to.';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : 15;
        $limit = max(1, min(40, $limit));

        $ticketsQuery = Ticket::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->with(['user:id,name,email', 'assignedTo:id,name,email']);

        if ($needle !== '')
        {
            $ticketsQuery->where(function ($q) use ($needle): void
            {
                $q->where('subject', 'like', '%'.$needle.'%')
                    ->orWhere('description', 'like', '%'.$needle.'%');
            });
        }

        AssistantDateRange::applyCreatedAt($ticketsQuery, $createdFrom, $createdTo);

        $tickets = $ticketsQuery->orderByDesc('updated_at')->limit($limit)->get();

        if ($tickets->isEmpty())
        {
            $scope = $needle !== '' ? ' for "'.$needle.'"' : '';
            $dateScope = AssistantDateRange::label($createdFrom, $createdTo);

            return 'No tickets found'.$scope.$dateScope.'.';
        }

        $rows = $tickets->map(fn (Ticket $ticket): array => $this->ticketRow($ticket))->values()->all();
        $dateScope = trim(AssistantDateRange::label($createdFrom, $createdTo));
        $header = 'Found '.count($rows).' ticket(s)'
            .($needle !== '' ? ' for "'.$needle.'"' : '')
            .($dateScope !== '' ? ' ('.$dateScope.')' : '').':';

        return $this->structuredToolResult($header, [
            'created_from' => AssistantDateRange::parse($createdFrom),
            'created_to' => AssistantDateRange::parse($createdTo),
            'tickets' => $rows,
        ]);
    }

    private function getTicket(int $teamId, User $user, array $input): string
    {
        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team || ! $team->hasModule('tickets'))
        {
            return 'Tickets module is not enabled for this team.';
        }

        $ticketId = (int) ($input['ticket_id'] ?? 0);
        $ticket = Ticket::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->with([
                'user:id,name,email',
                'assignedTo:id,name,email',
                'responses' => fn ($q) => $q->orderByDesc('created_at')->limit(5)->with('user:id,name'),
            ])
            ->find($ticketId);

        if (! $ticket instanceof Ticket)
        {
            return "Ticket with id {$ticketId} not found.";
        }

        if (! Gate::forUser($user)->allows('view', $ticket))
        {
            return 'You do not have permission to view this ticket.';
        }

        $replies = $ticket->responses->map(function (TicketResponse $response): array
        {
            return [
                'at' => optional($response->created_at)?->toDateTimeString(),
                'author' => (string) ($response->user?->name ?? ''),
                'internal' => (bool) $response->is_internal_note,
                'message' => mb_substr(trim((string) $response->message), 0, 280),
            ];
        })->values()->all();

        $payload = $this->ticketRow($ticket) + [
            'description' => (string) $ticket->description,
            'recent_replies' => $replies,
            'url' => '/ticket/'.$ticket->id,
        ];

        $lines = [
            'Ticket #'.$ticket->id.': '.$ticket->subject,
            'Status: '.$ticket->status.' · Priority: '.$ticket->priority,
            'Assignee: '.($ticket->assignedTo?->name ?? 'sin asignar'),
            'Description: '.mb_substr(trim((string) $ticket->description), 0, 400),
        ];

        return $this->structuredToolResult(implode("\n", $lines), $payload);
    }

    private function updateTicketStatus(int $teamId, User $user, array $input): string
    {
        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team || ! $team->hasModule('tickets'))
        {
            return 'Tickets module is not enabled for this team.';
        }

        $ticketId = (int) ($input['ticket_id'] ?? 0);
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, ['open', 'in_progress', 'waiting_client', 'closed'], true))
        {
            return 'status must be open, in_progress, waiting_client, or closed.';
        }

        $ticket = Ticket::withoutGlobalScopes()->where('team_id', $teamId)->find($ticketId);
        if (! $ticket instanceof Ticket)
        {
            return "Ticket with id {$ticketId} not found.";
        }

        if (! Gate::forUser($user)->allows('update', $ticket))
        {
            return 'You do not have permission to update this ticket.';
        }

        $data = ['status' => $status];
        if ($status === 'closed')
        {
            $data['closed_at'] = now();
        } elseif ($ticket->status === 'closed')
        {
            $data['closed_at'] = null;
        }

        $ticket->update($data);

        return $this->truncate('Ticket #'.$ticket->id.' status set to '.$status.'.');
    }

    private function assignTicket(int $teamId, User $user, array $input): string
    {
        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team || ! $team->hasModule('tickets'))
        {
            return 'Tickets module is not enabled for this team.';
        }

        $ticketId = (int) ($input['ticket_id'] ?? 0);
        $ticket = Ticket::withoutGlobalScopes()->where('team_id', $teamId)->find($ticketId);
        if (! $ticket instanceof Ticket)
        {
            return "Ticket with id {$ticketId} not found.";
        }

        if (! Gate::forUser($user)->allows('update', $ticket))
        {
            return 'You do not have permission to assign this ticket.';
        }

        if ((bool) ($input['clear'] ?? false))
        {
            $ticket->update([
                'assigned_to' => null,
                'status' => $ticket->status === 'closed' ? 'closed' : 'open',
            ]);

            return $this->truncate('Ticket #'.$ticket->id.' unassigned.');
        }

        $assigneeId = isset($input['user_id']) ? (int) $input['user_id'] : 0;
        if ($assigneeId < 1 && ! empty($input['assignee_email']))
        {
            $email = trim((string) $input['assignee_email']);
            $assignee = User::query()
                ->whereHas('teams', fn ($q) => $q->where('teams.id', $teamId))
                ->where('email', $email)
                ->first();
            $assigneeId = $assignee ? (int) $assignee->id : 0;
        }

        if ($assigneeId < 1)
        {
            return 'Provide user_id or assignee_email (from list_team_users), or clear=true to unassign.';
        }

        $assignee = User::query()
            ->whereHas('teams', fn ($q) => $q->where('teams.id', $teamId))
            ->whereKey($assigneeId)
            ->first();
        if (! $assignee instanceof User)
        {
            return 'That user is not on this team.';
        }

        $ticket->update([
            'assigned_to' => $assignee->id,
            'status' => $ticket->status === 'closed' ? 'in_progress' : ($ticket->status === 'open' ? 'in_progress' : $ticket->status),
        ]);

        return $this->truncate('Ticket #'.$ticket->id.' assigned to '.$assignee->name.' (id '.$assignee->id.').');
    }

    /**
     * @return array<string, mixed>
     */
    private function ticketRow(Ticket $ticket): array
    {
        return [
            'id' => (int) $ticket->id,
            'subject' => (string) $ticket->subject,
            'status' => (string) $ticket->status,
            'priority' => (string) $ticket->priority,
            'requester' => (string) ($ticket->user?->name ?? ''),
            'assignee' => (string) ($ticket->assignedTo?->name ?? ''),
            'updated_at' => optional($ticket->updated_at)?->toDateTimeString(),
            'url' => '/ticket/'.$ticket->id,
        ];
    }

    private function listTemplates(int $teamId): string
    {
        $templates = Template::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->orderBy('name')
            ->get(['id', 'name', 'status_id']);

        if ($templates->isEmpty())
        {
            return 'No templates yet. Use create_template to create one.';
        }

        $lines = $templates->map(fn ($t) => sprintf('  - %s (id: %d, status: %s)', $t->name, $t->id, (int) $t->status_id === 1 ? 'active' : 'suspended'))->implode("\n");

        return "Templates:\n".$lines;
    }

    private function createTemplate(int $teamId, int $userId, array $input): string
    {
        $user = User::withoutGlobalScopes()->find($userId);
        $canCreate = $user && ($user->hasRole('admin') || $user->hasRole('root') || $user->can('template.create'));
        if (! $canCreate)
        {
            return 'You do not have permission to create templates.';
        }

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '')
        {
            return 'Template name is required.';
        }

        $aiPrompt = isset($input['ai_prompt']) ? trim((string) $input['ai_prompt']) : null;

        $template = Template::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'name' => $name,
            'status_id' => 1,
            'gjs_data' => null,
        ]);

        $viewUrl = url()->route('template.show-public', $template->getHashedId());
        $editorUrl = url()->route('template.editor', $template->getHashedId());

        $out = "Template created: {$template->name} (id: {$template->id}). View (public link): {$viewUrl} — Editor: {$editorUrl}";
        if ($aiPrompt !== null && $aiPrompt !== '')
        {
            GenerateTemplateHtmlJob::dispatch($aiPrompt, $teamId, '', $template->id);
            $out .= '. AI generation is running in the background; the template will be updated with the generated HTML shortly. You can already open the editor to see or edit it.';
        }

        return $this->truncate($out);
    }

    private function updateTemplateStatus(int $teamId, User $user, array $input): string
    {
        $templateId = (int) ($input['template_id'] ?? 0);
        $status = trim((string) ($input['status'] ?? ''));

        if ($templateId < 1)
        {
            return 'template_id is required.';
        }
        if (! in_array($status, ['active', 'suspended'], true))
        {
            return 'status must be "active" or "suspended".';
        }

        $template = Template::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($templateId);

        if (! $template)
        {
            return "Template with id {$templateId} not found.";
        }

        if (! $user->can('template.edit'))
        {
            return 'You do not have permission to update this template.';
        }

        $template->update(['status_id' => $status === 'active' ? 1 : 0]);

        return $this->truncate("Template \"{$template->name}\" (id: {$template->id}) is now ".$status.'.');
    }

    private function updateTemplate(int $teamId, User $user, array $input): string
    {
        $templateId = (int) ($input['template_id'] ?? 0);
        if ($templateId < 1)
        {
            return 'template_id is required.';
        }

        $template = Template::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($templateId);

        if (! $template)
        {
            return "Template with id {$templateId} not found.";
        }

        if (! $user->can('template.edit'))
        {
            return 'You do not have permission to update this template.';
        }

        $name = isset($input['name']) ? trim((string) $input['name']) : null;
        if ($name === null || $name === '')
        {
            return 'No changes provided. Pass "name" to rename the template.';
        }

        $template->update(['name' => $name]);

        return $this->truncate("Template (id: {$template->id}) renamed to: {$name}. View: ".url()->route('template.show-public', $template->getHashedId()));
    }

    private function listMessages(int $teamId): string
    {
        $messages = Message::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->with(['template:id,name', 'contactCategories:id,name', 'type:id,name'])
            ->orderBy('updated_at', 'desc')
            ->get(['id', 'name', 'type_id', 'template_id', 'status_id']);

        if ($messages->isEmpty())
        {
            return 'No campaign messages yet. Use create_message to create one (you need a template from list_templates first).';
        }

        $lines = $messages->map(function ($m)
        {
            $type = $m->type ? $m->type->name : '?';
            $tpl = $m->template ? $m->template->name : '—';
            $cat = $m->contactCategoriesLabel();
            $sending = (int) $m->status_id === 1 ? 'sending: enabled' : 'sending: paused';

            return sprintf('  - %s (id: %d, channel: %s, template: %s, categories: %s, %s)', $m->name, $m->id, $type, $tpl, $cat, $sending);
        })->implode("\n");

        return "Campaign messages (News):\n".$lines;
    }

    private function createPaidAd(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('create', PaidAdCampaign::class))
        {
            return 'No tienes permiso para crear publicidad.';
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team instanceof Team || ! $team->hasModule('paid_ads'))
        {
            return 'Este equipo no tiene el módulo de publicidad activo.';
        }

        $platforms = $this->adPlatformsFromInput($input['platforms'] ?? '');
        if ($platforms === [])
        {
            return 'Elegí la plataforma: Google Ads, ChatGPT o las dos.';
        }

        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 3)
        {
            return 'El anuncio necesita un nombre.';
        }

        $objective = $this->adObjectiveFromInput((string) ($input['objective'] ?? ''));
        if ($objective === null)
        {
            return 'Elegí el objetivo: tráfico, leads, ventas, reconocimiento, interacción o app.';
        }

        $amount = $input['budget_amount'] ?? null;
        if (! is_numeric($amount) || (float) $amount <= 0)
        {
            return 'Decí el presupuesto, mayor que cero.';
        }

        $budgetType = strtolower(trim((string) ($input['budget_type'] ?? 'daily')));
        if (! in_array($budgetType, ['daily', 'lifetime'], true))
        {
            $budgetType = match (Str::lower(Str::ascii($budgetType)))
            {
                'diario', 'day' => 'daily',
                'total', 'vida' => 'lifetime',
                default => 'daily',
            };
        }

        $currency = strtoupper(trim((string) ($input['currency'] ?? 'EUR')));
        if (! in_array($currency, ['EUR', 'USD', 'ARS'], true))
        {
            return 'La moneda tiene que ser EUR, USD o ARS.';
        }

        $connections = AdPlatformConnection::query()
            ->where('team_id', $teamId)
            ->where('status', AdConnectionStatus::Active->value)
            ->whereIn('platform', $platforms)
            ->get();

        $connected = $connections->map(fn (AdPlatformConnection $connection) => $connection->platform->value)->all();
        $missing = array_values(array_diff($platforms, $connected));
        if ($missing !== [])
        {
            $labels = array_map(
                fn (string $platform) => AdPlatform::tryFrom($platform)?->label() ?? $platform,
                $missing,
            );

            return 'Falta conectar '.implode(' y ', $labels).' en Ads. El anuncio no se creó.';
        }

        $creative = array_filter([
            'headline' => trim((string) ($input['headline'] ?? '')),
            'body' => trim((string) ($input['body'] ?? '')),
            'url' => trim((string) ($input['url'] ?? '')),
        ], fn (string $value) => $value !== '');

        $payload = [
            'name' => $name,
            'objective' => $objective,
            'budget_type' => $budgetType,
            'budget_amount' => round((float) $amount, 2),
            'currency' => $currency,
            'creative' => $creative,
        ];
        foreach (['start_at', 'end_at'] as $when)
        {
            $value = trim((string) ($input[$when] ?? ''));
            if ($value !== '')
            {
                $payload[$when] = $value;
            }
        }

        $campaign = app(\App\Services\PaidAds\PaidAdCampaignApiService::class)->create(
            $team,
            $user->id,
            $payload,
            $connections->pluck('id')->map(fn ($id) => (int) $id)->all(),
            [],
        );

        $labels = $connections
            ->map(fn (AdPlatformConnection $connection) => $connection->platform->label())
            ->implode(' y ');
        $url = rtrim((string) config('services.ads.url'), '/').'/campaigns/'.$campaign->id;

        return 'Anuncio en borrador: '.$campaign->name.' (id: '.$campaign->id.') en '.$labels
            .'. Presupuesto '.$payload['budget_amount'].' '.$currency.' '.($budgetType === 'daily' ? 'diario' : 'total')
            .'. No está publicado. Revisalo en '.$url;
    }

    private function getPaidAdMetrics(int $teamId, User $user, array $input): string
    {
        if (! Gate::forUser($user)->allows('viewAny', PaidAdCampaign::class))
        {
            return 'No tienes permiso para ver las métricas de publicidad.';
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team instanceof Team || ! $team->hasModule('paid_ads'))
        {
            return 'Este equipo no tiene el módulo de publicidad activo.';
        }

        $requested = trim((string) ($input['platforms'] ?? 'all'));
        $platforms = in_array(Str::lower(Str::ascii($requested)), ['', 'all', 'todas', 'todos'], true)
            ? [AdPlatform::GoogleAds->value, AdPlatform::ChatGpt->value]
            : $this->adPlatformsFromInput($requested);
        if ($platforms === [])
        {
            return 'Elegí Google Ads, ChatGPT o las dos.';
        }

        $days = isset($input['days']) ? (int) $input['days'] : 7;
        $days = max(1, min(90, $days));
        $series = app(PaidAdMetricsAggregator::class)->dailySeries($teamId, $platforms, $days);
        $totals = $series['totals'];
        $ctr = $totals['impressions'] > 0
            ? round(($totals['clicks'] / $totals['impressions']) * 100, 1)
            : 0.0;
        $labels = array_map(
            fn (string $platform) => AdPlatform::tryFrom($platform)?->label() ?? $platform,
            $platforms,
        );
        $title = implode(' y ', $labels).' · '.$days.' días';
        $chart = [
            'title' => $title,
            'labels' => $series['labels'],
            'series' => [
                ['name' => 'Clics', 'data' => $series['clicks']],
                ['name' => 'Impresiones', 'data' => $series['impressions']],
            ],
        ];

        return $title.'. Clics: '.$totals['clicks'].'. Impresiones: '.$totals['impressions']
            .'. Gasto: '.number_format($totals['spend'], 2, ',', '.').'. CTR: '.str_replace('.', ',', (string) $ctr).'%.'
            ."\n".AssistantAdsChart::line($chart);
    }

    /**
     * @return list<string>
     */
    private function adPlatformsFromInput(mixed $raw): array
    {
        $parts = is_array($raw) ? $raw : (preg_split('/,|\s+y\s+|\s+and\s+/i', (string) $raw) ?: []);
        $platforms = [];
        foreach ($parts as $part)
        {
            $key = trim(Str::lower(Str::ascii((string) $part)));
            $platform = match (true)
            {
                $key === '' => null,
                str_contains($key, 'chat') => AdPlatform::ChatGpt->value,
                str_contains($key, 'google') || str_contains($key, 'adword') || str_contains($key, 'addword') => AdPlatform::GoogleAds->value,
                $key === 'both' || $key === 'ambas' || $key === 'las dos' || $key === 'los dos' => 'both',
                default => null,
            };
            if ($platform === 'both')
            {
                $platforms[] = AdPlatform::GoogleAds->value;
                $platforms[] = AdPlatform::ChatGpt->value;
            } elseif (is_string($platform))
            {
                $platforms[] = $platform;
            }
        }

        return array_values(array_unique($platforms));
    }

    private function adObjectiveFromInput(string $raw): ?string
    {
        $key = trim(Str::lower(Str::ascii($raw)));

        return match (true)
        {
            $key === '' => null,
            str_contains($key, 'lead') => PaidAdObjective::Leads->value,
            str_contains($key, 'venta') || str_contains($key, 'sale') || str_contains($key, 'conversion') => PaidAdObjective::Sales->value,
            str_contains($key, 'recon') || str_contains($key, 'aware') || str_contains($key, 'marca') => PaidAdObjective::Awareness->value,
            str_contains($key, 'interac') || str_contains($key, 'engage') => PaidAdObjective::Engagement->value,
            str_contains($key, 'app') => PaidAdObjective::AppPromotion->value,
            str_contains($key, 'traf') || $key === 'traffic' => PaidAdObjective::Traffic->value,
            default => PaidAdObjective::tryFrom($key)?->value,
        };
    }

    private function createAssistedNewsletter(int $teamId, User $user, array $input): string
    {
        $canCreate = $user->hasRole('admin') || $user->hasRole('root') || $user->can('message.create');
        if (! $canCreate)
        {
            return 'You do not have permission to create campaign messages.';
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team instanceof Team)
        {
            return 'Team not found.';
        }

        if (! $team->hasModule('mailer'))
        {
            return 'Este equipo no tiene el mailer activo.';
        }

        $goalType = $this->newsletterGoalType((string) ($input['goal_type'] ?? ''));
        if ($goalType === null)
        {
            return 'Elegí el tipo: Newsletter, Lanzamiento, Promoción, Reactivar, Evento, Bienvenida u Otro.';
        }

        $goal = trim((string) ($input['goal'] ?? ''));
        if (mb_strlen($goal) < 10)
        {
            return 'Contá qué tienen que lograr con este News (al menos 10 caracteres).';
        }

        $cta = trim((string) ($input['cta'] ?? ''));
        if (mb_strlen($cta) < 3)
        {
            return 'Decí qué tiene que hacer el lector.';
        }

        $audience = trim((string) ($input['audience'] ?? ''));
        if (mb_strlen($audience) < 10)
        {
            return 'Contá a quién le hablamos (al menos 10 caracteres).';
        }

        $offer = trim((string) ($input['offer'] ?? ''));
        if (mb_strlen($offer) < 10)
        {
            return 'Contá la novedad o la oferta (al menos 10 caracteres).';
        }

        $tone = $this->newsletterTone((string) ($input['tone'] ?? ''));
        if ($tone === null)
        {
            return 'Elegí el tono: Cercano, Profesional, Urgente o Educativo.';
        }

        $categoryResolution = $this->resolveContactCategoryIdsFromInput($teamId, $input);
        if ($categoryResolution['error'] !== null)
        {
            return $categoryResolution['error'];
        }

        $contactStatusName = isset($input['contact_status_name']) ? trim((string) $input['contact_status_name']) : '';
        $contactStatusId = null;
        if ($contactStatusName !== '')
        {
            $contactStatus = ContactStatus::query()->where('name', $contactStatusName)->first()
                ?? ContactStatus::query()->whereRaw('LOWER(name) = ?', [strtolower($contactStatusName)])->first();
            if ($contactStatus === null)
            {
                return "CRM contact status \"{$contactStatusName}\" not found. Use list_contact_statuses for exact names.";
            }
            $contactStatusId = $contactStatus->id;
        }

        $brief = [
            'goal_type' => $goalType,
            'goal' => $goal,
            'cta' => $cta,
            'audience' => $audience,
            'offer' => $offer,
            'tone' => $tone,
        ];
        foreach (['benefits', 'urgency', 'url', 'avoid'] as $optional)
        {
            $value = trim((string) ($input[$optional] ?? ''));
            if ($value !== '')
            {
                $brief[$optional] = $value;
            }
        }

        try
        {
            $generated = app(\App\Services\Mail\MailerNewsGenerationService::class)->generate($team, $brief, true);
        } catch (\RuntimeException $exception)
        {
            return $exception->getMessage() !== ''
                ? $exception->getMessage()
                : 'No se pudo generar el News. Probá de nuevo.';
        }

        $name = trim((string) ($generated['name'] ?? ''));
        $text = trim((string) ($generated['text'] ?? ''));
        $html = trim((string) ($generated['html'] ?? ''));
        if (mb_strlen($name) < 3 || mb_strlen($text) < 3 || $html === '')
        {
            return 'La IA no devolvió un News completo. Probá de nuevo.';
        }
        if (mb_strlen($text) > 255)
        {
            $text = mb_substr($text, 0, 255);
        }

        $send = filter_var($input['send'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'name' => $name,
            'type_id' => 1,
            'contact_status_id' => $contactStatusId,
            'template_id' => null,
            'text' => $text,
            'mail_html' => $html,
            'status_id' => $send ? 1 : 0,
            'show_unsubscribe' => 1,
            'enable_open_tracking' => 1,
            'enable_click_tracking' => 1,
            'min_hours_between_emails' => 48,
        ]);
        $message->syncMessageCategories($categoryResolution['ids']);

        $editUrl = url()->route('message.edit', $message->id);
        $out = 'Newsletter creado: '.$message->name.' (id: '.$message->id.'). Vista previa: '.$text.'. '
            .($send
                ? 'El envío quedó activo.'
                : 'El envío quedó pausado. No se envió.')
            .' Revisalo en: '.$editUrl;

        $suffix = "\n".AssistantCreatedMessageRedirect::SENTINEL_LINE_PREFIX.$message->id;
        $maxMain = max(0, self::MAX_TOOL_RESULT_LENGTH - mb_strlen($suffix));
        if (mb_strlen($out) > $maxMain)
        {
            $out = mb_substr($out, 0, max(0, $maxMain - 20))."\n...(truncated)";
        }

        return $out.$suffix;
    }

    private function newsletterGoalType(string $raw): ?string
    {
        $key = trim(Str::lower(Str::ascii($raw)));

        return match ($key)
        {
            'newsletter', 'novedades' => 'newsletter',
            'launch', 'lanzamiento' => 'launch',
            'promo', 'promocion' => 'promo',
            'reactivate', 'reactivar' => 'reactivate',
            'event', 'evento' => 'event',
            'onboarding', 'bienvenida' => 'onboarding',
            'other', 'otro' => 'other',
            default => null,
        };
    }

    private function newsletterTone(string $raw): ?string
    {
        $key = trim(Str::lower(Str::ascii($raw)));

        return match ($key)
        {
            'close', 'cercano' => 'close',
            'professional', 'profesional' => 'professional',
            'urgent', 'urgente' => 'urgent',
            'educational', 'educativo' => 'educational',
            default => null,
        };
    }

    private function createMessage(int $teamId, User $user, array $input): string
    {
        $canCreate = $user->hasRole('admin') || $user->hasRole('root') || $user->can('message.create');
        if (! $canCreate)
        {
            return 'You do not have permission to create campaign messages.';
        }

        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 3)
        {
            return 'Campaign name is required (at least 3 characters).';
        }

        $templateId = (int) ($input['template_id'] ?? 0);
        if ($templateId < 1)
        {
            return 'template_id is required (use list_templates to get an ID).';
        }

        $template = Template::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($templateId);
        if (! $template)
        {
            return "Template with id {$templateId} not found in this team.";
        }

        $channel = strtolower(trim((string) ($input['channel'] ?? '')));
        if (! in_array($channel, ['email', 'whatsapp'], true))
        {
            return 'channel must be "email" or "whatsapp".';
        }
        $typeId = $channel === 'whatsapp' ? 2 : 1;

        $text = trim((string) ($input['text'] ?? ''));
        if (mb_strlen($text) < 3)
        {
            return 'Alternative text is required (at least 3 characters).';
        }
        if (mb_strlen($text) > 255)
        {
            $text = mb_substr($text, 0, 255);
        }

        $categoryResolution = $this->resolveContactCategoryIdsFromInput($teamId, $input);
        if ($categoryResolution['error'] !== null)
        {
            return $categoryResolution['error'];
        }

        $contactStatusId = null;
        $contactStatusName = isset($input['contact_status_name']) ? trim((string) $input['contact_status_name']) : null;
        if ($contactStatusName !== null && $contactStatusName !== '')
        {
            $contactStatus = ContactStatus::where('name', $contactStatusName)->first();
            if (! $contactStatus)
            {
                $contactStatus = ContactStatus::whereRaw('LOWER(name) = ?', [strtolower($contactStatusName)])->first();
            }
            if ($contactStatus)
            {
                $contactStatusId = $contactStatus->id;
            }
        }

        if ($contactStatusName !== null && $contactStatusName !== '' && $contactStatusId === null)
        {
            return "CRM contact status \"{$contactStatusName}\" not found. Use list_contact_statuses for exact names (Lead, En seguimiento, Conversión, Perdido, Cliente, Finalizado, etc.).";
        }

        $active = ! empty($input['active']);
        $statusId = $active ? 1 : 0;

        $message = Message::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'name' => $name,
            'type_id' => $typeId,
            'contact_status_id' => $contactStatusId,
            'template_id' => $templateId,
            'text' => $text,
            'status_id' => $statusId,
            'show_unsubscribe' => 1,
            'enable_open_tracking' => 1,
            'enable_click_tracking' => 1,
            'min_hours_between_emails' => 48,
        ]);

        $message->syncMessageCategories($categoryResolution['ids']);

        $editUrl = url()->route('message.edit', $message->id);
        $showUrl = url()->route('message.show', $message->id);

        $out = "Campaign message created: {$message->name} (id: {$message->id}). Channel: {$channel}. Template: {$template->name}.";
        if ($categoryResolution['ids'] !== [])
        {
            $message->load('contactCategories');
            $out .= ' Audience: categories "'.$message->contactCategoriesLabel().'".';
        }
        if ($contactStatusId)
        {
            $out .= " Audience filter (CRM contact status): {$contactStatusName}.";
        }
        $out .= ' '.($active
            ? 'Campaign sending is ON (deliveries allowed per schedule/rules).'
            : 'Campaign sending is OFF (no deliveries yet); enable sending in Messages/News when ready.');
        $out .= " Edit: {$editUrl} — View/send: {$showUrl}";

        $suffix = "\n".AssistantCreatedMessageRedirect::SENTINEL_LINE_PREFIX.$message->id;
        $suffixLen = mb_strlen($suffix);
        $maxMain = max(0, self::MAX_TOOL_RESULT_LENGTH - $suffixLen);
        if (mb_strlen($out) > $maxMain)
        {
            $out = mb_substr($out, 0, max(0, $maxMain - 20))."\n...(truncated)";
        }

        return $out.$suffix;
    }

    private function updateMessageStatus(int $teamId, User $user, array $input): string
    {
        $messageId = (int) ($input['message_id'] ?? 0);
        if ($messageId < 1)
        {
            return 'message_id is required (use list_messages to get an ID).';
        }

        $status = strtolower(trim((string) ($input['status'] ?? '')));
        if (! in_array($status, ['active', 'paused'], true))
        {
            return 'status must be "active" or "paused".';
        }

        $message = Message::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($messageId);

        if (! $message)
        {
            return "Campaign message with id {$messageId} not found.";
        }

        $canEdit = $user->hasRole('admin') || $user->hasRole('root') || $user->can('message.edit');
        if (! $canEdit)
        {
            return 'You do not have permission to change this campaign status.';
        }

        $message->update(['status_id' => $status === 'active' ? 1 : 0]);

        $label = $status === 'active' ? 'sending enabled' : 'sending paused (deliveries stopped)';

        return $this->truncate("Campaign \"{$message->name}\" (id: {$message->id}): {$label}.");
    }

    private function updateMessage(int $teamId, User $user, array $input): string
    {
        $messageId = (int) ($input['message_id'] ?? 0);
        if ($messageId < 1)
        {
            return 'message_id is required (use list_messages to get the ID of the campaign to update).';
        }

        $message = Message::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($messageId);

        if (! $message)
        {
            return "Campaign message with id {$messageId} not found.";
        }

        $canEdit = $user->hasRole('admin') || $user->hasRole('root') || $user->can('message.edit');
        if (! $canEdit)
        {
            return 'You do not have permission to update this campaign.';
        }

        $hasDeliveries = $message->deliveries()->exists();
        $updates = [];
        $syncedCategoryIds = null;

        if ($this->wantsContactCategorySync($input))
        {
            if ($hasDeliveries)
            {
                return 'Cannot change audience (category) because this campaign already has deliveries. You can only change campaign sending (enabled vs paused).';
            }
            $categoryResolution = $this->resolveContactCategoryIdsFromInput($teamId, $input);
            if ($categoryResolution['error'] !== null)
            {
                return $categoryResolution['error'];
            }
            $syncedCategoryIds = $categoryResolution['ids'];
        }

        $contactStatusName = isset($input['contact_status_name']) ? trim((string) $input['contact_status_name']) : null;
        if ($contactStatusName !== null && $contactStatusName !== '')
        {
            if ($hasDeliveries)
            {
                return 'Cannot change the CRM contact-status audience filter because this campaign already has deliveries. You can only change campaign sending (enabled vs paused).';
            }
            $contactStatus = ContactStatus::where('name', $contactStatusName)->first()
                ?? ContactStatus::whereRaw('LOWER(name) = ?', [strtolower($contactStatusName)])->first();
            if (! $contactStatus)
            {
                return "CRM contact status \"{$contactStatusName}\" not found. Use list_contact_statuses for exact names.";
            }
            $updates['contact_status_id'] = $contactStatus->id;
        }

        $status = isset($input['status']) ? strtolower(trim((string) $input['status'])) : null;
        if ($status !== null && $status !== '')
        {
            if (! in_array($status, ['active', 'paused'], true))
            {
                return 'status must be "active" (sending on) or "paused" (sending off).';
            }
            $updates['status_id'] = $status === 'active' ? 1 : 0;
        }

        if ($updates === [] && $syncedCategoryIds === null)
        {
            return 'No changes provided. Pass at least one of: category_name, category_names, contact_status_name, status (campaign sending: active or paused).';
        }

        if ($updates !== [])
        {
            $message->update($updates);
        }

        if ($syncedCategoryIds !== null)
        {
            $message->syncMessageCategories($syncedCategoryIds);
        }

        $parts = ['Campaign "'.$message->name.'" (id: '.$message->id.') updated.'];
        if ($syncedCategoryIds !== null)
        {
            $message->load('contactCategories');
            $parts[] = 'Audience: categories "'.$message->contactCategoriesLabel().'".';
        }
        if (isset($updates['contact_status_id']))
        {
            $parts[] = "Audience filter (CRM contact status): {$contactStatusName}.";
        }
        if (isset($updates['status_id']))
        {
            $parts[] = 'Campaign sending: '.(($updates['status_id'] ?? 0) === 1 ? 'enabled.' : 'paused.');
        }
        $parts[] = 'Edit: '.url()->route('message.edit', $message->id).' — View/send: '.url()->route('message.show', $message->id);

        return $this->truncate(implode(' ', $parts));
    }

    private function wantsContactCategorySync(array $input): bool
    {
        return array_key_exists('category_name', $input) || array_key_exists('category_names', $input);
    }

    /**
     * @return array{ids: list<int>, error: ?string}
     */
    private function resolveContactCategoryIdsFromInput(int $teamId, array $input): array
    {
        $names = [];
        if (isset($input['category_names']) && is_array($input['category_names']))
        {
            foreach ($input['category_names'] as $name)
            {
                $trimmed = trim((string) $name);
                if ($trimmed !== '')
                {
                    $names[] = $trimmed;
                }
            }
        }

        $singleName = isset($input['category_name']) ? trim((string) $input['category_name']) : '';
        if ($singleName !== '')
        {
            $names[] = $singleName;
        }

        if ($names === [])
        {
            return ['ids' => [], 'error' => null];
        }

        $ids = [];
        foreach (array_unique($names) as $categoryName)
        {
            $categoryId = $this->resolveContactCategoryByName($teamId, $categoryName);
            if ($categoryId === null)
            {
                return [
                    'ids' => [],
                    'error' => "Contact category \"{$categoryName}\" not found. Use list_contact_categories to see available categories.",
                ];
            }
            $ids[] = $categoryId;
        }

        return ['ids' => array_values(array_unique($ids)), 'error' => null];
    }

    private function resolveContactCategoryByName(int $teamId, string $categoryName): ?int
    {
        $module = Module::where('key', 'contacts')->first();
        if (! $module)
        {
            return null;
        }

        $category = Category::withoutGlobalScopes()
            ->where('module_id', $module->id)
            ->where('team_id', $teamId)
            ->where('name', $categoryName)
            ->first();

        return $category?->id;
    }

    /**
     * @return array{birthday?: string, data?: object}
     */
    private function buildContactOptionalAttributes(array $input): array
    {
        $out = [];

        if (array_key_exists('birthday', $input))
        {
            $birthdayRaw = trim((string) $input['birthday']);
            if ($birthdayRaw !== '')
            {
                try
                {
                    $out['birthday'] = Carbon::parse($birthdayRaw)->format('Y-m-d');
                } catch (\Throwable)
                {
                    // Ignored; caller may validate elsewhere if needed.
                }
            }
        }

        if (array_key_exists('notes', $input))
        {
            $notes = trim((string) $input['notes']);
            if ($notes !== '')
            {
                $out['data'] = (object) ['notes' => $notes];
            }
        }

        return $out;
    }

    private function applyContactOptionalFields(Contact $contact, array $input): void
    {
        $optional = $this->buildContactOptionalAttributes($input);
        if ($optional === [])
        {
            return;
        }

        $updates = [];
        if (isset($optional['birthday']))
        {
            $updates['birthday'] = $optional['birthday'];
        }

        if (isset($optional['data']))
        {
            $data = (array) ($contact->data ?? []);
            $incoming = (array) $optional['data'];
            if (isset($incoming['notes']))
            {
                $data['notes'] = $incoming['notes'];
            }
            $updates['data'] = (object) $data;
        }

        if ($updates !== [])
        {
            $contact->update($updates);
        }
    }

    private function attachContactToCategoryName(Contact $contact, int $teamId, ?string $categoryName): ?int
    {
        if ($categoryName === null || trim($categoryName) === '')
        {
            return null;
        }

        $categoryId = $this->resolveOrCreateContactCategory($teamId, $categoryName);
        if ($categoryId)
        {
            $contact->categories()->syncWithoutDetaching([$categoryId]);
        }

        return $categoryId;
    }

    /**
     * @return \Illuminate\Support\Collection<int, CalendarEvent>
     */
    private function calendarEventsOverlapping(int $teamId, \Carbon\Carbon $start, \Carbon\Carbon $end): \Illuminate\Support\Collection
    {
        return CalendarEvent::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($start, $end)
            {
                $q->whereBetween('start', [$start, $end])
                    ->orWhereBetween('end', [$start, $end])
                    ->orWhere(function ($inner) use ($start, $end)
                    {
                        $inner->where('start', '<=', $start)->where('end', '>=', $end);
                    });
            })
            ->orderBy('start')
            ->get();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, CalendarEvent>  $busy
     */
    private function formatBusyCalendarLines(\Illuminate\Support\Collection $busy): string
    {
        return $busy->map(function (CalendarEvent $event)
        {
            return '- '.$event->title.' ('
                .CalendarEventDateTimeParser::formatWallClock($event->start)
                .' → '
                .CalendarEventDateTimeParser::formatWallClock($event->end).')';
        })->implode("\n");
    }

    private function resolveConversationContactId(int $teamId, array $input): int
    {
        $fromInput = (int) ($input['contact_id'] ?? 0);
        if ($fromInput > 0)
        {
            return $fromInput;
        }

        if ($this->contextContactId !== null && $this->contextContactId > 0)
        {
            return $this->contextContactId;
        }

        if ($this->contextCustomerPhone !== null && $this->contextCustomerPhone !== '')
        {
            $contact = app(UserResolverService::class)
                ->findContactInTeamByPhone($teamId, $this->contextCustomerPhone);

            if ($contact !== null)
            {
                return (int) $contact->id;
            }
        }

        return 0;
    }

    private function assistantMayUpdateContact(User $user, int $teamId, Contact $contact): bool
    {
        if ($this->isWhatsAppInboundCustomer($user, $teamId))
        {
            return true;
        }

        return Gate::forUser($user)->allows('update', $contact);
    }

    private function registerRecentContactId(int $contactId): void
    {
        if ($contactId < 1)
        {
            return;
        }

        if (! in_array($contactId, $this->recentContactIdsInRequest, true))
        {
            $this->recentContactIdsInRequest[] = $contactId;
        }
    }

    /**
     * @return list<int>
     */
    private function normalizeGuestContactIds(array $input): array
    {
        $ids = [];

        if (isset($input['guest_contact_ids']) && is_array($input['guest_contact_ids']))
        {
            $ids = array_merge($ids, $input['guest_contact_ids']);
        }

        if (isset($input['contact_id']) && (int) $input['contact_id'] > 0)
        {
            $ids[] = (int) $input['contact_id'];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function resolveGuestContactIdsForCalendarEvent(int $teamId, array $input, string $title): array
    {
        $ids = $this->normalizeGuestContactIds($input);

        if (isset($input['guest_name']) && is_string($input['guest_name']))
        {
            $ids = array_merge($ids, $this->findContactIdsByGuestName($teamId, $input['guest_name']));
        }

        if (isset($input['guest_names']) && is_array($input['guest_names']))
        {
            foreach ($input['guest_names'] as $guestName)
            {
                if (is_string($guestName))
                {
                    $ids = array_merge($ids, $this->findContactIdsByGuestName($teamId, $guestName));
                }
            }
        }

        $guestFromTitle = $this->extractGuestNameFromEventTitle($title);
        if ($guestFromTitle !== null)
        {
            $ids = array_merge($ids, $this->findContactIdsByGuestName($teamId, $guestFromTitle));
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));

        if ($ids !== [])
        {
            return $ids;
        }

        if (count($this->recentContactIdsInRequest) === 1)
        {
            return [$this->recentContactIdsInRequest[0]];
        }

        if ($this->recentContactIdsInRequest !== [])
        {
            $ids = $this->matchRecentContactsToEventTitle($teamId, $title);
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));
    }

    private function calendarEventExpectsGuest(array $input, string $title): bool
    {
        if (isset($input['guest_name']) && trim((string) $input['guest_name']) !== '')
        {
            return true;
        }

        if ($this->extractGuestNameFromEventTitle($title) !== null)
        {
            return true;
        }

        return $this->recentContactIdsInRequest !== [];
    }

    private function extractGuestNameFromEventTitle(string $title): ?string
    {
        $title = trim($title);
        if ($title === '')
        {
            return null;
        }

        if (preg_match('/\b(?:con|with)\s+(.+)$/iu', $title, $matches))
        {
            $name = trim($matches[1]);

            return $name !== '' ? $name : null;
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private function findContactIdsByGuestName(int $teamId, string $guestName): array
    {
        return app(TeamContactMatcher::class)->findIdsByName($teamId, $guestName);
    }

    /**
     * @return list<int>
     */
    private function matchRecentContactsToEventTitle(int $teamId, string $title): array
    {
        $titleLower = mb_strtolower(trim($title));
        if ($titleLower === '')
        {
            return [];
        }

        $contacts = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('id', $this->recentContactIdsInRequest)
            ->get(['id', 'name', 'surname']);

        $matched = $contacts->filter(function (Contact $contact) use ($titleLower)
        {
            $full = mb_strtolower(trim($contact->name.' '.($contact->surname ?? '')));
            $first = mb_strtolower(trim((string) $contact->name));

            return $full !== '' && (str_contains($titleLower, $full) || ($first !== '' && str_contains($titleLower, $first)));
        })->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return count($matched) === 1 ? $matched : [];
    }

    /**
     * @param  list<int>  $contactIds
     */
    private function syncCalendarEventGuests(CalendarEvent $event, int $teamId, array $contactIds): void
    {
        $validIds = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('id', $contactIds)
            ->pluck('id')
            ->all();

        $event->guests()->sync($validIds);
    }

    private function formatCalendarGuestNames(CalendarEvent $event): string
    {
        if (! $event->relationLoaded('guests'))
        {
            $event->load('guests:id,name,surname');
        }

        return $event->guests
            ->map(fn (Contact $contact): string => trim($contact->name.' '.($contact->surname ?? '')))
            ->filter(fn (string $name): bool => $name !== '')
            ->implode(', ');
    }

    private function resolveOrCreateContactCategory(int $teamId, string $categoryName, ?string $color = null): ?int
    {
        $module = Module::where('key', 'contacts')->first();
        if (! $module)
        {
            return null;
        }

        $normalizedName = mb_strtolower(trim($categoryName));

        $category = Category::withoutGlobalScopes()
            ->where('module_id', $module->id)
            ->where('team_id', $teamId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedName])
            ->first();

        if ($category)
        {
            return $category->id;
        }

        $category = Category::withoutGlobalScopes()->create([
            'name' => trim($categoryName),
            'module_id' => $module->id,
            'team_id' => $teamId,
            'status' => true,
            'color' => $this->categoryColorFromInput($color),
        ]);

        return $category->id;
    }

    private function categoryColorFromInput(?string $color): ?string
    {
        $raw = mb_strtolower(trim((string) $color));
        if ($raw === '')
        {
            return null;
        }

        $named = [
            'azul' => '#6b8cae',
            'verde' => '#1f5c45',
            'amarillo' => '#d4a017',
            'amarilla' => '#d4a017',
        ];

        if (isset($named[$raw]))
        {
            return $named[$raw];
        }

        return \App\Services\WhatsApp\WhatsAppThreadCategoryService::normalizeColor($raw);
    }

    private function teamHasProductsModule(int $teamId): bool
    {
        $team = \App\Models\Team::withoutGlobalScopes()->find($teamId);

        return $team !== null && $team->hasModule('products');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\Product>
     */
    private function whatsAppSellableProductsQuery(int $teamId): \Illuminate\Database\Eloquent\Builder
    {
        return Product::withoutGlobalScope('team')
            ->where('team_id', $teamId)
            ->where('catalog_status', ProductCatalogStatus::Publish);
    }

    private function resolveWhatsAppProduct(int $teamId, array $input): ?Product
    {
        $id = isset($input['product_id']) ? (int) $input['product_id'] : 0;
        if ($id > 0)
        {
            return $this->whatsAppSellableProductsQuery($teamId)->where('id', $id)->first();
        }

        $code = isset($input['product_code']) ? trim((string) $input['product_code']) : '';
        if ($code !== '')
        {
            return $this->whatsAppSellableProductsQuery($teamId)
                ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
                ->first();
        }

        $name = isset($input['product_name']) ? trim((string) $input['product_name']) : '';
        if ($name !== '' && preg_match('/^\d+$/', $name) !== 1)
        {
            return WhatsAppProductRelevanceSearch::find($teamId, $name);
        }

        return $this->lastOfferedWhatsAppProduct($teamId);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    private function rememberLastOfferedProducts(int $teamId, $products): void
    {
        $subject = $this->offeredProductSubject();
        if ($subject === null || $teamId < 1)
        {
            return;
        }

        WhatsAppLastOfferedProduct::rememberIfSingleSubject(
            $subject,
            $teamId,
            $products,
        );
    }

    private function lastOfferedWhatsAppProduct(int $teamId): ?Product
    {
        $subject = $this->offeredProductSubject();
        if ($subject === null)
        {
            return null;
        }

        $id = WhatsAppLastOfferedProduct::idSubject($subject, $teamId);
        if ($id === null)
        {
            return null;
        }

        return $this->whatsAppSellableProductsQuery($teamId)->where('id', $id)->first();
    }

    private function listProductCatalog(int $teamId, array $input): string
    {
        if (! $this->teamHasProductsModule($teamId))
        {
            return 'The products module is not enabled for this team.';
        }

        $module = Module::where('key', 'products')->first();
        if (! $module)
        {
            return 'Products module is not installed.';
        }

        $query = $this->whatsAppSellableProductsQuery($teamId)
            ->with(['category:id,name', 'currency:id,symbol', 'store', 'stores']);

        $categoryFilter = isset($input['category_name']) ? trim((string) $input['category_name']) : '';
        if ($categoryFilter !== '')
        {
            $query->whereHas('category', function ($q) use ($categoryFilter): void
            {
                $q->where('name', 'LIKE', '%'.$categoryFilter.'%');
            });
        }

        $total = (clone $query)->count();
        if ($categoryFilter === '' && $total > 8)
        {
            return $this->listCatalogCategoriesOverview($teamId, $total);
        }

        $products = $query->orderBy('category_id')->orderBy('name')->limit(8)->get();

        if ($products->isEmpty())
        {
            return 'No published shop products found'.($categoryFilter !== '' ? ' for that category filter.' : '.').' Publish products in the shop catalog or adjust the filter.';
        }

        $rows = $products->map(function (Product $product) use ($teamId)
        {
            return [
                'id' => (int) $product->id,
                'code' => (string) ($product->code ?: ''),
                'barcode' => (string) ($product->barcode ?: ''),
                'oem' => (string) ($product->oem ?: ''),
                'name' => (string) $product->name,
                'category' => (string) ($product->category?->name ?? 'Sin categoría'),
                'store' => (string) ($product->store?->name ?? ''),
                'price' => $this->catalogPriceSuffix($product) !== ''
                    ? ltrim($this->catalogPriceSuffix($product), ' —')
                    : '',
                'has_image' => filled($product->image),
                'image_url' => $this->publicProductImageUrl($product),
                'url' => $this->publicCatalogProductUrl($teamId, $product),
            ];
        })->values()->all();

        $products->each(fn (Product $product) => $this->queueProductDisplayImage($product));
        $this->rememberLastOfferedProducts($teamId, $products);
        $footer = [];
        if ($total > $products->count())
        {
            $footer[] = 'Showing '.$products->count().' of '.$total.'. Use search_products or another category_name for the rest.';
        }
        $footer[] = 'To buy: call add_to_whatsapp_cart with product_id (or omit it to use the last single product you showed) and quantity if they said how many. Then suggest *finalizar* to close, *carrito* to review, *quitar* to remove.';
        if ($this->anyCatalogHidesPrice($products))
        {
            $footer[] = $this->hiddenPricesInstruction();
        }

        return $this->structuredToolResult('', ['products' => $rows], implode("\n", $footer));
    }

    private function listCatalogCategoriesOverview(int $teamId, int $total): string
    {
        $rows = $this->whatsAppSellableProductsQuery($teamId)
            ->selectRaw('category_id, COUNT(*) as products_count')
            ->groupBy('category_id')
            ->orderByDesc('products_count')
            ->limit(20)
            ->get();

        $names = Category::query()
            ->whereIn('id', $rows->pluck('category_id')->filter())
            ->pluck('name', 'id');

        $categories = [];
        foreach ($rows as $row)
        {
            $categories[] = [
                'name' => (string) ($names[$row->category_id] ?? 'Sin categoría'),
                'count' => (int) $row->products_count,
            ];
        }

        return $this->structuredToolResult(
            $total.' published shop products. Do not list them all to the customer.'."\n"
            .'Ask what they need, then search_products or list_product_catalog with category_name.',
            ['categories' => $categories],
        );
    }

    private function createShopOrder(int $teamId, User $user, array $input): string
    {
        if (! $this->teamHasProductsModule($teamId))
        {
            return 'The products module is not enabled for this team.';
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team)
        {
            return 'Team not found.';
        }

        $client = trim((string) ($input['client'] ?? ''));
        if ($client !== '')
        {
            return $this->createClientShopOrder($team, $user, $input, $client);
        }

        $lines = $this->shopQuoteLines($input);
        if ($lines === [])
        {
            return 'Each product needs a name.';
        }

        try
        {
            $quote = app(EstimatorProductQuoteService::class)->present($team, [
                'title' => 'Pedido',
                'summary' => '',
                'lines' => $lines,
            ], implode("\n", array_column($lines, 'name')));
            $order = app(ShopBriefOrderService::class)->create(
                $team,
                $quote,
                'whatsapp',
                $this->contextCustomerPhone,
            );
        } catch (\Throwable $exception)
        {
            report($exception);

            return 'Could not create the shop order. Do not say the order exists.';
        }

        $chunks = [
            'Shop order created. Tell the customer the order number and the prices below.',
            'Order number: '.$order->order_number,
        ];
        foreach ($quote['lines'] as $line)
        {
            $label = (string) ($line['name'] ?? '');
            if (($line['matched'] ?? false) && filled($line['unit_price'] ?? null))
            {
                $chunks[] = $label.': '.$line['quantity'].' x '.$line['unit_price'];

                continue;
            }

            $chunks[] = $label.': not in the shop.';
        }
        if (filled($quote['totals']['total'] ?? null))
        {
            $chunks[] = 'Total: '.$quote['totals']['total'];
        }

        return implode("\n", $chunks);
    }

    private function createClientShopOrder(Team $team, User $user, array $input, string $client): string
    {
        $lookup = $this->queryMeansSameContact($client)
            ? ['contact_id' => $this->sameContactId((int) $team->id)]
            : ['query' => $client];
        $contact = $this->resolveContactForTools((int) $team->id, $user, $lookup);
        if (! $contact instanceof Contact)
        {
            return $contact;
        }

        $resolved = [];
        foreach ($this->clientOrderRows($input) as $row)
        {
            $line = $this->resolveClientOrderLine((int) $team->id, $row);
            if (is_string($line))
            {
                return $line;
            }
            $resolved[] = $line;
        }

        if ($resolved === [])
        {
            return 'Each product needs a name.';
        }

        $asQuote = filter_var($input['quote'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $order = app(ShopBriefOrderService::class)->createBlank($team, (int) $contact->id);
        if ($asQuote)
        {
            $order->notes = 'Presupuesto armado desde el asistente.';
            $order->save();
        }
        app(ShopOrderItemsService::class)->sync($order, $resolved);
        $order->refresh();

        $who = trim($contact->name.' '.($contact->surname ?? ''));
        $chunks = [
            ($asQuote ? 'Presupuesto armado para ' : 'Pedido abierto para ').$who.'.',
            'Order number: '.$order->order_number,
        ];
        foreach ($order->metadata['items'] ?? [] as $item)
        {
            if (! is_array($item))
            {
                continue;
            }
            $chunks[] = ($item['name'] ?? 'Producto').': '.($item['quantity'] ?? 1).' x '.($item['unit_price'] ?? 0);
        }
        $chunks[] = 'Total: '.$order->total_amount;

        return implode("\n", $chunks);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{name: string, quantity: float, variant: string}>
     */
    private function clientOrderRows(array $input): array
    {
        $rows = $input['products'] ?? [];
        if (! is_array($rows))
        {
            return [];
        }

        $lines = [];
        foreach ($rows as $row)
        {
            if (! is_array($row))
            {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $quantity = is_numeric($row['quantity'] ?? null) ? (float) $row['quantity'] : 1.0;
            if ($name === '' || $quantity <= 0)
            {
                continue;
            }
            $lines[] = [
                'name' => $name,
                'quantity' => $quantity,
                'variant' => trim((string) ($row['variant'] ?? '')),
            ];
        }

        return $lines;
    }

    /**
     * @param  array{name: string, quantity: float, variant: string}  $row
     * @return array<string, mixed>|string
     */
    private function resolveClientOrderLine(int $teamId, array $row): array|string
    {
        $name = $row['name'];
        $product = Product::withoutGlobalScope('team')
            ->where('team_id', $teamId)
            ->where(function ($query) use ($name): void
            {
                $query->where('name', $name)->orWhere('name', 'like', '%'.$name.'%');
            })
            ->with(['variants.optionValues.option', 'category'])
            ->orderByRaw('case when name = ? then 0 else 1 end', [$name])
            ->first();

        if (! $product instanceof Product)
        {
            return $name.': not in the shop.';
        }

        $quantity = max(1, (int) round($row['quantity']));
        $variants = $product->variants;
        if ($variants->isEmpty())
        {
            return [
                'product_id' => $product->id,
                'name' => $product->name,
                'quantity' => $quantity,
            ];
        }

        $asked = Str::lower(Str::ascii($row['variant']));
        $match = null;
        if ($asked !== '')
        {
            $match = $variants->first(function (ProductVariant $variant) use ($asked): bool
            {
                $label = Str::lower(Str::ascii($variant->optionLabel()));
                $sku = Str::lower(Str::ascii((string) $variant->sku));

                return ($label !== '' && ($label === $asked || str_contains($label, $asked)))
                    || ($sku !== '' && ($sku === $asked || str_contains($sku, $asked)));
            });
            if (! $match instanceof ProductVariant)
            {
                return $product->name.' no tiene la variante "'.$row['variant'].'". Variantes: '.$this->variantChoices($variants).'.';
            }
        } elseif ($variants->count() === 1)
        {
            $match = $variants->first();
        } else
        {
            return $product->name.' tiene variantes. Elegí una: '.$this->variantChoices($variants).'.';
        }

        if (! $match instanceof ProductVariant)
        {
            return $product->name.' tiene variantes. Elegí una: '.$this->variantChoices($variants).'.';
        }

        return [
            'product_id' => $product->id,
            'variant_id' => $match->id,
            'name' => $match->displayName($product->name),
            'quantity' => $quantity,
            'unit_price' => $match->currentSellingPrice(),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ProductVariant>  $variants
     */
    private function variantChoices($variants): string
    {
        return $variants
            ->map(function (ProductVariant $variant): string
            {
                $label = $variant->optionLabel();

                return $label !== '' ? $label : (string) ($variant->sku ?: '#'.$variant->id);
            })
            ->implode(', ');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{name: string, code: string, quantity: float, unit: string, detail: string}>
     */
    private function shopQuoteLines(array $input): array
    {
        $rows = $input['products'] ?? [];
        if (! is_array($rows))
        {
            return [];
        }

        $lines = [];
        foreach ($rows as $row)
        {
            if (! is_array($row))
            {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $quantity = is_numeric($row['quantity'] ?? null) ? (float) $row['quantity'] : 1.0;
            if ($name === '' || $quantity <= 0)
            {
                continue;
            }
            $lines[] = [
                'name' => $name,
                'code' => '',
                'quantity' => $quantity,
                'unit' => 'u',
                'detail' => '',
            ];
        }

        return $lines;
    }

    private function priceShopProducts(int $teamId, array $input): string
    {
        if (! $this->teamHasProductsModule($teamId))
        {
            return 'The products module is not enabled for this team.';
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team)
        {
            return 'Team not found.';
        }

        $rows = $input['products'] ?? [];
        if (! is_array($rows) || $rows === [])
        {
            return 'products is required.';
        }

        $lines = [];
        foreach ($rows as $row)
        {
            if (! is_array($row))
            {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $quantity = is_numeric($row['quantity'] ?? null) ? (float) $row['quantity'] : 1.0;
            if ($name === '' || $quantity <= 0)
            {
                continue;
            }
            $lines[] = [
                'name' => $name,
                'code' => '',
                'quantity' => $quantity,
                'unit' => 'u',
                'detail' => '',
            ];
        }

        if ($lines === [])
        {
            return 'Each product needs a name.';
        }

        try
        {
            $quote = app(EstimatorProductQuoteService::class)->present($team, [
                'title' => 'Presupuesto',
                'summary' => '',
                'lines' => $lines,
            ], implode("\n", array_column($lines, 'name')));
        } catch (\Throwable $exception)
        {
            report($exception);

            return 'Could not look up shop prices.';
        }

        $chunks = [];
        foreach ($quote['lines'] as $line)
        {
            $label = (string) ($line['name'] ?? '');
            if (($line['matched'] ?? false) && filled($line['unit_price'] ?? null))
            {
                $piece = $label.': '.$line['quantity'].' x '.$line['unit_price'];
                if (filled($line['line_total'] ?? null))
                {
                    $piece .= ' = '.$line['line_total'];
                }
                $chunks[] = $piece;

                continue;
            }

            $chunks[] = $label.': not in the shop.';
        }

        if (filled($quote['totals']['total'] ?? null))
        {
            $chunks[] = 'Total: '.$quote['totals']['total'];
        }

        return implode("\n", $chunks);
    }

    private function searchProducts(int $teamId, array $input): string
    {
        if (! $this->teamHasProductsModule($teamId))
        {
            return 'The products module is not enabled for this team.';
        }

        $raw = trim((string) ($input['query'] ?? ''));
        if ($raw === '')
        {
            return 'query is required (product name or code).';
        }

        $ranked = WhatsAppProductRelevanceSearch::search($teamId, $raw, 8);
        $products = $ranked['products'];
        $closest = ! $ranked['all_tokens_matched'];

        if ($products->isEmpty())
        {
            return 'No matching published shop products for: '.$raw.'. Try list_product_catalog or a shorter name.';
        }

        $products->each(fn (Product $product) => $product->loadMissing(['category', 'currency', 'store', 'stores']));

        $rows = $products->map(function (Product $product) use ($teamId)
        {
            $pricePart = $this->catalogPriceSuffix($product);

            return [
                'id' => (int) $product->id,
                'code' => $product->code ? (string) $product->code : '—',
                'barcode' => $product->barcode ? (string) $product->barcode : '',
                'oem' => $product->oem ? (string) $product->oem : '',
                'name' => (string) $product->name,
                'category' => (string) ($product->category->name ?? '—'),
                'price' => $pricePart !== '' ? ltrim($pricePart, ' —') : '',
                'has_image' => filled($product->image),
                'image_url' => $this->publicProductImageUrl($product),
                'url' => $this->publicCatalogProductUrl($teamId, $product),
            ];
        })->values()->all();

        $products->each(fn (Product $product) => $this->queueProductDisplayImage($product));
        $this->rememberLastOfferedProducts($teamId, $products);

        $heading = $closest
            ? 'No exact match for "'.$raw.'". Closest published products:'
            : 'Matches:';

        $footer = $this->anyCatalogHidesPrice($products) ? $this->hiddenPricesInstruction() : '';

        return $this->structuredToolResult($heading, ['products' => $rows], $footer);
    }

    /**
     * CMS post types the assistant can read/manage.
     *
     * @return list<string>
     */
    private function cmsContentTypes(): array
    {
        return ['post', 'page'];
    }

    private function cmsTypeLabel(string $type): string
    {
        return $type === 'page' ? 'página' : 'entrada';
    }

    private function cmsStatusLabel(string $status): string
    {
        return match ($status)
        {
            Post::STATUS_PUBLISH => 'publicada',
            Post::STATUS_DRAFT => 'borrador',
            Post::STATUS_PENDING => 'pendiente',
            Post::STATUS_PRIVATE => 'privada',
            Post::STATUS_FUTURE => 'programada',
            default => $status,
        };
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function searchTeamKnowledge(int $teamId, User $user, array $input): string
    {
        $retrieve = app(\App\Services\Knowledge\KnowledgeRetrieveService::class);
        if (! $retrieve->ragEnabled())
        {
            return 'Team knowledge search is disabled.';
        }

        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '')
        {
            return 'Provide a query to search team knowledge.';
        }

        $limit = isset($input['limit']) ? (int) $input['limit'] : null;
        $hits = $retrieve->search($teamId, $query, $user, $limit);

        return $retrieve->formatSearchResults($hits);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function listCmsContent(int $teamId, User $user, array $input): string
    {
        $type = strtolower(trim((string) ($input['type'] ?? '')));
        $search = trim((string) ($input['search'] ?? ''));
        $status = strtolower(trim((string) ($input['status'] ?? '')));
        $limit = max(1, min((int) ($input['limit'] ?? 10), 25));

        $query = Post::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('post_type', $this->cmsContentTypes());

        if (in_array($type, $this->cmsContentTypes(), true))
        {
            $query->where('post_type', $type);
        }

        $manageableStatuses = [Post::STATUS_PUBLISH, Post::STATUS_DRAFT, Post::STATUS_PENDING, Post::STATUS_PRIVATE, Post::STATUS_FUTURE];
        if ($this->canManageCmsContent($user, $teamId))
        {
            if (in_array($status, $manageableStatuses, true))
            {
                $query->where('post_status', $status);
            }
        } else
        {
            $query->where('post_status', Post::STATUS_PUBLISH);
        }

        if ($search !== '')
        {
            $query->where(function ($q) use ($search): void
            {
                $q->where('post_title', 'LIKE', '%'.$search.'%')
                    ->orWhere('post_content', 'LIKE', '%'.$search.'%');
            });
        }

        $items = $query->orderByDesc('post_modified')->limit($limit)->get();

        if ($items->isEmpty())
        {
            $message = 'No se encontró contenido del CMS'.($search !== '' ? ' para: '.$search : '');
            if (in_array($type, $this->cmsContentTypes(), true))
            {
                $otherType = $type === 'page' ? 'post' : 'page';
                $otherQuery = Post::withoutGlobalScopes()
                    ->where('team_id', $teamId)
                    ->where('post_type', $otherType);
                if (! $this->canManageCmsContent($user, $teamId))
                {
                    $otherQuery->where('post_status', Post::STATUS_PUBLISH);
                }
                $otherCount = $otherQuery->count();
                if ($otherCount > 0)
                {
                    $message .= sprintf(
                        '. Hay %d %s publicadas; probá list_cms_content con type=%s.',
                        $otherCount,
                        $otherType === 'page' ? 'páginas' : 'entradas',
                        $otherType,
                    );
                }
            }

            return $message.'.';
        }

        $lines = $items->map(fn (Post $p) => sprintf(
            'id %d | %s | %s | estado: %s | slug: %s',
            $p->id,
            $this->cmsTypeLabel($p->post_type),
            $p->post_title ?: '(sin título)',
            $this->cmsStatusLabel((string) $p->post_status),
            $p->post_name ?: '—',
        ))->implode("\n");

        return $this->truncate("Contenido del CMS:\n".$lines."\n\nUsá get_cms_content con id o slug para leer el cuerpo completo.");
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function getCmsContent(int $teamId, User $user, array $input): string
    {
        $id = (int) ($input['id'] ?? 0);
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($id === 0 && $slug === '')
        {
            return 'Indicá id o slug.';
        }

        $query = Post::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('post_type', $this->cmsContentTypes())
            ->with(['termTaxonomies.term']);

        if ($id > 0)
        {
            $query->where('id', $id);
        } else
        {
            $query->where('post_name', $slug);
        }

        $post = $query->first();
        if (! $post)
        {
            return 'No se encontró el contenido.';
        }

        if ($post->post_status !== Post::STATUS_PUBLISH && ! $this->canManageCmsContent($user, $teamId))
        {
            return 'No se encontró el contenido.';
        }

        $categories = $post->termTaxonomies
            ->map(fn ($tt) => $tt->term?->name)
            ->filter()
            ->implode(', ');
        $body = trim(strip_tags((string) $post->post_content));

        $out = [
            'id: '.$post->id,
            'tipo: '.$this->cmsTypeLabel((string) $post->post_type),
            'título: '.($post->post_title ?: '(sin título)'),
            'estado: '.$this->cmsStatusLabel((string) $post->post_status),
            'slug: '.($post->post_name ?: '—'),
            'categorías: '.($categories !== '' ? $categories : '—'),
            'extracto: '.(trim((string) $post->post_excerpt) ?: '—'),
            'contenido: '.$body,
        ];

        return $this->truncate(implode("\n", $out));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function createCmsContent(int $teamId, User $user, array $input): string
    {
        $type = strtolower(trim((string) ($input['type'] ?? 'post')));
        if (! in_array($type, $this->cmsContentTypes(), true))
        {
            $type = 'post';
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '')
        {
            return 'El título es obligatorio.';
        }

        $status = strtolower(trim((string) ($input['status'] ?? Post::STATUS_DRAFT)));
        if (! in_array($status, [Post::STATUS_PUBLISH, Post::STATUS_DRAFT], true))
        {
            $status = Post::STATUS_DRAFT;
        }

        $slug = trim((string) ($input['slug'] ?? ''));

        $post = new Post;
        $post->team_id = $teamId;
        $post->post_type = $type;
        $post->post_title = $title;
        $post->post_content = (string) ($input['content'] ?? '');
        $post->post_excerpt = trim(strip_tags((string) ($input['excerpt'] ?? '')));
        $post->post_status = $status;
        $post->post_author = $user->id;
        $post->post_name = $slug !== '' ? Str::slug($slug) : Str::slug($title);
        $post->save();

        return $this->truncate(sprintf(
            'Se creó la %s id %d "%s" (estado: %s, slug: %s).',
            $this->cmsTypeLabel($type),
            $post->id,
            $post->post_title,
            $this->cmsStatusLabel((string) $post->post_status),
            $post->post_name,
        ));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function updateCmsContent(int $teamId, array $input): string
    {
        $id = (int) ($input['id'] ?? 0);
        if ($id === 0)
        {
            return 'El id es obligatorio.';
        }

        $post = Post::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('post_type', $this->cmsContentTypes())
            ->find($id);
        if (! $post)
        {
            return 'No se encontró el contenido.';
        }

        if (array_key_exists('title', $input))
        {
            $post->post_title = trim((string) $input['title']);
        }
        if (array_key_exists('content', $input))
        {
            $post->post_content = (string) $input['content'];
        }
        if (array_key_exists('excerpt', $input))
        {
            $post->post_excerpt = trim(strip_tags((string) $input['excerpt']));
        }
        if (! empty($input['slug']))
        {
            $post->post_name = Str::slug((string) $input['slug']);
        }
        $post->save();

        return $this->truncate(sprintf('Se actualizó la %s id %d "%s".', $this->cmsTypeLabel((string) $post->post_type), $post->id, $post->post_title));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function setCmsContentStatus(int $teamId, array $input): string
    {
        $id = (int) ($input['id'] ?? 0);
        $status = strtolower(trim((string) ($input['status'] ?? '')));
        if ($id === 0)
        {
            return 'El id es obligatorio.';
        }
        if (! in_array($status, [Post::STATUS_PUBLISH, Post::STATUS_DRAFT], true))
        {
            return 'El estado debe ser publish (publicada) o draft (borrador).';
        }

        $post = Post::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('post_type', $this->cmsContentTypes())
            ->find($id);
        if (! $post)
        {
            return 'No se encontró el contenido.';
        }

        $post->post_status = $status;
        $post->save();

        $estado = $status === Post::STATUS_PUBLISH ? 'publicada' : 'en borrador';

        return sprintf('La %s id %d ahora está %s.', $this->cmsTypeLabel((string) $post->post_type), $post->id, $estado);
    }

    private function canManageCmsContent(User $user, int $teamId): bool
    {
        $this->toolAuthorization->prepareTeamContext($user, $teamId);

        return Gate::forUser($user)->allows('viewAny', Post::class);
    }

    private function viewWhatsAppCart(int $teamId): string
    {
        if (! $this->teamHasProductsModule($teamId))
        {
            return 'The products module is not enabled for this team.';
        }

        $carts = app(ShoppingCartService::class);
        $cart = $this->customerCart($teamId);
        if ($cart === null)
        {
            return 'Cannot read a WhatsApp cart: no customer phone in this session. If this is the team/admin assistant, ask which client owns the cart — never invent the operator\'s cart. If this is inbound WhatsApp the phone should already be set — retry view_whatsapp_cart.';
        }

        $cartItems = $carts->lines($cart);

        if ($cartItems->isEmpty())
        {
            return 'The WhatsApp cart is empty. Tell them that in one sentence and offer to add with add_to_whatsapp_cart. Do not give another phone number.';
        }

        $productIds = $cartItems->pluck('id')->map(fn ($id): int => (int) $id)->filter()->unique()->values();
        $products = $this->whatsAppSellableProductsQuery($teamId)
            ->with(['store', 'stores'])
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');
        $hidePrices = $products->contains(fn (Product $product): bool => ! $product->catalogShowsPrice());

        $lines = ['WhatsApp cart for this customer:'];
        foreach ($cartItems as $item)
        {
            if ($hidePrices)
            {
                $lines[] = sprintf('- %s x%d', $item->name, (int) $item->quantity);

                continue;
            }

            $lines[] = sprintf(
                '- %s x%d at $%s (line $%s)',
                $item->name,
                (int) $item->quantity,
                number_format((float) $item->price, 2),
                number_format((float) $item->price * (int) $item->quantity, 2),
            );
        }
        if (! $hidePrices)
        {
            $lines[] = 'Total: $'.number_format((float) $cartItems->sum(fn (object $item): float => (float) $item->price * (int) $item->quantity), 2).'.';
        }
        $lines[] = 'Relay this cart in plain language. Then offer *finalizar* to create the order. Do not give another phone number.';
        if ($hidePrices)
        {
            $lines[] = $this->hiddenPricesInstruction();
        }

        return $this->truncate(implode("\n", $lines));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function sendProductImage(int $teamId, array $input): string
    {
        if (! $this->teamHasProductsModule($teamId))
        {
            return 'The products module is not enabled for this team.';
        }

        if ($this->contextCustomerPhone === null || $this->contextCustomerPhone === '')
        {
            return 'Cannot send a product image: no customer phone in this session. If this is the team/admin assistant, ask which client WhatsApp should receive it. Do not invent a photo.';
        }

        $product = $this->resolveWhatsAppProduct($teamId, $input);
        if (! $product)
        {
            return 'Product not found or not available. Use the last product you showed (omit identifiers) or pass product_id / product_code / product_name.';
        }

        $image = trim((string) ($product->image ?? ''));
        if ($image === '')
        {
            return 'This product has no catalog image. Tell the customer you do not have a photo. Do not invent one or send another product\'s image.';
        }

        $mediaPath = app(ProductImageService::class)->whatsAppPath($image);
        if ($mediaPath === null)
        {
            return 'This product has an image URL but the file is not available to send. Tell the customer you cannot send the photo right now. Do not invent one.';
        }

        $gateway = $this->resolveWhatsAppGatewayForToolSend();
        if (! $gateway->isConfigured())
        {
            return 'WhatsApp is not configured for this team. Do not say the photo was sent.';
        }

        if (! $gateway->sendMedia($this->contextCustomerPhone, $mediaPath, (string) $product->name))
        {
            return 'Could not send the product image over WhatsApp. Tell the customer you cannot send the photo right now. Do not invent one.';
        }

        WhatsAppLastOfferedProduct::remember($this->contextCustomerPhone, $teamId, (int) $product->id);

        return $this->truncate('Product image sent to this WhatsApp chat: '.$product->name.' (id '.$product->id.'). Confirm briefly that you sent the photo. Do not attach a URL.');
    }

    private function addToWhatsAppCart(int $teamId, array $input): string
    {
        if (! $this->teamHasProductsModule($teamId))
        {
            return 'The products module is not enabled for this team.';
        }

        $carts = app(ShoppingCartService::class);
        $cart = $this->customerCart($teamId);
        if ($cart === null)
        {
            return 'Cannot attach to a WhatsApp cart: no customer phone in this session. If this is the team/admin assistant, ask which client (contact or WhatsApp) owns the cart — never say you added items to the operator\'s cart. If this is inbound WhatsApp the phone should already be set — retry add_to_whatsapp_cart. Do not invent another phone number.';
        }

        $product = $this->resolveWhatsAppProduct($teamId, $input);
        if (! $product)
        {
            return 'Product not found or not available on WhatsApp. Use the last product you showed (omit identifiers) or pass product_id / product_code / product_name.';
        }

        $product->loadMissing(['category', 'currency', 'store', 'stores']);

        $quantity = isset($input['quantity']) ? max(1, (int) $input['quantity']) : 0;
        if ($quantity < 1)
        {
            $nameAsQty = trim((string) ($input['product_name'] ?? ''));
            $quantity = preg_match('/^\d+$/', $nameAsQty) === 1
                ? max(1, (int) $nameAsQty)
                : 1;
        }

        $line = $carts->addProduct($cart, $product, $quantity);
        $newQty = (int) $line->quantity;

        $symbol = $product->currency?->symbol ?? '$';
        $total = $carts->total($cart);

        $this->queueProductDisplayImage($product);
        $subject = $this->offeredProductSubject();
        if ($subject !== null)
        {
            WhatsAppLastOfferedProduct::rememberSubject($subject, $teamId, (int) $product->id);
        }

        $msg = "Added to WhatsApp cart for this customer: {$product->name} (id {$product->id}) x{$newQty}";
        if ($product->catalogShowsPrice())
        {
            $msg .= ' at '.$symbol.number_format($product->currentSellingPrice(), 2);
            $msg .= '. Cart total: '.$symbol.number_format($total, 2).'. ';
            $msg .= 'Confirm what you added in plain language (name, quantity, price). Then offer *finalizar* to close the order; mention *carrito* or *quitar* only if useful.';
        } else
        {
            $msg .= '. ';
            $msg .= $this->hiddenPricesInstruction().' Confirm name and quantity only. Then offer *finalizar* to close the order; mention *carrito* or *quitar* only if useful.';
        }

        return $this->truncate($msg);
    }

    private function confirmWhatsAppOrder(int $teamId, array $input): string
    {
        if (! $this->teamHasProductsModule($teamId))
        {
            return 'The products module is not enabled for this team.';
        }

        $cart = $this->customerCart($teamId);
        if ($cart === null)
        {
            return 'Cannot confirm an order: no customer phone in this session. If this is the team/admin assistant, ask which client owns the order — never say the operator\'s order was confirmed. If this is the web assistant with a recipient picker, select the WhatsApp customer first.';
        }

        try
        {
            $order = $this->confirmResolvedCart(
                $teamId,
                $cart,
                isset($input['fulfillment_type']) ? (string) $input['fulfillment_type'] : null,
                isset($input['payment_method']) ? (string) $input['payment_method'] : null,
            );
        } catch (InvalidArgumentException $e)
        {
            if (str_contains($e->getMessage(), 'empty'))
            {
                return 'The WhatsApp cart is empty. Do not say the order is confirmed. Offer to add products with add_to_whatsapp_cart.';
            }

            return 'Could not create the order: '.$e->getMessage().' Do not say the order is confirmed.';
        }

        $order->loadMissing('store');
        $hidePrices = ! ShopCustomerPrices::orderShows($order);

        $chosenFulfillment = $order->metadata['checkout_offered']['chosen_fulfillment_label']
            ?? $order->metadata['checkout_offered']['chosen_fulfillment']
            ?? null;
        $chosenPayment = $order->metadata['checkout_offered']['chosen_payment_label']
            ?? $order->metadata['checkout_offered']['chosen_payment']
            ?? null;
        $storeName = $order->metadata['checkout_offered']['store_name'] ?? null;

        $lines = [
            'Order created. Tell the customer it is confirmed and give them this number.',
            'Order number: '.$order->order_number,
        ];
        if (! $hidePrices)
        {
            $lines[] = 'Total: '.number_format((float) $order->total_amount, 2);
        }
        if (is_string($storeName) && $storeName !== '')
        {
            $lines[] = 'Store: '.$storeName;
        }
        if (is_string($chosenFulfillment) && $chosenFulfillment !== '')
        {
            $lines[] = 'Fulfillment: '.$chosenFulfillment;
        }
        if (is_string($chosenPayment) && $chosenPayment !== '')
        {
            $lines[] = 'Payment: '.$chosenPayment;
        }
        $lines[] = 'The cart is now empty. Mention the order number. Do not invent extra confirmation steps.';
        if ($hidePrices)
        {
            $lines[] = $this->hiddenPricesInstruction();
        }

        return $this->truncate(implode("\n", $lines));
    }

    private function customerCart(int $teamId): ?ShoppingCart
    {
        return app(ShoppingCartService::class)->resolveCustomerCart(
            $teamId,
            $this->contextContactId,
            $this->contextCustomerPhone,
            $this->contextGuestCartKey,
        );
    }

    private function offeredProductSubject(): ?string
    {
        if ($this->contextCustomerPhone !== null && $this->contextCustomerPhone !== '')
        {
            return $this->contextCustomerPhone;
        }

        if ($this->contextContactId !== null && $this->contextContactId > 0)
        {
            return 'contact:'.$this->contextContactId;
        }

        if ($this->contextGuestCartKey !== null && $this->contextGuestCartKey !== '')
        {
            return 'guest:'.$this->contextGuestCartKey;
        }

        return null;
    }

    private function confirmResolvedCart(int $teamId, ShoppingCart $cart, ?string $fulfillmentType, ?string $paymentMethod): Order
    {
        $checkout = app(WhatsAppCheckoutOrderService::class);
        if ($cart->channel === ShoppingCartChannel::WhatsApp && $this->contextCustomerPhone)
        {
            return $checkout->confirmAndClearCart(
                $teamId,
                $this->contextCustomerPhone,
                $fulfillmentType,
                $paymentMethod,
            );
        }

        $carts = app(ShoppingCartService::class);
        $items = $carts->lines($cart);
        if ($items->isEmpty())
        {
            throw new InvalidArgumentException('The cart is empty.');
        }

        $order = $checkout->createFromCartLines(
            teamId: $teamId,
            cartItems: $items,
            cartTotal: $carts->total($cart),
            source: 'customer',
            phoneDigits: $this->contextCustomerPhone,
            notes: 'Pedido realizado desde el chat',
            orderNumberPrefix: 'WEB-',
        );
        if ($order->contact_id === null && $this->contextContactId)
        {
            $order->contact_id = $this->contextContactId;
            $order->save();
        }
        $carts->clear($cart);

        return $order;
    }

    private function getStoreInfo(int $teamId): string
    {
        $stores = Store::withoutGlobalScope('team')
            ->where('team_id', $teamId)
            ->where('status', true)
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get();

        if ($stores->isEmpty())
        {
            return 'No stores are configured for this team. Do not invent hours, payment methods, delivery options, address, or notes. Say you do not have the branch profile loaded.';
        }

        $blocks = $stores->map(fn (Store $store): string => $store->toAssistantText())->implode("\n\n");

        return $this->truncate($blocks."\n\nAnswer the customer from this store data. Do not say you lack hours, payments, or delivery. Do not send them to another channel for these facts.");
    }

    private function publicCatalogProductUrl(int $teamId, Product $product): ?string
    {
        $team = (int) $product->team_id === $teamId
            ? Team::withoutGlobalScopes()->find($teamId)
            : Team::withoutGlobalScopes()->find($product->team_id);

        $code = trim((string) ($product->code ?: $product->defaultVariant()?->sku ?: ''));

        return $team?->publicCatalogProductUrl($code !== '' ? $code : null);
    }

    private function publicProductImageUrl(Product $product): ?string
    {
        $media = app(ProductImageService::class)->whatsAppPath($product->image);
        if ($media === null || $media === '')
        {
            return null;
        }

        if (preg_match('#^https?://#i', $media) === 1)
        {
            return $media;
        }

        return url($media);
    }

    private function queueProductDisplayImage(Product $product): void
    {
        $url = $this->publicProductImageUrl($product);
        if ($url === null)
        {
            return;
        }

        foreach ($this->displayMediaAttachments as $existing)
        {
            if (($existing['url'] ?? '') === $url)
            {
                return;
            }
        }

        if (count($this->displayMediaAttachments) >= 6)
        {
            return;
        }

        $this->displayMediaAttachments[] = [
            'url' => $url,
            'name' => trim((string) $product->name) !== '' ? (string) $product->name : 'Producto',
            'content_type' => 'image/jpeg',
            'size' => null,
        ];
    }

    private function catalogPriceSuffix(Product $product): string
    {
        if (! $product->catalogShowsPrice())
        {
            return '';
        }

        $symbol = $product->currency?->symbol ?? '$';

        return ' — '.$symbol.number_format($product->currentSellingPrice(), 2);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    private function anyCatalogHidesPrice($products): bool
    {
        return $products->contains(fn (Product $product): bool => ! $product->catalogShowsPrice());
    }

    private function hiddenPricesInstruction(): string
    {
        return 'This store hides catalog prices. Do not mention prices, amounts, or currency to the customer.';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function structuredToolResult(string $intro, array $payload, string $footer = ''): string
    {
        $encoded = ToonPayloadService::encode($payload);
        $this->toonMetrics = ToonPayloadService::merge($this->toonMetrics, $encoded);

        $parts = array_filter([$intro, $encoded['text'], $footer], fn (string $part): bool => trim($part) !== '');

        return $this->truncate(implode("\n", $parts));
    }

    private function truncate(string $s): string
    {
        if (mb_strlen($s) <= self::MAX_TOOL_RESULT_LENGTH)
        {
            return $s;
        }

        return mb_substr($s, 0, self::MAX_TOOL_RESULT_LENGTH - 20)."\n...(truncated)";
    }
}
