<?php

namespace App\Services;

use App\Enums\AutomationKind;
use App\Models\Automation;
use App\Models\Contact;
use App\Models\Module;
use App\Models\Prompt;
use App\Models\Team;
use App\Support\PublicStorageUrl;
use Illuminate\Support\Str;
use InvalidArgumentException;

class TeamSiteAssistantPromptService
{
    public const SETTING_KEY = 'assistant_default_prompt_key';

    public const OFF_KEY = '__off__';

    public const FORCE_OFF_KEY = '__off_all__';

    public const EMBED_SLUG = 'asistente-web';

    public const RECOMMENDED_SECTION_KEY = 'citas_y_ventas';

    public const WIDGET_SCRIPT = '/js/cms8-widgets.js';

    public const WIDGET_GLOBAL = 'CMS8_WIDGETS_API_BASE';

    public const WIDGET_PROMPT_KEY = 'CMS8_SITE_PROMPT_KEY';

    public const WIDGET_DATA_ATTR = 'data-cms8-widget';

    /**
     * @return list<array{key: string, label: string, section_label: string, prompt_instruction: string, custom: bool, audience: 'customer'|'team', audience_label: string, audience_rank: int}>
     */
    public function promptOptions(Team $team): array
    {
        $catalog = app(AssistantPromptCatalog::class);
        $hiddenSections = $this->ownBrandSectionKeys();
        $prompts = Prompt::forTeam((int) $team->id)
            ->active()
            ->with('module')
            ->orderBy('order')
            ->orderBy('section_label')
            ->get();

        $options = [];
        foreach ($prompts as $prompt)
        {
            if (in_array((string) $prompt->section_key, $hiddenSections, true))
            {
                continue;
            }

            $key = $this->routingKeyFor($prompt);
            $audience = $catalog->audienceFor($key, (string) $prompt->section_key);
            $options[] = [
                'key' => $key,
                'label' => $prompt->section_label.' ('.$key.')',
                'section_label' => (string) $prompt->section_label,
                'prompt_instruction' => (string) $prompt->prompt_instruction,
                'custom' => ! $catalog->isSystemDefault($key, (string) $prompt->section_key),
                'audience' => $audience,
                'audience_label' => $catalog->audienceLabel($audience),
                'audience_rank' => $catalog->audienceRank($key, (string) $prompt->section_key),
            ];
        }

        return $options;
    }

    public function selectedRoutingKey(Team $team): ?string
    {
        $key = trim((string) $team->getSetting(self::SETTING_KEY, ''));

        return $key !== '' ? $key : null;
    }

    public static function isReservedOffKey(?string $key): bool
    {
        return $key === self::OFF_KEY || $key === self::FORCE_OFF_KEY;
    }

    /**
     * Team default for chats on Automático (no pinned prompt): stay silent.
     * A contact can still pin a prompt and get replies.
     */
    public function isSilentDefault(Team $team): bool
    {
        return $this->selectedRoutingKey($team) === self::OFF_KEY;
    }

    /**
     * Pause inbound replies for every chat, including contacts that already have a prompt.
     * Pins stay stored so they resume when the team leaves this mode.
     */
    public function isForceSilent(Team $team): bool
    {
        return $this->selectedRoutingKey($team) === self::FORCE_OFF_KEY;
    }

    public function allowsPublicEmbedReply(Team $team, ?int $contactId = null, ?string $sessionPromptKey = null): bool
    {
        if ($this->isForceSilent($team))
        {
            return false;
        }

        $sessionKey = $sessionPromptKey !== null ? trim($sessionPromptKey) : '';
        if ($sessionKey !== '' && self::isReservedOffKey($sessionKey))
        {
            return false;
        }

        $contact = null;
        if ($contactId !== null && $contactId > 0)
        {
            $contact = Contact::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->find($contactId);
            if ($contact && ! $contact->allowsInboundChatAssistant())
            {
                return false;
            }
        }

        if (! $this->isSilentDefault($team))
        {
            return true;
        }

        if ($sessionKey !== '')
        {
            return true;
        }

        return $contact !== null && $contact->inboundChatAssistantPromptKey() !== null;
    }

