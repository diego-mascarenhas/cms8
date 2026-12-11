<?php

namespace App\Support;

use App\Helpers\DnsHelper;
use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\ServiceSync;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class HostingAccountPresenter
{
    /**
     * Compact rows for a page of domains. Relations and fallback subscriptions are loaded in batch.
     *
     * @param  Collection<int, Domain>  $domains
     * @return Collection<int, array<string, mixed>>
     */
    public static function listItems(Collection $domains): Collection
    {
        $models = $domains instanceof EloquentCollection ? $domains : new EloquentCollection($domains->all());
        $models->loadMissing(['server', 'service.enterprise.contacts', 'service.serviceSync']);

        $preloaded = self::preloadFallbacks($models);

        return $domains->map(fn (Domain $domain): array => self::listItem($domain, $preloaded))->values();
    }

    /**
     * Compact row for the hosting accounts table.
     *
     * @param  array{subscriptions: array<string, ServiceSync>, enterprises: array<string, Enterprise>}|null  $preloaded
     * @return array{
     *     id: int,
     *     domain: string|null,
     *     username: string|null,
     *     plan: string|null,
     *     site_type: string|null,
     *     php_version: string|null,
     *     suspended: bool,
     *     server: string|null,
     *     enterprise: array{id: int, name: string}|null,
     *     customer_name: string|null,
     *     administrator: array{id: int, name: string}|null
     * }
     */
    public static function listItem(Domain $domain, ?array $preloaded = null): array
    {
        $owner = self::owner($domain, $preloaded);

        return [
            'id' => $domain->id,
            'domain' => $domain->domain,
            'username' => $domain->username,
            'plan' => $domain->plan,
            'site_type' => $domain->site_type,
            'php_version' => $domain->php_version,
            'suspended' => (bool) $domain->suspended,
            'server' => $domain->server?->name,
            'enterprise' => $owner['enterprise'],
            'customer_name' => $owner['customer_name'],
            'administrator' => $owner['administrator'],
        ];
    }

    /**
     * Cached cPanel account shown on the hosting detail page.
     *
     * @return array<string, mixed>
     */
    public static function forDomain(Domain $domain, bool $autoSuspend = false): array
    {
        $display = $domain->getCachedDisplayInfo();
        $server = $domain->server;
        $requiredNameservers = $server?->getProvisioningNameservers()
            ?: config('humano_hosting.default_nameservers', []);
        $currentNameservers = $display['nameservers'] ?? [];
        $spf = $domain->getCachedPublicSpfCheck();
        $ssl = is_array($display['ssl_status'] ?? null) ? $display['ssl_status'] : null;
        $owner = self::owner($domain);

        return [
            'id' => $domain->id,
            'domain' => $domain->domain,
            'suspended' => (bool) $domain->suspended,
            'needs_update' => (bool) $domain->needs_update,
            'is_working' => (bool) $domain->is_working,
            'username' => $domain->username,
            'plan' => $domain->plan,
            'site_type' => $domain->site_type,
            'php_version' => $domain->php_version,
            'notes' => $domain->notes,
            'contact_email' => data_get($domain->data, 'email'),
            'auto_suspend' => $autoSuspend,
            'web_ip' => $display['web_ip'] ?? null,
            'mail_ip' => $display['mail_ip'] ?? null,
            'server' => $server?->server_url,
            'control_panel' => $server?->control_panel,
            'cpanel_url' => $server?->getCpanelUrl(),
            'webmail_url' => $server?->getWebmailUrl(),
            'disk' => self::disk($domain),
            'ssl' => [
                'valid' => ($ssl['valid'] ?? false) === true,
                'expires' => $ssl['expires'] ?? null,
            ],
            'emails' => array_values($domain->getCachedEmailAccounts()),
            'mx_records' => array_values($domain->getCachedMxRecords()),
            'nameservers' => [
                'current' => array_values($currentNameservers),
                'required' => array_values($requiredNameservers),
                'match' => self::nameserversMatch($currentNameservers, $requiredNameservers),
            ],
            'spf' => [
                'exists' => (bool) ($spf['exists'] ?? false),
                'has_mailbaby' => (bool) ($spf['has_mailbaby'] ?? false),
                'record' => $spf['record'] ?? null,
                'recommended' => $server?->getProvisioningSpfRecord() ?: DnsHelper::REQUIRED_REVISION_ALPHA_SPF_TXT,
            ],
            'enterprise' => $owner['enterprise'],
            'customer_name' => $owner['customer_name'],
            'administrator' => $owner['administrator'],
            'subscription' => $owner['subscription'],
            'updated_at' => $domain->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *     enterprise: array{id: int, name: string}|null,
     *     customer_name: string|null,
     *     administrator: array{id: int, name: string}|null,
     *     subscription: array{id: int, name: string, amount: float|null, currency: string|null, interval: string|null, status: string|null}|null
     * }
     */
    private static function owner(Domain $domain, ?array $preloaded = null): array
    {
        $domain->loadMissing(['server', 'service.enterprise.contacts', 'service.serviceSync']);

        $serviceEnterprise = $domain->service?->enterprise;
        $sync = $domain->service?->serviceSync;

        if (! $sync instanceof ServiceSync)
        {
            $sync = $preloaded !== null
                ? ($preloaded['subscriptions'][self::fallbackKey($domain->server?->team_id, (string) $domain->domain)] ?? null)
                : self::hostingSubscription($domain);
        }

        $enterprise = $sync instanceof ServiceSync
            ? self::subscriptionEnterprise($domain, $sync, $preloaded)
            : ($serviceEnterprise instanceof Enterprise ? $serviceEnterprise : null);

        if ($enterprise instanceof Enterprise)
        {
            $enterprise->loadMissing('contacts');
        }

        $customerName = $sync instanceof ServiceSync && filled($sync->customer_name)
            ? (string) $sync->customer_name
            : null;

        $administrator = $enterprise instanceof Enterprise ? $enterprise->administrativeContact() : null;
        $administratorName = $administrator !== null
            ? trim($administrator->name.' '.(string) ($administrator->surname ?? ''))
            : '';

        return [
            'enterprise' => $enterprise instanceof Enterprise
                ? ['id' => (int) $enterprise->id, 'name' => (string) $enterprise->name]
                : null,
            'customer_name' => $customerName,
            'administrator' => $administrator !== null
                ? [
                    'id' => (int) $administrator->id,
                    'name' => $administratorName !== '' ? $administratorName : (string) $administrator->name,
                ]
                : null,
            'subscription' => $sync instanceof ServiceSync
                ? [
                    'id' => (int) $sync->id,
                    'name' => filled($sync->plan_name) ? (string) $sync->plan_name : (string) $domain->domain,
                    'amount' => $sync->amount_total !== null ? round((float) $sync->amount_total, 2) : null,
                    'currency' => filled($sync->price_currency) ? (string) $sync->price_currency : null,
                    'interval' => $sync->billing_frequency,
                    'status' => filled($sync->status) ? (string) $sync->status : null,
                ]
                : null,
        ];
    }

    /**
     * The hosting client is the enterprise that owns the subscription.
     *
     * @param  array{subscriptions: array<string, ServiceSync>, enterprises: array<string, Enterprise>}|null  $preloaded
     */
    private static function subscriptionEnterprise(Domain $domain, ServiceSync $sync, ?array $preloaded): ?Enterprise
    {
        if (! filled($sync->customer_id))
        {
            return null;
        }

        $key = self::fallbackKey($domain->server?->team_id, (string) $sync->customer_id);

        if ($preloaded !== null)
        {
            return $preloaded['enterprises'][$key] ?? null;
        }

        return Enterprise::query()
            ->with('contacts')
            ->where('team_id', $domain->server?->team_id)
            ->where('code', $sync->customer_id)
            ->first();
    }

    private static function hostingSubscription(Domain $domain): ?ServiceSync
    {
        $teamId = $domain->server?->team_id;
        $domainName = strtolower(trim((string) $domain->domain));

        if ($teamId === null || $domainName === '')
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
            ->pipe(fn (Collection $syncs): ?ServiceSync => self::bestHostingSubscription($syncs, $domainName));
    }

    /**
     * @param  Collection<int, ServiceSync>  $syncs
     */
    private static function bestHostingSubscription(Collection $syncs, string $domainName): ?ServiceSync
    {
        return $syncs
            ->filter(fn (ServiceSync $sync): bool => $sync->isClientHosting() && $sync->hostingDomainCandidate() === $domainName)
            ->sortBy(fn (ServiceSync $sync): int => strtolower((string) $sync->status) === 'active' ? 0 : 1)
            ->first();
    }

    private static function fallbackKey(mixed $teamId, string $value): string
    {
        return (int) $teamId.'|'.strtolower(trim($value));
    }

    /**
     * Batch-load the subscriptions and enterprises that domains without a linked service fall back to.
     *
     * @param  EloquentCollection<int, Domain>  $domains
     * @return array{subscriptions: array<string, ServiceSync>, enterprises: array<string, Enterprise>}
     */
    private static function preloadFallbacks(EloquentCollection $domains): array
    {
        $preloaded = ['subscriptions' => [], 'enterprises' => []];
        $namesByTeam = [];

        foreach ($domains as $domain)
        {
            $teamId = $domain->server?->team_id;
            $domainName = strtolower(trim((string) $domain->domain));

            if ($teamId === null || $domainName === '')
            {
                continue;
            }

            $linked = $domain->service?->serviceSync;

            if ($linked instanceof ServiceSync && filled($linked->customer_id))
            {
                $preloaded['subscriptions'][self::fallbackKey($teamId, 'customer:'.$linked->customer_id)] = $linked;
            }

            if ($domain->service?->enterprise instanceof Enterprise && $linked instanceof ServiceSync)
            {
                continue;
            }

            $namesByTeam[(int) $teamId][$domainName] = true;
        }

        if ($namesByTeam === [])
        {
            self::preloadEnterprises($preloaded);

            return $preloaded;
        }

        foreach ($namesByTeam as $teamId => $names)
        {
            $names = array_keys($names);

            $candidates = ServiceSync::query()
                ->where('team_id', $teamId)
                ->where(function ($query) use ($names): void
                {
                    foreach ($names as $name)
                    {
                        $like = '%'.addcslashes($name, '%_\\').'%';

                        $query->orWhereRaw('LOWER(plan_name) LIKE ?', [$like])
                            ->orWhere('raw_payload->description', 'like', $like)
                            ->orWhere('data->domain', $name);
                    }
                })
                ->get();

            foreach ($names as $name)
            {
                $matched = self::bestHostingSubscription($candidates, $name);

                if ($matched instanceof ServiceSync)
                {
                    $preloaded['subscriptions'][self::fallbackKey($teamId, $name)] = $matched;
                }
            }
        }

        self::preloadEnterprises($preloaded);

        return $preloaded;
    }

    /**
     * @param  array{subscriptions: array<string, ServiceSync>, enterprises: array<string, Enterprise>}  $preloaded
     */
    private static function preloadEnterprises(array &$preloaded): void
    {
        $codesByTeam = [];

        foreach ($preloaded['subscriptions'] as $sync)
        {
            if (! $sync instanceof ServiceSync || ! filled($sync->customer_id) || $sync->team_id === null)
            {
                continue;
            }

            $codesByTeam[(int) $sync->team_id][(string) $sync->customer_id] = true;
        }

        foreach ($codesByTeam as $teamId => $codes)
        {
            Enterprise::query()
                ->with('contacts')
                ->where('team_id', $teamId)
                ->whereIn('code', array_keys($codes))
                ->get()
                ->each(function (Enterprise $enterprise) use (&$preloaded, $teamId): void
                {
                    $key = self::fallbackKey($teamId, (string) $enterprise->code);
                    $preloaded['enterprises'][$key] ??= $enterprise;
                });
        }
    }

    /**
     * @return array{used_mb: float, limit_mb: float|null, unlimited: bool, usage_percent: int}|null
     */
    private static function disk(Domain $domain): ?array
    {
        $cached = $domain->getCachedAccountDisk();
        if ($cached !== null)
        {
            return $cached;
        }

        $used = self::megabytes(data_get($domain->data, 'disk_used'));
        $limitRaw = data_get($domain->data, 'disk_limit');
        if ($used === null && ($limitRaw === null || $limitRaw === ''))
        {
            return null;
        }

        $unlimited = is_string($limitRaw) && strtolower(trim($limitRaw)) === 'unlimited';
        $limit = $unlimited ? null : self::megabytes($limitRaw);
        $percent = ! $unlimited && $limit
            ? (int) min(100, round(($used ?? 0) / $limit * 100))
            : 0;

        return [
            'used_mb' => round($used ?? 0, 1),
            'limit_mb' => $limit === null ? null : round($limit, 1),
            'unlimited' => $unlimited,
            'usage_percent' => $percent,
        ];
    }

    private static function megabytes(mixed $value): ?float
    {
        if (! is_string($value) && ! is_numeric($value))
        {
            return null;
        }

        $value = trim((string) $value);
        if ($value === '' || strtolower($value) === 'unlimited')
        {
            return null;
        }

        if (preg_match('/^(\d+(?:\.\d+)?)\s*([KMGT])?/i', $value, $matches) !== 1)
        {
            return null;
        }

        $amount = (float) $matches[1];

        return match (strtoupper($matches[2] ?? 'M'))
        {
            'K' => $amount / 1024,
            'G' => $amount * 1024,
            'T' => $amount * 1024 * 1024,
            default => $amount,
        };
    }

    /**
     * @param  array<int, string>  $current
     * @param  array<int, string>  $required
     */
    private static function nameserversMatch(array $current, array $required): bool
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
}
