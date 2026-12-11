<?php

namespace App\Http\Controllers;

use App\DataTables\DomainDataTable;
use App\Helpers\DnsHelper;
use App\Http\Requests\ResetDomainCpanelPasswordRequest;
use App\Http\Requests\StoreDomainEmailRequest;
use App\Http\Requests\UpdateDomainEmailPasswordRequest;
use App\Jobs\RefreshDomainDataJob;
use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Services\ControlPanel\ControlPanelManager;
use App\Services\Hosting\DomainCpanelPasswordService;
use App\Services\Hosting\DomainMailboxPasswordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DomainController extends Controller
{
    public function __construct(
        private ControlPanelManager $controlPanelManager,
        private DomainCpanelPasswordService $domainCpanelPasswordService,
        private DomainMailboxPasswordService $domainMailboxPasswordService,
    ) {
        $this->middleware('can:access-infrastructure-modules');
    }

    public function index(DomainDataTable $dataTable)
    {
        $servers = Server::all();

        return $dataTable->render('domain.index', compact('servers'));
    }

    public function create(): View
    {
        $servers = Server::all();

        return view('domain.create', compact('servers'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'domain' => 'required|string|unique:domains,domain',
            'server_id' => 'required|integer|exists:servers,id',
            'username' => 'required|string',
            'plan' => 'nullable|string',
            'site_type' => 'nullable|string',
            'php_version' => 'nullable|string',
            'notes' => 'nullable|string',
            'suspended' => 'boolean',
            'needs_update' => 'boolean',
            'is_working' => 'boolean',
        ]);

        $validated['suspended'] = $request->boolean('suspended');
        $validated['needs_update'] = $request->boolean('needs_update');
        $validated['is_working'] = $request->boolean('is_working', true);
        $validated['data'] = [];

        $domain = Domain::create($validated);

        return redirect()->route('domain.show', $domain->id)
            ->with('success', 'Domain created successfully.');
    }

    public function show(Domain $domain): View
    {
        $domain->load(['server', 'service.enterprise.contacts']);

        $controlPanelType = $domain->server?->control_panel;
        $accountIsSuspended = $domain->suspended;
        $displayInfo = $domain->getCachedDisplayInfo();
        $publicSpfCheck = $domain->getCachedPublicSpfCheck();
        $recommendedSpf = $domain->server?->getProvisioningSpfRecord()
            ?: DnsHelper::REQUIRED_REVISION_ALPHA_SPF_TXT;
        $requiredNameservers = $domain->server?->getProvisioningNameservers()
            ?: config('humano_hosting.default_nameservers', []);
        $currentNameservers = $displayInfo['nameservers'] ?? [];
        $nameserversMatch = $this->nameserversMatch($currentNameservers, $requiredNameservers);
        $webmailUrl = $domain->server?->getWebmailUrl();
        $cpanelUrl = $domain->server?->getCpanelUrl();
        $emailAccounts = $domain->getCachedEmailAccounts();
        $mxRecords = $domain->getCachedMxRecords();
        $availablePlans = $domain->getCachedAvailablePlans();
        $accountDisk = $domain->getCachedAccountDisk();
        $controlPanelError = $domain->getCachedControlPanelError();
        $cpanelNotifiableContacts = $this->domainCpanelPasswordService->notifiableContactsForDomain($domain);
        $cpanelHostingPlanEmail = $this->domainCpanelPasswordService->hostingPlanEmail($domain);
        $canResetCpanelPassword = ($controlPanelType === 'cpanel')
            && $domain->server?->hasToken()
            && ! $accountIsSuspended
            && filled($domain->username);
        $enterprise = $this->enterpriseForDomain($domain);

        if ($domain->server && $this->controlPanelManager->supports($domain->server))
        {
            if ($domain->server->control_panel === 'plesk')
            {
                $controlPanelError = $controlPanelError ?: 'Plesk account management will be available soon.';
            } elseif ($domain->server->control_panel === 'cpanel' && ! $domain->server->hasToken())
            {
                $controlPanelError = $controlPanelError ?: 'Configure the server WHM token to manage this account from Humano.';
            }
        }

        return view('domain.show', compact(
            'domain',
            'availablePlans',
            'emailAccounts',
            'mxRecords',
            'accountDisk',
            'controlPanelError',
            'controlPanelType',
            'accountIsSuspended',
            'displayInfo',
            'publicSpfCheck',
            'recommendedSpf',
            'requiredNameservers',
            'currentNameservers',
            'nameserversMatch',
            'webmailUrl',
            'cpanelUrl',
            'cpanelNotifiableContacts',
            'cpanelHostingPlanEmail',
            'canResetCpanelPassword',
            'enterprise',
        ));
    }

    /**
     * Company that owns this hosting: the customer of a hosting subscription whose domain matches.
     */
    private function enterpriseForDomain(Domain $domain): ?Enterprise
    {
        $teamId = auth()->user()?->currentTeam?->id;
        if (! $teamId)
        {
            return null;
        }

        $domain->loadMissing('service.enterprise');
        $linkedEnterprise = $domain->service?->enterprise;
        if ($linkedEnterprise instanceof Enterprise && (int) $linkedEnterprise->team_id === (int) $teamId)
        {
            return $linkedEnterprise;
        }

        $sync = $this->hostingSubscriptionForDomain($domain);
        if (! $sync || ! filled($sync->customer_id))
        {
            return null;
        }

        return Enterprise::query()
            ->where('team_id', $teamId)
            ->where('code', $sync->customer_id)
            ->first();
    }

    /**
     * Hosting subscription whose domain matches this account, when the account
     * itself has no live service link.
     */
    private function hostingSubscriptionForDomain(Domain $domain): ?ServiceSync
    {
        $teamId = auth()->user()?->currentTeam?->id;
        $domainName = strtolower(trim((string) $domain->domain));
        if (! $teamId || $domainName === '')
        {
            return null;
        }

        $like = '%'.addcslashes($domainName, '%_\\').'%';

        return ServiceSync::query()
            ->where('team_id', $teamId)
            ->where(function ($query) use ($domainName, $like): void
            {
                $query->whereRaw('LOWER(plan_name) LIKE ?', [$like])
                    ->orWhere('raw_payload->description', 'like', $like)
                    ->orWhere('data->domain', $domainName);
            })
            ->get()
            ->filter(function (ServiceSync $sync) use ($domainName): bool
            {
                return $sync->isClientHosting()
                    && $sync->hostingDomainCandidate() === $domainName
                    && filled($sync->customer_id);
            })
            ->sortBy(fn (ServiceSync $sync): int => strtolower((string) $sync->status) === 'active' ? 0 : 1)
            ->first();
    }

    /**
     * @param  array<int, string>  $current
     * @param  array<int, string>  $required
     */
    private function nameserversMatch(array $current, array $required): bool
    {
        if ($required === [] || $current === [])
        {
            return false;
        }

        $normalize = static fn (array $nameservers): array => collect($nameservers)
            ->map(fn ($nameserver) => strtolower(rtrim((string) $nameserver, '.')))
            ->sort()
            ->values()
            ->all();

        return $normalize($current) === $normalize($required);
    }

    public function edit(Domain $domain): View
    {
        $servers = Server::all();
        $association = $this->hostingAssociation($domain);

        return view('domain.edit', compact('domain', 'servers', 'association'));
    }

    public function update(Request $request, Domain $domain): RedirectResponse
    {
        $teamId = auth()->user()?->currentTeam?->id;
        $serviceRule = Rule::exists('services', 'id');
        $enterpriseRule = Rule::exists('enterprises', 'id');
        $subscriptionRule = Rule::exists('service_syncs', 'id');

        if ($teamId !== null)
        {
            $serviceRule = $serviceRule->whereIn(
                'enterprise_id',
                fn ($query) => $query->select('id')->from('enterprises')->where('team_id', $teamId),
            );
            $enterpriseRule = $enterpriseRule->where('team_id', $teamId);
            $subscriptionRule = $subscriptionRule->where('team_id', $teamId);
        }

        $validated = $request->validate([
            'domain' => [
                'required',
                'string',
                Rule::unique('domains')->ignore($domain->id),
            ],
            'server_id' => 'required|integer|exists:servers,id',
            'username' => 'required|string',
            'plan' => 'nullable|string',
            'site_type' => 'nullable|string',
            'php_version' => 'nullable|string',
            'notes' => 'nullable|string',
            'suspended' => 'boolean',
            'needs_update' => 'boolean',
            'is_working' => 'boolean',
            'enterprise_id' => ['nullable', 'integer', $enterpriseRule],
            'service_id' => ['nullable', 'integer', $serviceRule],
            'subscription_id' => ['nullable', 'integer', $subscriptionRule],
        ]);

        $validated['suspended'] = $request->boolean('suspended');
        $validated['needs_update'] = $request->boolean('needs_update');
        $validated['is_working'] = $request->boolean('is_working', true);

        $serviceId = $validated['service_id'] ?? null;
        $enterpriseId = $validated['enterprise_id'] ?? null;
        $subscriptionId = $validated['subscription_id'] ?? null;
        unset($validated['service_id'], $validated['enterprise_id'], $validated['subscription_id']);

        if ($serviceId !== null && $enterpriseId !== null && ! Service::query()->whereKey($serviceId)->where('enterprise_id', $enterpriseId)->exists())
        {
            return back()
                ->withInput()
                ->withErrors(['service_id' => 'El servicio no pertenece a la empresa elegida.']);
        }

        $domain->update($validated);
        $this->syncHostingAssociation($domain, $serviceId, $subscriptionId);

        return redirect()->route('domain.show', $domain->id)
            ->with('success', 'Domain updated successfully.');
    }

    /**
     * @return array{
     *     enterpriseId: int|string,
     *     serviceId: int|string,
     *     subscriptionId: int|string,
     *     services: \Illuminate\Support\Collection<int, array<string, mixed>>,
     *     subscriptions: \Illuminate\Support\Collection<int, array<string, mixed>>,
     *     enterpriseCodes: \Illuminate\Support\Collection<int|string, mixed>
     * }
     */
    private function hostingAssociation(Domain $domain): array
    {
        $domain->loadMissing(['service.enterprise', 'service.serviceSync']);
        $teamId = auth()->user()?->currentTeam?->id;
        $linkedService = $domain->service;
        $enterpriseId = $linkedService?->enterprise_id ?? '';
        $serviceId = $linkedService?->id ?? '';
        $subscriptionId = $linkedService?->subscription_id ?? '';

        if (! $linkedService)
        {
            $matchedSubscription = $this->hostingSubscriptionForDomain($domain);
            if ($matchedSubscription)
            {
                $subscriptionId = $matchedSubscription->id;
                $enterpriseId = Enterprise::query()
                    ->where('team_id', $teamId)
                    ->where('code', $matchedSubscription->customer_id)
                    ->value('id') ?? '';
                $serviceId = Service::query()
                    ->where('subscription_id', $matchedSubscription->id)
                    ->when($enterpriseId !== '', fn ($query) => $query->where('enterprise_id', $enterpriseId))
                    ->orderBy('id')
                    ->value('id') ?? '';
            }
        }

        $services = Service::query()
            ->with(['enterprise:id,name,code', 'category:id,name', 'domains:id,domain,service_id'])
            ->orderBy('description')
            ->get();

        $subscriptions = $teamId === null
            ? collect()
            : ServiceSync::query()
                ->where('team_id', $teamId)
                ->with('services:id,enterprise_id,subscription_id')
                ->orderBy('plan_name')
                ->get();

        return [
            'enterpriseId' => old('enterprise_id', $enterpriseId),
            'serviceId' => old('service_id', $serviceId),
            'subscriptionId' => old('subscription_id', $subscriptionId),
            'services' => $services->map(function (Service $service) use ($domain): array
            {
                $linked = $service->relationLoaded('domains') ? $service->domains : collect();
                $status = $service->statusBadge();

                return [
                    'id' => (int) $service->id,
                    'enterprise_id' => (int) $service->enterprise_id,
                    'subscription_id' => $service->subscription_id ? (int) $service->subscription_id : null,
                    'label' => (string) ($service->description ?: ($service->category?->name ?? 'Servicio')),
                    'category' => (string) ($service->category?->name ?? ''),
                    'status_label' => $status['label'],
                    'status_class' => $status['class'],
                    'linked' => $linked
                        ->filter(fn ($row) => (int) $row->id !== (int) $domain->id)
                        ->pluck('domain')
                        ->filter()
                        ->values()
                        ->all(),
                ];
            })->values(),
            'subscriptions' => $subscriptions->map(fn (ServiceSync $sync): array => [
                'id' => (int) $sync->id,
                'customer_id' => (string) $sync->customer_id,
                'enterprise_ids' => $sync->services->pluck('enterprise_id')->map(fn ($id) => (int) $id)->values()->all(),
                'label' => trim($sync->clientFacingName().($sync->status ? ' · '.$sync->status : '')),
            ])->values(),
            'enterpriseCodes' => Enterprise::query()->pluck('code', 'id'),
        ];
    }

    private function syncHostingAssociation(Domain $domain, mixed $serviceId, mixed $subscriptionId): void
    {
        if ($serviceId === null)
        {
            $domain->forceFill(['service_id' => null])->save();

            return;
        }

        $service = Service::query()->findOrFail($serviceId);
        $service->forceFill(['subscription_id' => $subscriptionId])->save();
        $domain->forceFill(['service_id' => $service->id])->save();
    }

    public function destroy(Domain $domain): RedirectResponse
    {
        $domain->delete();

        return redirect()->route('hosting.index')
            ->with('success', 'Domain deleted successfully.');
    }

    public function refresh(Domain $domain): RedirectResponse
    {
        $domain->load('server');

        if (! $domain->server || $domain->server->control_panel !== 'cpanel' || ! $domain->server->hasToken())
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('warning', 'La actualización requiere un servidor cPanel con credenciales configuradas.');
        }

        RefreshDomainDataJob::dispatch($domain->id)->afterResponse();

        return redirect()->route('domain.show', $domain->id)
            ->with('success', 'Actualizando datos del dominio en segundo plano. Recarga la página en unos segundos.');
    }

    public function toggleSuspension(Domain $domain): RedirectResponse
    {
        $domain->load('server');
        $shouldSuspend = ! $domain->suspended;

        if ($domain->server && $this->controlPanelManager->supports($domain->server))
        {
            if ($domain->server->control_panel === 'cpanel' && ! $domain->server->hasToken())
            {
                return redirect()->route('domain.show', $domain->id)
                    ->with('error', 'El servidor no tiene credenciales configuradas para suspender la cuenta.');
            }

            if ($domain->server->hasToken())
            {
                $result = $this->controlPanelManager
                    ->forServer($domain->server)
                    ->setAccountSuspended($domain->server, $domain, $shouldSuspend);

                if (! ($result['success'] ?? false))
                {
                    return redirect()->route('domain.show', $domain->id)
                        ->with('error', $result['error'] ?? 'No se pudo actualizar el estado de la cuenta en el servidor.');
                }
            }
        }

        $domain->update([
            'suspended' => $shouldSuspend,
        ]);

        $this->queueDomainRefresh($domain);

        $message = $shouldSuspend
            ? 'Cuenta suspendida correctamente.'
            : 'Cuenta activada correctamente.';

        return redirect()->route('domain.show', $domain->id)
            ->with('success', $message);
    }

    public function changePlan(Request $request, Domain $domain): RedirectResponse
    {
        $validated = $request->validate([
            'plan' => 'required|string|max:255',
        ]);

        $domain->load('server');

        if (! $domain->server || ! $this->controlPanelManager->supports($domain->server))
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('error', 'Para cambiar el plan se requiere un servidor con panel de control configurado.');
        }

        if ($validated['plan'] === $domain->plan)
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('warning', 'El dominio ya tiene asignado ese plan.');
        }

        $availablePlans = $domain->getCachedAvailablePlans();

        if ($availablePlans !== [] && ! in_array($validated['plan'], $availablePlans, true))
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('error', 'El plan seleccionado no está disponible en este servidor.');
        }

        $result = $this->controlPanelManager
            ->forServer($domain->server)
            ->changePlan($domain->server, $domain, $validated['plan']);

        if ($result['success'] ?? false)
        {
            $this->queueDomainRefresh($domain);
        }

        return redirect()->route('domain.show', $domain->id)
            ->with($result['success'] ? 'success' : 'error', $result['success']
                ? 'Plan de hosting actualizado correctamente.'
                : ($result['error'] ?? 'No se pudo actualizar el plan.'));
    }

    public function ensureSpf(Domain $domain): RedirectResponse
    {
        $domain->load('server');

        if (! $domain->server || $domain->server->control_panel !== 'cpanel' || ! $domain->server->hasToken())
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('error', 'La configuración SPF requiere un servidor cPanel con credenciales.');
        }

        $spfRecord = $domain->server->getProvisioningSpfRecord()
            ?: DnsHelper::REQUIRED_REVISION_ALPHA_SPF_TXT;

        $result = $this->controlPanelManager
            ->forServer($domain->server)
            ->ensureSpfRecord($domain->server, $domain, $spfRecord);

        if ($result['success'] ?? false)
        {
            $this->queueDomainRefresh($domain);
        }

        return redirect()->route('domain.show', $domain->id)
            ->with($result['success'] ? 'success' : 'error', $result['success']
                ? 'Registro SPF configurado correctamente.'
                : ($result['error'] ?? 'No se pudo configurar el registro SPF.'));
    }

    public function updateEmailPassword(UpdateDomainEmailPasswordRequest $request, Domain $domain): RedirectResponse
    {
        $validated = $request->validated();

        $result = $this->domainMailboxPasswordService->resetAndOptionallyNotify(
            $request->user(),
            $domain,
            (string) $validated['email'],
            isset($validated['notify_to']) ? (string) $validated['notify_to'] : null,
            (string) ($validated['notify_channel'] ?? 'none'),
            $validated['password'] ?? null,
        );

        if (! ($result['success'] ?? false))
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('error', $result['error'] ?? 'No se pudo actualizar la contraseña de correo.');
        }

        $this->queueDomainRefresh($domain);

        $redirect = redirect()->route('domain.show', $domain->id)
            ->with('generated_mailbox_password', $result['password'] ?? null)
            ->with('mailbox_access_message', $result['access_message'] ?? null)
            ->with('mailbox_password_reset', true)
            ->with('mailbox_email', $result['email'] ?? $validated['email']);

        if (! empty($result['warning']))
        {
            return $redirect->with('warning', $result['warning']);
        }

        if (! empty($result['notified']))
        {
            $channelLabel = ($result['channel'] ?? '') === 'email' ? 'email' : 'WhatsApp';
            $recipient = $result['recipient'] ?? '';
            $sourceNote = ($result['recipient_source'] ?? '') === 'hosting'
                ? ' (email del plan de hosting)'
                : '';

            return $redirect->with(
                'success',
                'Contraseña de correo actualizada y enviada por '.$channelLabel
                    .($recipient !== '' ? ' a '.$recipient : '')
                    .$sourceNote.'.',
            );
        }

        return $redirect->with('success', 'Contraseña de correo actualizada correctamente.');
    }

    public function resetCpanelPassword(ResetDomainCpanelPasswordRequest $request, Domain $domain): RedirectResponse
    {
        $validated = $request->validated();

        $result = $this->domainCpanelPasswordService->resetAndOptionallyNotify(
            $request->user(),
            $domain,
            isset($validated['notify_to']) ? (string) $validated['notify_to'] : null,
            (string) ($validated['notify_channel'] ?? 'none'),
            $validated['password'] ?? null,
        );

        if (! ($result['success'] ?? false))
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('error', $result['error'] ?? 'No se pudo actualizar la contraseña de cPanel.');
        }

        $redirect = redirect()->route('domain.show', $domain->id)
            ->with('generated_password', $result['password'] ?? null)
            ->with('cpanel_access_message', $result['access_message'] ?? null)
            ->with('cpanel_password_reset', true);

        if (! empty($result['warning']))
        {
            return $redirect->with('warning', $result['warning']);
        }

        if (! empty($result['notified']))
        {
            $channelLabel = ($result['channel'] ?? '') === 'email' ? 'email' : 'WhatsApp';
            $recipient = $result['recipient'] ?? '';
            $sourceNote = ($result['recipient_source'] ?? '') === 'hosting'
                ? ' (email del plan de hosting)'
                : '';

            return $redirect->with(
                'success',
                'Contraseña de cPanel actualizada y enviada por '.$channelLabel
                    .($recipient !== '' ? ' a '.$recipient : '')
                    .$sourceNote.'.',
            );
        }

        return $redirect->with('success', 'Contraseña de cPanel actualizada correctamente.');
    }

    public function storeEmailAccount(StoreDomainEmailRequest $request, Domain $domain): RedirectResponse
    {
        $validated = $request->validated();

        $domain->load('server');

        if (! $domain->server || $domain->server->control_panel !== 'cpanel' || ! $domain->server->hasToken())
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('error', 'El servidor no tiene credenciales configuradas para crear cuentas de correo.');
        }

        $result = $this->controlPanelManager
            ->forServer($domain->server)
            ->createEmailAccount(
                $domain->server,
                $domain,
                $validated['email'],
                $validated['password'],
            );

        if ($result['success'] ?? false)
        {
            $mailbox = strtolower((string) $validated['email']).'@'.$domain->domain;
            $connector = $this->controlPanelManager->forServer($domain->server);
            $emailsResult = $connector->listEmailAccounts($domain->server, $domain);
            $listedAccounts = (($emailsResult['success'] ?? false) ? ($emailsResult['emails'] ?? []) : []);
            $emailAccounts = collect($listedAccounts !== [] ? $listedAccounts : ($domain->data['email_accounts'] ?? []));

            if (! $emailAccounts->contains(fn ($account): bool => strtolower((string) (is_array($account) ? ($account['email'] ?? '') : '')) === $mailbox))
            {
                $emailAccounts->push([
                    'email' => $mailbox,
                    'diskused' => '0',
                    'diskquota' => 'unlimited',
                    'diskused_mb' => 0.0,
                    'diskquota_mb' => null,
                    'unlimited' => true,
                    'usage_percent' => null,
                ]);
            }

            $domain->update([
                'data' => array_merge($domain->data ?? [], [
                    'email_accounts' => $emailAccounts
                        ->sortBy(fn ($account): string => strtolower((string) (is_array($account) ? ($account['email'] ?? '') : '')))
                        ->values()
                        ->all(),
                ]),
            ]);

            $this->queueDomainRefresh($domain);
        }

        return redirect()->route('domain.show', $domain->id)
            ->with($result['success'] ? 'success' : 'error', $result['success']
                ? 'Cuenta de correo creada correctamente.'
                : ($result['error'] ?? 'No se pudo crear la cuenta de correo.'));
    }

    public function updateMxRecords(Request $request, Domain $domain): RedirectResponse
    {
        $validated = $request->validate([
            'mx_records' => 'required|array|min:1',
            'mx_records.*.priority' => 'required|integer|min:0|max:65535',
            'mx_records.*.target' => 'required|string|max:255',
        ]);

        $domain->load('server');

        if (! $domain->server || $domain->server->control_panel !== 'cpanel' || ! $domain->server->hasToken())
        {
            return redirect()->route('domain.show', $domain->id)
                ->with('error', 'MX record changes require a cPanel server with WHM token.');
        }

        $result = $this->controlPanelManager
            ->forServer($domain->server)
            ->updateMxRecords($domain->server, $domain, $validated['mx_records']);

        if ($result['success'] ?? false)
        {
            $domain->update([
                'data' => array_merge($domain->data ?? [], [
                    'mx_records' => $validated['mx_records'],
                ]),
            ]);

            $this->queueDomainRefresh($domain);
        }

        return redirect()->route('domain.show', $domain->id)
            ->with($result['success'] ? 'success' : 'error', $result['success']
                ? 'MX records updated successfully.'
                : ($result['error'] ?? 'Failed to update MX records.'));
    }

    private function queueDomainRefresh(Domain $domain): void
    {
        RefreshDomainDataJob::dispatch($domain->id)->afterResponse();
    }
}