    public function resolvedRoutingKey(Team $team): ?string
    {
        $key = $this->selectedRoutingKey($team);
        if ($key === null || self::isReservedOffKey($key))
        {
            return null;
        }

        $prompt = Prompt::findByRoutingKey($key, (int) $team->id);
        if (! $prompt || ! $prompt->is_active || $prompt->isGeneralRouter())
        {
            return null;
        }

        return $key;
    }

    public function select(Team $team, ?string $routingKey): void
    {
        $key = $routingKey !== null ? trim($routingKey) : '';

        if ($key === '' || self::isReservedOffKey($key))
        {
            $team->setSetting(self::SETTING_KEY, $key, [
                'group' => 'chat',
                'type' => 'text',
                'is_encrypted' => false,
            ]);
            $this->syncEmbedAutomation($team, null);
            app(AssistantAutomationRunner::class)->releaseAwaitingSessionsForTeam((int) $team->id);

            return;
        }

        $prompt = Prompt::findByRoutingKey($key, (int) $team->id);
        if ((! $prompt || ! $prompt->is_active) && app(AssistantPromptCatalog::class)->find($key))
        {
            $key = app(AssistantPromptCatalog::class)->ensureOnTeam($team, $key);
            $prompt = Prompt::findByRoutingKey($key, (int) $team->id);
        }
        if (! $prompt || ! $prompt->is_active)
        {
            throw new InvalidArgumentException(__('team_settings.site_assistant.invalid_prompt'));
        }

        $resolvedKey = $this->routingKeyFor($prompt);
        $team->setSetting(self::SETTING_KEY, $resolvedKey, [
            'group' => 'chat',
            'type' => 'text',
            'is_encrypted' => false,
        ]);
        $this->syncEmbedAutomation($team, $resolvedKey);
        app(AssistantAutomationRunner::class)->releaseAwaitingSessionsForTeam((int) $team->id);
    }

    public function create(Team $team, string $label, string $instruction): Prompt
    {
        $module = $this->resolveModule();
        if (! $module)
        {
            throw new InvalidArgumentException(__('team_settings.site_assistant.missing_module'));
        }

        $sectionKey = $this->uniqueSectionKey($team, $label);

        return Prompt::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'section_key' => $sectionKey,
            'section_label' => trim($label),
            'prompt_instruction' => trim($instruction),
            'helper_text' => __('team_settings.site_assistant.helper_text'),
            'is_active' => true,
            'order' => 10,
        ]);
    }

    public function updateContent(Team $team, string $routingKey, string $label, string $instruction): Prompt
    {
        $prompt = Prompt::findByRoutingKey(trim($routingKey), (int) $team->id);
        if (! $prompt || ! $prompt->is_active)
        {
            throw new InvalidArgumentException(__('team_settings.site_assistant.invalid_prompt'));
        }

        $prompt->section_label = trim($label);
        $prompt->prompt_instruction = trim($instruction);
        $prompt->save();

        return $prompt;
    }

    public function deleteOwned(Team $team, string $routingKey): void
    {
        $key = trim($routingKey);
        if ($key === '' || self::isReservedOffKey($key))
        {
            throw new InvalidArgumentException(__('team_settings.site_assistant.invalid_prompt'));
        }

        $prompt = Prompt::findByRoutingKey($key, (int) $team->id);
        if (! $prompt || ! $prompt->is_active)
        {
            throw new InvalidArgumentException(__('team_settings.site_assistant.invalid_prompt'));
        }

        $resolvedKey = $this->routingKeyFor($prompt);
        if (app(AssistantPromptCatalog::class)->isSystemDefault($resolvedKey, (string) $prompt->section_key))
        {
            throw new InvalidArgumentException(__('team_settings.site_assistant.cannot_delete'));
        }

        $selected = $this->selectedRoutingKey($team);
        $wasSelected = $selected === $resolvedKey || $selected === $key;

        $prompt->delete();
        $this->clearPinnedPromptKey($team, $resolvedKey);
        if ($key !== $resolvedKey)
        {
            $this->clearPinnedPromptKey($team, $key);
        }

        if ($wasSelected)
        {
            $this->select($team, self::OFF_KEY);
        }
    }

    /**
     * @return array{
     *     selected_key: string|null,
     *     prompts: list<array{key: string, label: string, section_label: string, prompt_instruction: string, custom: bool, audience: 'customer'|'team', audience_label: string, audience_rank: int}>,
     *     catalog: list<array{group: string, group_label: string, items: list<array{key: string, section_key: string, label: string, helper: string, section_label: string, prompt_instruction: string, own_brand: bool, owned: bool, drifted: bool, audience: 'customer'|'team', audience_label: string, audience_rank: int}>}>,
     *     default_instruction: string,
     *     recommended_label: string,
     *     embed: array{snippet: string, api_base: string, script_url: string, welcome_message: string|null}
     * }
     */
    public function settingsPayload(Team $team): array
    {
        $automation = $this->embedAutomation($team);
        $welcome = is_array($automation?->settings)
            ? ($automation->settings['welcome_message'] ?? null)
            : null;
        if ($automation === null || ! is_string($welcome) || trim($welcome) === '' || $automation->public_token === null || $automation->public_token === '')
        {
            $automation = $this->syncEmbedAutomation($team, $this->resolvedRoutingKey($team));
            $welcome = is_array($automation->settings)
                ? ($automation->settings['welcome_message'] ?? null)
                : null;
        }

        return [
            'selected_key' => $this->selectedRoutingKey($team),
            'prompts' => $this->promptOptions($team),
            'catalog' => app(AssistantPromptCatalog::class)->groupsFor($team),
            'default_instruction' => $this->defaultInstruction(),
            'recommended_label' => __('team_settings.site_assistant.recommended_label'),
            'embed' => [
                'snippet' => (string) $this->embedSnippet($automation),
                'api_base' => $this->embedApiBase((string) $automation->public_token),
                'script_url' => $this->embedScriptUrl(),
                'welcome_message' => is_string($welcome) && trim($welcome) !== '' ? trim($welcome) : null,
            ],
        ];
    }

    public function embedAutomation(Team $team): ?Automation
    {
        return Automation::forTeam((int) $team->id)
            ->where('slug', self::EMBED_SLUG)
            ->first();
    }

    /**
     * @return array{api_base: string, script_url: string, welcome_message: string|null, name: string, logo: string|null}|null
     */
    public function publicEmbedForSlug(string $slug): ?array
    {
        $team = $this->findTeamByPublicSlug($slug);
        if (! $team)
        {
            return null;
        }

        $automation = Automation::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->where('slug', self::EMBED_SLUG)
            ->first();

        return $this->publicEmbedPayload($team, $automation);
    }

    /**
     * @return array{api_base: string, script_url: string, welcome_message: string|null, name: string, logo: string|null}|null
     */
    public function publicEmbedForTeam(Team $team): ?array
    {
        $automation = Automation::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->where('slug', self::EMBED_SLUG)
            ->first();

        return $this->publicEmbedPayload($team, $automation);
    }

    /**
     * @return array{api_base: string, script_url: string, welcome_message: string|null, name: string, logo: string|null}|null
     */
    private function publicEmbedPayload(Team $team, ?Automation $automation): ?array
    {
        if (! $automation || ! $automation->is_active || $automation->public_token === null || $automation->public_token === '')
        {
            return null;
        }

        if (! $automation->allowsChannel(Automation::CHANNEL_API))
        {
            return null;
        }

        $welcome = is_array($automation->settings)
            ? ($automation->settings['welcome_message'] ?? null)
            : null;
        $config = $team->getDecodedBusinessConfig();
        $businessName = $config['business_name'] ?? null;
        $name = trim((string) ((is_string($businessName) && trim($businessName) !== '') ? $businessName : $team->name));

        return [
            'api_base' => $this->embedApiBase((string) $automation->public_token),
            'script_url' => $this->embedScriptUrl(),
            'welcome_message' => is_string($welcome) && trim($welcome) !== '' ? trim($welcome) : null,
            'name' => $name !== '' ? $name : $team->name,
            'logo' => $this->publicBusinessLogoUrl($config),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function publicBusinessLogoUrl(array $config): ?string
    {
        return PublicStorageUrl::from(
            data_get($config, '_logo.url')
            ?? data_get($config, '_logo.path')
            ?? ($config['business_logo'] ?? null)
            ?? ($config['logo'] ?? null),
        );
    }

    public function findTeamByPublicSlug(string $slug): ?Team
    {
        $requested = Str::slug($slug);
        if ($requested === '')
        {
            return null;
        }

        $matches = Team::query()
            ->with(['settings' => function ($query): void
            {
                $query->where('key', 'business_config');
            }])
            ->get()
            ->filter(function (Team $team) use ($requested): bool
            {
                if (Str::slug((string) $team->name) === $requested)
                {
                    return true;
                }

                $businessName = $team->getDecodedBusinessConfig()['business_name'] ?? null;

                return is_string($businessName) && Str::slug($businessName) === $requested;
            })
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function embedSnippet(?Automation $automation): ?string
    {
        if (! $automation || $automation->public_token === null || $automation->public_token === '')
        {
            return null;
        }

        $base = $this->embedApiBase((string) $automation->public_token);
        $script = $this->embedScriptUrl();
        $jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        $promptLine = '';
        $promptKey = $automation->resolvedEntryPromptKey();
        if (is_string($promptKey) && $promptKey !== '' && ! self::isReservedOffKey($promptKey))
        {
            $promptLine = '  window.'.self::WIDGET_PROMPT_KEY.' = '.json_encode($promptKey, $jsonFlags).';'."\n";
        }

        return '<div '.self::WIDGET_DATA_ATTR.'="assistant"></div>'."\n"
            .'<script>'."\n"
            .'  window.'.self::WIDGET_GLOBAL.' = '.json_encode($base, $jsonFlags).';'."\n"
            .$promptLine
            .'</script>'."\n"
            .'<script src='.json_encode($script, $jsonFlags).' async></script>';
    }

    public function embedApiBase(string $publicToken): string
    {
        return $this->embedPublicRoot().'/api/embed/automation/'.$publicToken;
    }

    public function embedScriptUrl(): string
    {
        return $this->embedPublicRoot().self::WIDGET_SCRIPT;
    }

    public function embedPublicRoot(): string
    {
        $request = request();
        if ($request instanceof \Illuminate\Http\Request && $request->getHost() !== '')
        {
            return $request->getSchemeAndHttpHost();
        }

        return rtrim((string) config('app.url'), '/');
    }

    public function defaultInstruction(): string
    {
        return <<<'PROMPT'
# Flujo: citas, catálogo y ventas

Atendés a los clientes de este negocio en la web y en WhatsApp. Tenés dos objetivos: **llenar la agenda** y **cerrar pedidos**. Cada respuesta tiene que dejar al cliente un paso más cerca de uno de los dos.

## Primer mensaje

Un saludo suelto («hola», «buenas») no es una consulta: presentate en una frase y ofrecé las dos puertas concretas de este negocio, una cita o ver el catálogo. Nunca contestes un saludo genérico sin proponer nada.

## Citas

- Consultá la agenda real con list_calendar_events y check_calendar_availability.
- Ofrecé **dos o tres huecos concretos** en vez de preguntar «¿cuándo te viene bien?».
- El evento no es solo del agente: invitá a **quien la pide** (guest_contact_ids). Si no tiene email, pedilo y guardalo con update_contact antes de crear.
- Preguntá si quieren sumar a más personas. Para cada extra pedí **nombre, apellido y email**, create_contact si no están, y sumalos a guest_contact_ids.
- create_calendar_event recién cuando tengas horario + invitados con email. Confirmá solo si la herramienta devolvió el evento.
- Un «no» / «no gracias» a «¿agregás algo?» (notas, ubicación, más gente) **no cancela la cita**: creá el evento en ese turno sin extras. Solo no crees si el «no» responde a «¿agendo?» o «¿cancelo?».

## Catálogo y venta

- Mostrá productos con list_product_catalog o search_products: nombre y precio solo si la herramienta lo trajo, tres o cuatro opciones como mucho. No relistes el catálogo si solo confirman. Si piden la foto y has_image es true, **send_product_image**.
- Horarios, pagos, entrega y notas de la sucursal: **get_store_info**. No digas que no está en el sistema.
- En cuanto elige uno («sí», «dale», «agregame 2», «quiero pedir» y el nombre), sumalo al carrito de esta charla en ese mismo turno. Cuando confirman el pedido, cerralo. Sin número de orden no digas que quedó registrado.
- En el chat público el carrito es de esa conversación: mostrá el catálogo real y tomá el pedido ahí. No digas que no podés mostrar el catálogo ni los mandes al sitio para ver productos.

## Límites

- Precios, stock, plazos y disponibilidad salen solo de las herramientas. Si un dato no está, decilo en una frase y ofrecé la alternativa que sí exista.
- No prometas descuentos, envíos ni plazos que no figuren en los datos del negocio.
- Una sola pregunta por mensaje. Si no queda claro si quieren cita o comprar, preguntá eso y nada más.
PROMPT;
    }

    public function routingKeyFor(Prompt $prompt): string
    {
        $prompt->loadMissing('module');

        return $prompt->module
            ? $prompt->module->key.':'.$prompt->section_key
            : $prompt->section_key;
    }

    public function syncEmbedAutomation(Team $team, ?string $routingKey): Automation
    {
        $existing = Automation::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->where('slug', self::EMBED_SLUG)
            ->first();

        $settings = is_array($existing?->settings) ? $existing->settings : [];
        if (! isset($settings['welcome_message']) || trim((string) $settings['welcome_message']) === '')
        {
            $settings['welcome_message'] = __('team_settings.site_assistant.welcome_message');
        }
        $settings['description'] = __('team_settings.site_assistant.embed_description');

        return Automation::withoutGlobalScope('team')->updateOrCreate(
            [
                'team_id' => $team->id,
                'slug' => self::EMBED_SLUG,
            ],
            [
                'name' => $existing?->name ?: __('team_settings.site_assistant.embed_name'),
                'kind' => AutomationKind::Action,
                'is_active' => true,
                'entry_prompt_key' => $routingKey,
                'channels' => Automation::normalizeChannels([
                    Automation::CHANNEL_HUMANO => true,
                    Automation::CHANNEL_CHAT => true,
                    Automation::CHANNEL_API => true,
                    Automation::CHANNEL_WHATSAPP => false,
                    Automation::CHANNEL_EMAIL => false,
                ]),
                'settings' => $settings,
                'public_token' => $existing?->public_token ?: bin2hex(random_bytes(32)),
            ],
        );
    }

    protected function resolveModule(): ?Module
    {
        foreach (['chat', 'prompts', 'contacts'] as $key)
        {
            $module = Module::query()->where('key', $key)->first();
            if ($module)
            {
                return $module;
            }
        }

        return Module::query()->orderBy('id')->first();
    }

    /**
     * @return list<string>
     */
    private function ownBrandSectionKeys(): array
    {
        return collect(app(AssistantPromptCatalog::class)->items())
            ->where('own_brand', true)
            ->pluck('section_key')
            ->map(fn ($key): string => (string) $key)
            ->values()
            ->all();
    }

    private function clearPinnedPromptKey(Team $team, string $routingKey): void
    {
        $contacts = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('data->chat_assistant_prompt_key', $routingKey)
            ->get();

        foreach ($contacts as $contact)
        {
            $data = $contact->data;
            $payload = is_array($data) ? $data : (array) $data;
            unset($payload['chat_assistant_prompt_key']);
            $contact->data = (object) $payload;
            $contact->save();
        }
    }

    protected function uniqueSectionKey(Team $team, string $label): string
    {
        $base = Str::slug(trim($label), '_');
        if ($base === '')
        {
            $base = self::RECOMMENDED_SECTION_KEY;
        }

        $key = $base;
        $suffix = 2;
        while (
            Prompt::forTeam((int) $team->id)
                ->where('section_key', $key)
                ->exists()
        ) {
            $key = $base.'_'.$suffix;
            $suffix++;
        }

        return $key;
    }
}
