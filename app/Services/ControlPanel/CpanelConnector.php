<?php

namespace App\Services\ControlPanel;

use App\Contracts\ControlPanelConnector;
use App\Models\Domain;
use App\Models\Server;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CpanelConnector implements ControlPanelConnector
{
    private const WHM_PORT = 2087;

    private const CPANEL_PORT = 2083;

    public const SUSPENDED_ACCOUNT_MESSAGE = 'La cuenta está suspendida en cPanel. Actívala para gestionar correo, DNS y plan.';

    public static function isSuspendedAccountError(?string $error): bool
    {
        if ($error === null || $error === '')
        {
            return false;
        }

        $normalized = strtolower($error);

        return str_contains($normalized, 'suspended account')
            || str_contains($normalized, 'suspended accounts');
    }

    public function supports(Server $server): bool
    {
        return $server->control_panel === 'cpanel';
    }

    public function testConnection(Server $server): array
    {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        try
        {
            if ($server->usesCpanelAccountAuth())
            {
                $result = $this->accountUapiRequest($server, 'Variables', 'get_user_information');

                if (! $result['success'])
                {
                    return $result;
                }

                $info = $result['data'] ?? [];

                return [
                    'success' => true,
                    'version' => null,
                    'hostname' => $server->server_url,
                    'domain' => $info['domain'] ?? null,
                    'plan' => $info['plan'] ?? null,
                ];
            }

            $response = $this->whmRequest($server, '/json-api/version');

            if (! $response->successful())
            {
                return [
                    'success' => false,
                    'error' => 'API request failed: '.$response->body(),
                ];
            }

            $data = $response->json();

            return [
                'success' => true,
                'version' => $data['version'] ?? null,
                'hostname' => $data['hostname'] ?? null,
            ];
        } catch (\Exception $e)
        {
            Log::error('cPanel connection test failed: '.$e->getMessage(), [
                'server_id' => $server->id,
            ]);

            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    public function listAccounts(Server $server): array
    {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        if ($server->usesCpanelAccountAuth())
        {
            return $this->listAccountsForCpanelAccount($server);
        }

        try
        {
            $response = $this->whmRequest($server, '/json-api/listaccts');

            if (! $response->successful())
            {
                return [
                    'success' => false,
                    'error' => 'API request failed: '.$response->body(),
                ];
            }

            $data = $response->json();
            $accounts = collect($data['acct'] ?? [])->map(fn (array $account) => $this->mapAccount($account));

            return [
                'success' => true,
                'domains' => $accounts,
            ];
        } catch (\Exception $e)
        {
            Log::error('Error listing cPanel accounts: '.$e->getMessage(), [
                'server_id' => $server->id,
            ]);

            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    public function syncAccounts(Server $server): array
    {
        $result = $this->listAccounts($server);

        if (! $result['success'])
        {
            return $result;
        }

        $synced = 0;

        /** @var Collection<int, array<string, mixed>> $domains */
        $domains = $result['domains'];

        foreach ($domains as $accountData)
        {
            $domain = Domain::withTrashed()
                ->where('domain', $accountData['domain'])
                ->where('server_id', $server->id)
                ->first();

            if ($domain && $domain->trashed())
            {
                $domain->restore();
            }

            Domain::updateOrCreate(
                [
                    'domain' => $accountData['domain'],
                    'server_id' => $server->id,
                ],
                [
                    'username' => $accountData['user'],
                    'plan' => $accountData['plan'],
                    'suspended' => (bool) ($accountData['suspended'] ?? false),
                    'data' => array_merge($domain?->data ?? [], $accountData),
                ],
            );

            $synced++;
        }

        return [
            'success' => true,
            'domains_synced' => $synced,
            'total_domains' => $domains->count(),
        ];
    }

    public function listPlans(Server $server): array
    {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        if ($server->usesCpanelAccountAuth())
        {
            return $this->listPlansForCpanelAccount($server);
        }

        try
        {
            $response = $this->whmRequest($server, '/json-api/listpkgs', [
                'want' => 'creatable',
            ]);

            if (! $response->successful())
            {
                return [
                    'success' => false,
                    'error' => 'API request failed: '.$response->body(),
                ];
            }

            $packages = $this->packageCatalog($response->json());

            return [
                'success' => true,
                'plans' => array_column($packages, 'name'),
                'packages' => $packages,
                'reseller_limited' => false,
            ];
        } catch (\Exception $e)
        {
            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    /**
     * @return array{success: bool, error?: string, plans?: array<int, string>, reseller_limited?: bool}
     */
    private function listPlansForCpanelAccount(Server $server): array
    {
        try
        {
            $response = $this->whmBasicAuthRequest($server, '/json-api/listpkgs', [
                'want' => 'creatable',
            ]);

            if ($response->successful())
            {
                $packages = $this->packageCatalog($response->json());

                if ($packages !== [])
                {
                    return [
                        'success' => true,
                        'plans' => array_column($packages, 'name'),
                        'packages' => $packages,
                        'reseller_limited' => false,
                    ];
                }
            }
        } catch (\Exception $e)
        {
            Log::warning('Reseller WHM listpkgs failed, falling back to account plan: '.$e->getMessage(), [
                'server_id' => $server->id,
            ]);
        }

        $result = $this->accountUapiRequest($server, 'Variables', 'get_user_information');

        if (! $result['success'])
        {
            return $result;
        }

        $plan = $result['data']['plan'] ?? null;

        return [
            'success' => true,
            'plans' => $plan ? [$plan] : [],
            'packages' => $plan ? [[
                'name' => (string) $plan,
                'quota_mb' => null,
                'unlimited' => false,
            ]] : [],
            'reseller_limited' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{name: string, quota_mb: int|null, unlimited: bool}>
     */
    private function packageCatalog(array $payload): array
    {
        $rows = [];

        if (! empty($payload['package']) && is_array($payload['package']))
        {
            $rows = $payload['package'];
        } elseif (! empty($payload['data']['pkg']) && is_array($payload['data']['pkg']))
        {
            $rows = $payload['data']['pkg'];
        }

        $packages = [];

        foreach ($rows as $row)
        {
            if (! is_array($row))
            {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));

            if ($name === '')
            {
                continue;
            }

            $quota = $row['QUOTA'] ?? $row['quota'] ?? null;
            $unlimited = is_string($quota) && strtolower(trim($quota)) === 'unlimited';
            $quotaMb = is_numeric($quota) ? (int) $quota : null;

            $packages[] = [
                'name' => $name,
                'quota_mb' => $unlimited ? null : $quotaMb,
                'unlimited' => $unlimited,
            ];
        }

        return $packages;
    }

    public function createAccount(
        Server $server,
        string $username,
        string $domain,
        string $plan,
        string $password,
        ?string $contactEmail = null,
    ): array {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        $params = [
            'username' => $username,
            'domain' => $domain,
            'plan' => $plan,
            'password' => $password,
            'mxcheck' => 0,
        ];

        if ($contactEmail)
        {
            $params['contactemail'] = $contactEmail;
        }

        try
        {
            $response = $server->usesCpanelAccountAuth()
                ? $this->whmBasicAuthRequest($server, '/json-api/createacct', $params)
                : $this->whmRequest($server, '/json-api/createacct', $params);

            if (! $response->successful())
            {
                Log::warning('cPanel createacct HTTP error', [
                    'server_id' => $server->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                $payload = $response->json();

                return [
                    'success' => false,
                    'error' => $this->extractWhmErrorMessage(
                        is_array($payload) ? $payload : [],
                        $response->body(),
                    ),
                ];
            }

            $payload = $response->json();

            if (! is_array($payload))
            {
                return [
                    'success' => false,
                    'error' => 'WHM returned an invalid response while creating the hosting account.',
                ];
            }

            if (! $this->isWhmJsonApiSuccessful($payload))
            {
                Log::warning('cPanel createacct rejected', [
                    'server_id' => $server->id,
                    'domain' => $domain,
                    'username' => $username,
                    'response' => $payload,
                ]);

                return [
                    'success' => false,
                    'error' => $this->extractWhmErrorMessage($payload),
                ];
            }

            return ['success' => true];
        } catch (\Exception $e)
        {
            Log::error('cPanel createacct failed: '.$e->getMessage(), [
                'server_id' => $server->id,
                'domain' => $domain,
                'username' => $username,
                'plan' => $plan,
            ]);

            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    public function changeAccountPassword(Server $server, Domain $domain, string $password): array
    {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        $username = trim((string) $domain->username);
        if ($username === '')
        {
            return [
                'success' => false,
                'error' => 'Domain does not have a cPanel username.',
            ];
        }

        $params = [
            'user' => $username,
            'pass' => $password,
            'password' => $password,
            'db_pass_update' => 1,
        ];

        try
        {
            $response = $server->usesCpanelAccountAuth()
                ? $this->whmBasicAuthRequest($server, '/json-api/passwd', $params)
                : $this->whmRequest($server, '/json-api/passwd', $params);

            if (! $response->successful())
            {
                Log::warning('cPanel passwd HTTP error', [
                    'server_id' => $server->id,
                    'domain' => $domain->domain,
                    'username' => $username,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                $payload = $response->json();

                return [
                    'success' => false,
                    'error' => $this->extractWhmErrorMessage(
                        is_array($payload) ? $payload : [],
                        $response->body(),
                    ),
                ];
            }

            $payload = $response->json();

            if (! is_array($payload) || ! $this->isWhmJsonApiSuccessful($payload))
            {
                Log::warning('cPanel passwd rejected', [
                    'server_id' => $server->id,
                    'domain' => $domain->domain,
                    'username' => $username,
                    'response' => $payload,
                ]);

                return [
                    'success' => false,
                    'error' => $this->extractWhmErrorMessage(is_array($payload) ? $payload : []),
                ];
            }

            return ['success' => true];
        } catch (\Exception $e)
        {
            Log::error('cPanel passwd failed: '.$e->getMessage(), [
                'server_id' => $server->id,
                'domain' => $domain->domain,
                'username' => $username,
            ]);

            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    /**
     * One-time WHM login URL for the account's cPanel or Webmail.
     *
     * @return array{success: bool, error?: string, url?: string}
     */
    public function createUserSession(Server $server, string $username, string $service): array
    {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        $username = trim($username);

        if ($username === '')
        {
            return [
                'success' => false,
                'error' => 'Domain does not have a cPanel username.',
            ];
        }

        if (! in_array($service, ['cpaneld', 'webmaild'], true))
        {
            return [
                'success' => false,
                'error' => 'Unsupported session service.',
            ];
        }

        $params = [
            'api.version' => 1,
            'user' => $username,
            'service' => $service,
        ];

        try
        {
            $response = $server->usesCpanelAccountAuth()
                ? $this->whmBasicAuthRequest($server, '/json-api/create_user_session', $params)
                : $this->whmRequest($server, '/json-api/create_user_session', $params);

            if (! $response->successful())
            {
                $payload = $response->json();

                return [
                    'success' => false,
                    'error' => $this->safeSessionError($this->extractWhmErrorMessage(
                        is_array($payload) ? $payload : [],
                    )),
                ];
            }

            $payload = $response->json();

            if (! is_array($payload) || ! $this->isWhmJsonApiSuccessful($payload))
            {
                return [
                    'success' => false,
                    'error' => $this->safeSessionError($this->extractWhmErrorMessage(is_array($payload) ? $payload : [])),
                ];
            }

            $url = $payload['data']['url'] ?? null;

            if (! is_string($url) || ! $this->isTrustedSessionUrl($server, $url))
            {
                return [
                    'success' => false,
                    'error' => 'WHM no devolvió una URL de acceso válida.',
                ];
            }

            return [
                'success' => true,
                'url' => $url,
            ];
        } catch (\Exception $e)
        {
            Log::error('cPanel create_user_session failed: '.$e->getMessage(), [
                'server_id' => $server->id,
                'username' => $username,
                'service' => $service,
            ]);

            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    public function setAccountSuspended(Server $server, Domain $domain, bool $suspended): array
    {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        $path = $suspended ? '/json-api/suspendacct' : '/json-api/unsuspendacct';
        $params = [
            'user' => $domain->username,
        ];

        if ($suspended)
        {
            $params['reason'] = 'Suspended from Humano';
        }

        try
        {
            $response = $server->usesCpanelAccountAuth()
                ? $this->whmBasicAuthRequest($server, $path, $params)
                : $this->whmRequest($server, $path, $params);

            if (! $response->successful())
            {
                $payload = $response->json();

                return [
                    'success' => false,
                    'error' => $this->extractWhmErrorMessage(
                        is_array($payload) ? $payload : [],
                        $response->body(),
                    ),
                ];
            }

            $payload = $response->json();

            if (! is_array($payload) || ! $this->isWhmJsonApiSuccessful($payload))
            {
                Log::warning('cPanel account suspension rejected', [
                    'server_id' => $server->id,
                    'domain' => $domain->domain,
                    'username' => $domain->username,
                    'suspended' => $suspended,
                    'response' => $payload,
                ]);

                return [
                    'success' => false,
                    'error' => $this->extractWhmErrorMessage(is_array($payload) ? $payload : []),
                ];
            }

            return ['success' => true];
        } catch (\Exception $e)
        {
            Log::error('cPanel account suspension failed: '.$e->getMessage(), [
                'server_id' => $server->id,
                'domain' => $domain->domain,
                'username' => $domain->username,
                'suspended' => $suspended,
            ]);

            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    public function ensureSpfRecord(Server $server, Domain $domain, string $spfRecord): array
    {
        if ($spfRecord === '')
        {
            return [
                'success' => false,
                'error' => 'SPF record is not configured for this server',
            ];
        }

        $existing = $this->getSpfTxtRecords($server, $domain);

        if (! $existing['success'])
        {
            return $existing;
        }

        foreach ($existing['records'] as $record)
        {
            $text = (string) ($record['text'] ?? '');

            if ($text !== '' && \App\Helpers\DnsHelper::spfIncludesRevisionAlpha($text))
            {
                return ['success' => true];
            }
        }

        $targetSpf = $spfRecord;

        if (($existing['records'][0]['text'] ?? '') !== '')
        {
            $targetSpf = $this->mergeSpfInclude((string) $existing['records'][0]['text'], $spfRecord);
        }

        $edits = [];

        foreach ($existing['records'] as $record)
        {
            if ($record['line'] === null)
            {
                continue;
            }

            $edits[] = [
                'action' => 'remove',
                'line' => $record['line'],
            ];
        }

        $edits[] = [
            'action' => 'add',
            'record_type' => 'TXT',
            'dname' => $domain->domain.'.',
            'ttl' => 14400,
            'txtdata' => $targetSpf,
        ];

        return $this->uapiRequest($server, $domain, 'DNS', 'mass_edit_zone', [
            'zone' => $domain->domain,
            'serial' => time(),
            'edit' => $edits,
        ], expectData: false);
    }

    /**
     * @return array{success: bool, error?: string, records?: array<int, array{line: int|null, text: string}>}
     */
    private function getSpfTxtRecords(Server $server, Domain $domain): array
    {
        $result = $this->uapiRequest($server, $domain, 'DNS', 'parse_zone', [
            'zone' => $domain->domain,
        ]);

        if (! $result['success'])
        {
            return $result;
        }

        $apex = strtolower(rtrim($domain->domain, '.')).'.';

        $records = collect($result['data'] ?? [])
            ->filter(function (array $record) use ($apex)
            {
                $type = strtoupper((string) ($record['record_type'] ?? $record['type'] ?? ''));
                $name = strtolower(rtrim((string) ($record['dname'] ?? $record['name'] ?? ''), '.').'.');

                if ($type !== 'TXT')
                {
                    return false;
                }

                return $name === $apex || $name === '@';
            })
            ->map(function (array $record)
            {
                $text = (string) ($record['txtdata'] ?? $record['record'] ?? $record['text'] ?? '');

                return [
                    'line' => $record['line'] ?? null,
                    'text' => trim($text, '"'),
                ];
            })
            ->filter(fn (array $record) => stripos($record['text'], 'v=spf1') === 0)
            ->values()
            ->all();

        return [
            'success' => true,
            'records' => $records,
        ];
    }

    private function mergeSpfInclude(string $existing, string $fallbackRecord): string
    {
        if (\App\Helpers\DnsHelper::spfIncludesRevisionAlpha($existing))
        {
            return $existing;
        }

        $include = \App\Helpers\DnsHelper::REVISION_ALPHA_SPF_INCLUDE;

        if (preg_match('/\s(~all|-all|\?all)\s*$/i', $existing, $matches, PREG_OFFSET_CAPTURE))
        {
            return substr($existing, 0, $matches[0][1]).' '.$include.' '.$matches[0][0];
        }

        return trim($existing).' '.$include.' -all';
    }

    public function changePlan(Server $server, Domain $domain, string $plan): array
    {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        $params = [
            'api.version' => 1,
            'user' => $domain->username,
            'pkg' => $plan,
        ];

        try
        {
            $result = $this->executeWhmJsonApi($server, '/json-api/changepackage', $params);

            if (! ($result['success'] ?? false))
            {
                $result = $this->executeWhmJsonApi($server, '/json-api/modifyacct', $params);
            }

            if (! ($result['success'] ?? false))
            {
                Log::warning('cPanel plan change rejected', [
                    'server_id' => $server->id,
                    'domain' => $domain->domain,
                    'username' => $domain->username,
                    'plan' => $plan,
                    'error' => $result['error'] ?? null,
                ]);

                return [
                    'success' => false,
                    'error' => $this->localizePlanChangeError($result['error'] ?? 'No se pudo actualizar el plan.'),
                ];
            }

            $domain->update(['plan' => $plan]);

            return ['success' => true];
        } catch (\Exception $e)
        {
            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    public function getSpfRecords(Server $server, Domain $domain): array
    {
        return $this->getSpfTxtRecords($server, $domain);
    }

    public function getAccountDiskUsage(Server $server, Domain $domain): array
    {
        $result = $this->uapiRequest($server, $domain, 'Quota', 'get_quota_info');
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];

        if (($result['success'] ?? false) && (isset($data['megabytes_used']) || isset($data['megabyte_limit'])))
        {
            $usedMb = (float) ($data['megabytes_used'] ?? 0);
            $underLimit = (bool) ($data['under_megabyte_limit'] ?? true);
            $limitMb = $underLimit ? (float) ($data['megabyte_limit'] ?? 0) : null;
            $unlimited = ! $underLimit || $limitMb <= 0;

            return [
                'success' => true,
                'used_mb' => $usedMb,
                'limit_mb' => $unlimited ? null : $limitMb,
                'unlimited' => $unlimited,
                'usage_percent' => $this->calculateUsagePercent($usedMb, $limitMb, $unlimited),
            ];
        }

        $fromData = $this->diskUsageFromDomainData($domain);

        if ($fromData !== null)
        {
            return [
                'success' => true,
                ...$fromData,
            ];
        }

        return $result['success'] ?? false
            ? [
                'success' => false,
                'error' => 'El servidor no devolvió la capacidad de la cuenta.',
            ]
            : $result;
    }

    /**
     * @return array{used_mb: float, limit_mb: float|null, unlimited: bool, usage_percent: int}|null
     */
    private function diskUsageFromDomainData(Domain $domain): ?array
    {
        $data = $domain->data ?? [];
        $used = $data['disk_used'] ?? $data['diskused'] ?? null;
        $limit = $data['disk_limit'] ?? $data['disklimit'] ?? null;

        if ($used === null && $limit === null)
        {
            return null;
        }

        $usedMb = $this->megabytesFromWhmValue($used) ?? 0.0;
        $limitMb = $this->megabytesFromWhmValue($limit);
        $unlimited = $limitMb === null;

        return [
            'used_mb' => $usedMb,
            'limit_mb' => $limitMb,
            'unlimited' => $unlimited,
            'usage_percent' => $this->calculateUsagePercent($usedMb, $limitMb, $unlimited),
        ];
    }

    private function megabytesFromWhmValue(mixed $value): ?float
    {
        if ($value === null || $value === '')
        {
            return null;
        }

        if (is_string($value) && strtolower(trim($value)) === 'unlimited')
        {
            return null;
        }

        if (is_numeric($value))
        {
            $number = (float) $value;

            return $number <= 0 ? null : $number;
        }

        if (! is_string($value) || ! preg_match('/^\s*([\d.]+)\s*([kmgt])?/i', $value, $matches))
        {
            return null;
        }

        $number = (float) $matches[1];
        $unit = strtolower($matches[2] ?? 'm');

        $megabytes = match ($unit)
        {
            'k' => $number / 1024,
            'g' => $number * 1024,
            't' => $number * 1024 * 1024,
            default => $number,
        };

        return $megabytes <= 0 ? null : $megabytes;
    }

    private function calculateUsagePercent(float $usedMb, ?float $limitMb, bool $unlimited): int
    {
        if ($unlimited || $limitMb === null || $limitMb <= 0)
        {
            return 0;
        }

        return (int) min(100, round(($usedMb / $limitMb) * 100));
    }

    public function listEmailAccounts(Server $server, Domain $domain): array
    {
        $result = $this->uapiRequest($server, $domain, 'Email', 'list_pops_with_disk');

        if (! $result['success'])
        {
            return $result;
        }

        $emails = collect($result['data'] ?? [])
            ->map(fn (array $row) => $this->formatEmailAccountRow($row))
            ->values()
            ->all();

        return [
            'success' => true,
            'emails' => $emails,
        ];
    }

    public function changeEmailPassword(Server $server, Domain $domain, string $email, string $password): array
    {
        $localPart = str_contains($email, '@') ? explode('@', $email, 2)[0] : $email;

        return $this->uapiRequest($server, $domain, 'Email', 'passwd_pop', [
            'email' => $localPart,
            'domain' => $domain->domain,
            'password' => $password,
        ], expectData: false);
    }

    public function changeEmailQuota(Server $server, Domain $domain, string $email, int $quotaMb): array
    {
        $localPart = str_contains($email, '@') ? explode('@', $email, 2)[0] : $email;

        return $this->uapiRequest($server, $domain, 'Email', 'edit_pop_quota', [
            'email' => $localPart,
            'domain' => $domain->domain,
            'quota' => $quotaMb,
        ], expectData: false);
    }

    public function phpVersion(Server $server, Domain $domain): array
    {
        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        try
        {
            $response = $this->whmRequest($server, '/json-api/php_get_vhost_versions', [
                'api.version' => 1,
                'api.filter.enable' => 1,
                'api.filter.a.field' => 'vhost',
                'api.filter.a.arg0' => $domain->domain,
            ]);

            if (! $response->successful())
            {
                return [
                    'success' => false,
                    'error' => 'API request failed: '.$response->body(),
                ];
            }

            $version = $this->interpretPhpVersionPayload($response->json() ?? [], (string) $domain->domain);

            if ($version === null)
            {
                return [
                    'success' => false,
                    'error' => 'No se detectó la versión PHP.',
                ];
            }

            return [
                'success' => true,
                'version' => $version,
            ];
        } catch (\Exception $e)
        {
            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    public function siteType(Server $server, Domain $domain): array
    {
        $listed = $this->uapiRequest($server, $domain, 'Fileman', 'list_files', [
            'dir' => 'public_html',
            'types' => 'file|dir',
        ]);

        if (! ($listed['success'] ?? false))
        {
            return $listed;
        }

        $rows = $listed['data'] ?? [];

        if (isset($rows['files']) && is_array($rows['files']))
        {
            $rows = $rows['files'];
        }

        $type = $this->interpretSiteFiles($this->fileNames(is_array($rows) ? $rows : []));

        if ($type === null)
        {
            return [
                'success' => false,
                'error' => 'No se detectó el tipo de sitio.',
            ];
        }

        return [
            'success' => true,
            'site_type' => $type,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function interpretPhpVersionPayload(array $payload, string $domain): ?string
    {
        $rows = $payload['data']['versions']
            ?? $payload['data']['vhosts']
            ?? $payload['data']['result']
            ?? $payload['versions']
            ?? [];

        if (! is_array($rows))
        {
            return null;
        }

        $match = null;

        foreach ($rows as $row)
        {
            if (! is_array($row))
            {
                continue;
            }

            $vhost = strtolower((string) ($row['vhost'] ?? $row['domain'] ?? ''));

            if ($vhost === strtolower($domain))
            {
                $match = $row;
                break;
            }

            $match ??= $row;
        }

        $version = is_array($match) ? ($match['version'] ?? null) : null;

        return is_string($version) ? $this->interpretPhpVersion($version) : null;
    }

    public function interpretPhpVersion(string $version): ?string
    {
        $version = trim($version);

        if ($version === '')
        {
            return null;
        }

        if (preg_match('/php\D*(\d)(\d)/i', $version, $matches) === 1)
        {
            return $matches[1].'.'.$matches[2];
        }

        if (preg_match('/(\d+\.\d+)/', $version, $matches) === 1)
        {
            return $matches[1];
        }

        return $version;
    }

    /**
     * @param  list<string>  $names
     */
    public function interpretSiteFiles(array $names): ?string
    {
        $normalized = array_map(fn (string $name): string => strtolower(basename($name)), $names);

        if (in_array('wp-config.php', $normalized, true) || in_array('wp-includes', $normalized, true))
        {
            return 'WordPress';
        }

        if (in_array('artisan', $normalized, true))
        {
            return 'Laravel';
        }

        if (in_array('index.html', $normalized, true) && ! in_array('index.php', $normalized, true))
        {
            return 'HTML estático';
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @return list<string>
     */
    private function fileNames(array $rows): array
    {
        $names = [];

        foreach ($rows as $row)
        {
            if (is_string($row) && $row !== '')
            {
                $names[] = $row;

                continue;
            }

            if (! is_array($row))
            {
                continue;
            }

            $name = $row['file'] ?? $row['name'] ?? $row['path'] ?? null;

            if (is_string($name) && $name !== '')
            {
                $names[] = $name;
            }
        }

        return $names;
    }

    public function createEmailAccount(
        Server $server,
        Domain $domain,
        string $localPart,
        string $password,
        ?int $quotaMb = null,
    ): array {
        $params = [
            'email' => $localPart,
            'password' => $password,
            'domain' => $domain->domain,
        ];

        if ($quotaMb !== null)
        {
            $params['quota'] = $quotaMb;
        }

        return $this->uapiRequest($server, $domain, 'Email', 'add_pop', $params, expectData: false);
    }

    /**
     * @return array{success: bool, error?: string, accounts?: list<array{user: string, homedir: string, type: string}>}
     */
    public function listFtpAccounts(Server $server, Domain $domain): array
    {
        $result = $this->uapiRequest($server, $domain, 'Ftp', 'list_ftp');

        if (! $result['success'])
        {
            return $result;
        }

        $accounts = collect($result['data'] ?? [])
            ->map(function (mixed $row): ?array
            {
                if (! is_array($row))
                {
                    return null;
                }

                $user = trim((string) ($row['user'] ?? $row['login'] ?? ''));
                if ($user === '')
                {
                    return null;
                }

                return [
                    'user' => $user,
                    'homedir' => trim((string) ($row['homedir'] ?? $row['dir'] ?? '')),
                    'type' => trim((string) ($row['type'] ?? '')),
                ];
            })
            ->filter()
            ->values()
            ->all();

        return [
            'success' => true,
            'accounts' => $accounts,
        ];
    }

    /**
     * @return array{success: bool, error?: string}
     */
    public function createFtpAccount(
        Server $server,
        Domain $domain,
        string $user,
        string $password,
        ?int $quotaMb = null,
        string $homedir = 'public_html',
    ): array {
        return $this->uapiRequest($server, $domain, 'Ftp', 'add_ftp', [
            'user' => $user,
            'pass' => $password,
            'domain' => $domain->domain,
            'quota' => $quotaMb ?? 0,
            'homedir' => $homedir,
        ], expectData: false);
    }

    /**
     * @return array{success: bool, error?: string}
     */
    public function changeFtpPassword(
        Server $server,
        Domain $domain,
        string $user,
        string $password,
    ): array {
        $login = str_contains($user, '@') ? explode('@', $user, 2)[0] : $user;

        return $this->uapiRequest($server, $domain, 'Ftp', 'passwd', [
            'user' => $login,
            'pass' => $password,
            'domain' => $domain->domain,
        ], expectData: false);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function formatEmailAccountRow(array $row): array
    {
        $usedMb = $this->parseEmailMegabytesUsed($row['diskused'] ?? null);
        $quotaMb = $this->parseEmailMegabytesQuota($row['diskquota'] ?? null);
        $unlimited = $quotaMb === null;

        return [
            'email' => $row['email'] ?? '',
            'diskused' => $row['diskused'] ?? null,
            'diskquota' => $row['diskquota'] ?? null,
            'diskused_mb' => $usedMb,
            'diskquota_mb' => $unlimited ? null : $quotaMb,
            'unlimited' => $unlimited,
            'usage_percent' => (! $unlimited && $quotaMb > 0)
                ? min(100, (int) round(($usedMb / $quotaMb) * 100))
                : null,
        ];
    }

    private function parseEmailMegabytesUsed(mixed $value): float
    {
        $parsed = $this->parseNumericMegabytes($value);

        return $parsed ?? 0.0;
    }

    private function parseEmailMegabytesQuota(mixed $value): ?float
    {
        if ($value === null || $value === '')
        {
            return null;
        }

        $normalized = strtolower(trim((string) $value));

        if (in_array($normalized, ['unlimited', '∞', 'none', '0', '0.00'], true))
        {
            return null;
        }

        return $this->parseNumericMegabytes($value);
    }

    private function parseNumericMegabytes(mixed $value): ?float
    {
        if ($value === null || $value === '')
        {
            return null;
        }

        $normalized = strtolower(trim((string) $value));

        if (preg_match('/^([\d.]+)\s*([kmg])?b?$/i', $normalized, $matches) === 1)
        {
            $amount = (float) $matches[1];
            $unit = strtolower($matches[2] ?? '');

            return match ($unit)
            {
                'g' => $amount * 1024,
                'k' => $amount / 1024,
                default => $amount,
            };
        }

        return is_numeric($value) ? (float) $value : null;
    }

    public function getMxRecords(Server $server, Domain $domain): array
    {
        $result = $this->uapiRequest($server, $domain, 'Email', 'list_mxs', [
            'domain' => $domain->domain,
        ]);

        if (! $result['success'])
        {
            return $result;
        }

        $records = collect($result['data'] ?? [])
            ->flatMap(function (mixed $row): array
            {
                if (! is_array($row))
                {
                    return [];
                }

                $entries = $row['entries'] ?? null;

                return is_array($entries) ? $entries : [];
            })
            ->filter(fn (mixed $entry): bool => is_array($entry) && filled($entry['mx'] ?? null))
            ->map(fn (array $entry): array => [
                'line' => null,
                'priority' => (int) ($entry['priority'] ?? 0),
                'target' => rtrim((string) $entry['mx'], '.'),
            ])
            ->sortBy('priority')
            ->values()
            ->all();

        return [
            'success' => true,
            'records' => $records,
        ];
    }

    public function updateMxRecords(Server $server, Domain $domain, array $records): array
    {
        $existing = $this->getMxRecords($server, $domain);

        if (! $existing['success'])
        {
            return $existing;
        }

        foreach ($existing['records'] as $record)
        {
            $delete = $this->uapiRequest($server, $domain, 'Email', 'delete_mx', [
                'domain' => $domain->domain,
                'exchanger' => $record['target'],
                'priority' => (int) $record['priority'],
            ], expectData: false);

            if (! ($delete['success'] ?? false))
            {
                return $delete;
            }
        }

        foreach ($records as $record)
        {
            $target = rtrim((string) ($record['target'] ?? ''), '.');

            if ($target === '')
            {
                continue;
            }

            $add = $this->uapiRequest($server, $domain, 'Email', 'add_mx', [
                'domain' => $domain->domain,
                'exchanger' => $target,
                'priority' => (int) ($record['priority'] ?? 0),
            ], expectData: false);

            if (! ($add['success'] ?? false))
            {
                return $add;
            }
        }

        return ['success' => true];
    }

    /**
     * @return array{success: bool, error?: string, domains?: Collection<int, array<string, mixed>>, reseller_limited?: bool}
     */
    private function listAccountsForCpanelAccount(Server $server): array
    {
        try
        {
            $response = $this->whmBasicAuthRequest($server, '/json-api/listaccts');

            if ($response->successful())
            {
                $data = $response->json();
                $accounts = collect($data['acct'] ?? [])->map(fn (array $account) => $this->mapAccount($account));

                if ($accounts->isNotEmpty())
                {
                    return [
                        'success' => true,
                        'domains' => $accounts,
                        'reseller_limited' => false,
                    ];
                }
            }
        } catch (\Exception $e)
        {
            Log::warning('Reseller WHM listaccts failed, falling back to account domain: '.$e->getMessage(), [
                'server_id' => $server->id,
            ]);
        }

        $result = $this->listAccountFromCpanelUser($server);

        if ($result['success'])
        {
            $result['reseller_limited'] = true;
        }

        return $result;
    }

    /**
     * @return array{success: bool, error?: string, domains?: Collection<int, array<string, mixed>>}
     */
    private function listAccountFromCpanelUser(Server $server): array
    {
        $result = $this->accountUapiRequest($server, 'Variables', 'get_user_information');

        if (! $result['success'])
        {
            return $result;
        }

        $info = $result['data'] ?? [];

        return [
            'success' => true,
            'domains' => collect([
                [
                    'domain' => $info['domain'] ?? $server->server_url,
                    'user' => $info['user'] ?? $server->username,
                    'plan' => $info['plan'] ?? null,
                    'suspended' => false,
                    'disk_used' => 0,
                    'disk_limit' => 0,
                    'email' => $info['contact_email'] ?? null,
                    'ip' => $info['ip'] ?? null,
                ],
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>
     */
    private function mapAccount(array $account): array
    {
        return [
            'domain' => $account['domain'],
            'user' => $account['user'],
            'plan' => $account['plan'] ?? $account['owner'] ?? null,
            'suspended' => (bool) ($account['suspended'] ?? false),
            'disk_used' => $account['diskused'] ?? 0,
            'disk_limit' => $account['disklimit'] ?? 0,
            'email' => $account['email'] ?? null,
            'ip' => $account['ip'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     */
    /**
     * @param  array<string, mixed>  $params
     * @return array{success: bool, error?: string}
     */
    private function executeWhmJsonApi(Server $server, string $path, array $params): array
    {
        $response = $server->usesCpanelAccountAuth()
            ? $this->whmBasicAuthRequest($server, $path, $params)
            : $this->whmRequest($server, $path, $params);

        if (! $response->successful())
        {
            $payload = $response->json();

            return [
                'success' => false,
                'error' => $this->extractWhmErrorMessage(
                    is_array($payload) ? $payload : [],
                    $response->body(),
                ),
            ];
        }

        $payload = $response->json();

        if (! is_array($payload) || ! $this->isWhmJsonApiSuccessful($payload))
        {
            return [
                'success' => false,
                'error' => $this->extractWhmErrorMessage(is_array($payload) ? $payload : []),
            ];
        }

        return ['success' => true];
    }

    private function localizePlanChangeError(string $error): string
    {
        if (stripos($error, 'Permission Denied') !== false)
        {
            return 'El servidor denegó el cambio de plan. Verifica que el reseller tenga permiso para modificar paquetes en WHM (Edit Reseller Nameservers and Privileges).';
        }

        return $error;
    }

    private function whmBasicAuthRequest(Server $server, string $path, array $query = []): \Illuminate\Http\Client\Response
    {
        $url = $this->whmBaseUrl($server).$path;

        return Http::withBasicAuth($server->username, (string) $server->getDecryptedToken())
            ->timeout(30)
            ->get($url, $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function whmRequest(Server $server, string $path, array $query = []): \Illuminate\Http\Client\Response
    {
        $url = $this->whmBaseUrl($server).$path;

        return Http::withHeaders([
            'Authorization' => $server->getWhmAuthHeader(),
        ])
            ->timeout(30)
            ->get($url, $query);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{success: bool, error?: string, data?: array<string, mixed>|array<int, mixed>}
     */
    private function accountUapiRequest(
        Server $server,
        string $module,
        string $function,
        array $params = [],
        bool $expectData = true,
    ): array {
        if (! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server password is not configured',
            ];
        }

        try
        {
            $response = Http::withBasicAuth($server->username, $server->getDecryptedToken())
                ->timeout(30)
                ->get($this->cpanelBaseUrl($server).'/execute/'.$module.'/'.$function, $params);

            if (! $response->successful())
            {
                return [
                    'success' => false,
                    'error' => 'API request failed: '.$response->body(),
                ];
            }

            $payload = $response->json();

            if ((int) ($payload['status'] ?? 0) !== 1)
            {
                $errors = $payload['errors'] ?? $payload['messages'] ?? 'Unknown cPanel API error';
                $message = is_array($errors) ? implode(', ', $errors) : (string) $errors;

                return [
                    'success' => false,
                    'error' => $message,
                ];
            }

            if (! $expectData)
            {
                return ['success' => true];
            }

            $data = $payload['data'] ?? [];

            return [
                'success' => true,
                'data' => is_array($data) ? $data : [],
            ];
        } catch (\Exception $e)
        {
            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{success: bool, error?: string, data?: array<int, mixed>}
     */
    private function whmCpanelUapiRequest(
        Server $server,
        string $cpanelUsername,
        string $module,
        string $function,
        array $params = [],
        bool $expectData = true,
    ): array {
        try
        {
            $query = array_merge([
                'cpanel_jsonapi_user' => $cpanelUsername,
                'cpanel_jsonapi_apiversion' => 3,
                'cpanel_jsonapi_module' => $module,
                'cpanel_jsonapi_func' => $function,
            ], $params);

            $response = $this->whmBasicAuthRequest($server, '/json-api/cpanel', $query);

            if (! $response->successful())
            {
                return [
                    'success' => false,
                    'error' => 'API request failed: '.$response->body(),
                ];
            }

            return $this->parseWhmCpanelUapiPayload($response->json(), $expectData);
        } catch (\Exception $e)
        {
            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, error?: string, data?: array<int, mixed>}
     */
    private function parseWhmCpanelUapiPayload(array $payload, bool $expectData): array
    {
        $result = $payload['result'] ?? $payload['cpanelresult'] ?? $payload;
        $errors = $result['errors'] ?? null;

        if (! empty($errors))
        {
            $message = is_array($errors) ? implode(', ', $errors) : (string) $errors;

            return [
                'success' => false,
                'error' => $message,
            ];
        }

        $status = $result['status'] ?? $result['event']['result'] ?? 1;

        if ((int) $status !== 1 && isset($result['error']))
        {
            return [
                'success' => false,
                'error' => (string) $result['error'],
            ];
        }

        if (! $expectData)
        {
            return ['success' => true];
        }

        return [
            'success' => true,
            'data' => $result['data'] ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{success: bool, error?: string, data?: array<int, mixed>}
     */
    private function uapiRequest(
        Server $server,
        Domain $domain,
        string $module,
        string $function,
        array $params = [],
        bool $expectData = true,
    ): array {
        if ($server->usesCpanelAccountAuth())
        {
            if ($domain->username === $server->username)
            {
                $result = $this->accountUapiRequest($server, $module, $function, $params, $expectData);

                if (! $expectData || ! $result['success'])
                {
                    return $result;
                }

                return [
                    'success' => true,
                    'data' => isset($result['data']) && array_is_list($result['data']) ? $result['data'] : [],
                ];
            }

            return $this->whmCpanelUapiRequest(
                $server,
                $domain->username,
                $module,
                $function,
                $params,
                $expectData,
            );
        }

        if (! $this->supports($server) || ! $server->hasToken())
        {
            return [
                'success' => false,
                'error' => 'Server is not configured for cPanel or missing token',
            ];
        }

        try
        {
            $query = array_merge([
                'cpanel_jsonapi_user' => $domain->username,
                'cpanel_jsonapi_apiversion' => 3,
                'cpanel_jsonapi_module' => $module,
                'cpanel_jsonapi_func' => $function,
            ], $params);

            $response = $this->whmRequest($server, '/json-api/cpanel', $query);

            if (! $response->successful())
            {
                return [
                    'success' => false,
                    'error' => 'API request failed: '.$response->body(),
                ];
            }

            return $this->parseWhmCpanelUapiPayload($response->json(), $expectData);
        } catch (\Exception $e)
        {
            Log::error('cPanel UAPI request failed: '.$e->getMessage(), [
                'server_id' => $server->id,
                'domain' => $domain->domain,
                'module' => $module,
                'function' => $function,
            ]);

            return [
                'success' => false,
                'error' => 'Connection error: '.$e->getMessage(),
            ];
        }
    }

    private function whmBaseUrl(Server $server): string
    {
        return 'https://'.$server->hostname.':'.self::WHM_PORT;
    }

    private function isTrustedSessionUrl(Server $server, string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']))
        {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $expected = strtolower((string) $server->hostname);

        if ($host === '' || $expected === '' || $host !== $expected)
        {
            return false;
        }

        $port = $parts['port'] ?? null;

        return $port === null || in_array((int) $port, [self::CPANEL_PORT, 2096], true);
    }

    private function safeSessionError(string $error): string
    {
        if ($error === '' || str_contains($error, 'session=') || str_contains(strtolower($error), 'cpsess'))
        {
            return 'No se pudo abrir la sesión en el servidor.';
        }

        return $error;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isWhmJsonApiSuccessful(array $payload): bool
    {
        if (isset($payload['metadata']['result']))
        {
            return (int) $payload['metadata']['result'] === 1;
        }

        foreach (['result', 'passwd'] as $key)
        {
            $result = $payload[$key] ?? null;

            if (! is_array($result))
            {
                continue;
            }

            if (array_is_list($result))
            {
                if ($result === [])
                {
                    return false;
                }

                foreach ($result as $item)
                {
                    if (! is_array($item) || (int) ($item['status'] ?? 0) !== 1)
                    {
                        return false;
                    }
                }

                return true;
            }

            if (isset($result['status']))
            {
                return (int) $result['status'] === 1;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractWhmErrorMessage(array $payload, ?string $fallbackBody = null): string
    {
        $messages = [];

        $metadata = $payload['metadata'] ?? [];

        if (is_array($metadata))
        {
            if (! empty($metadata['reason']))
            {
                $messages[] = (string) $metadata['reason'];
            }

            $messages = array_merge($messages, $this->normalizeWhmOutputLines($metadata['output'] ?? null));
        }

        foreach (['result', 'passwd'] as $listKey)
        {
            $result = $payload[$listKey] ?? null;

            if (is_array($result) && array_is_list($result))
            {
                foreach ($result as $item)
                {
                    if (! is_array($item))
                    {
                        continue;
                    }

                    if ((int) ($item['status'] ?? 0) !== 1 && ! empty($item['statusmsg']))
                    {
                        $messages[] = (string) $item['statusmsg'];
                    }

                    $messages = array_merge($messages, $this->normalizeWhmOutputLines($item['rawout'] ?? null));
                }
            }
        }

        $messages = array_merge($messages, $this->normalizeWhmOutputLines($payload['data']['output'] ?? null));

        foreach (['statusmsg', 'statusMsg', 'error'] as $key)
        {
            if (! empty($payload[$key]) && is_scalar($payload[$key]))
            {
                $messages[] = (string) $payload[$key];
            }
        }

        $cpanelResult = $payload['cpanelresult'] ?? null;
        $result = $payload['result'] ?? null;

        if ($cpanelResult === null && is_array($result) && ! array_is_list($result))
        {
            $cpanelResult = $result;
        }

        if (is_array($cpanelResult))
        {
            if (! empty($cpanelResult['statusmsg']) && is_scalar($cpanelResult['statusmsg']))
            {
                $messages[] = (string) $cpanelResult['statusmsg'];
            }

            if (! empty($cpanelResult['error']) && is_scalar($cpanelResult['error']))
            {
                $messages[] = (string) $cpanelResult['error'];
            }

            if (! empty($cpanelResult['errors']))
            {
                $messages = array_merge(
                    $messages,
                    $this->normalizeWhmOutputLines($cpanelResult['errors']),
                );
            }

            $messages = array_merge($messages, $this->normalizeWhmOutputLines($cpanelResult['data'] ?? null));
        }

        $message = trim(implode("\n", array_unique(array_filter(array_map(
            fn (string $line) => trim(strip_tags($line)),
            $messages,
        )))));

        if ($message !== '')
        {
            return $message;
        }

        if ($fallbackBody !== null && $fallbackBody !== '')
        {
            $decoded = json_decode($fallbackBody, true);

            if (is_array($decoded))
            {
                return $this->extractWhmErrorMessage($decoded);
            }

            return Str::limit(trim(strip_tags($fallbackBody)), 500);
        }

        return 'WHM request failed.';
    }

    /**
     * @return array<int, string>
     */
    private function normalizeWhmOutputLines(mixed $output): array
    {
        if (is_string($output))
        {
            return $output !== '' ? [trim($output)] : [];
        }

        if (! is_array($output))
        {
            return [];
        }

        if (isset($output['raw']))
        {
            return $this->normalizeWhmOutputLines($output['raw']);
        }

        $lines = [];

        foreach ($output as $line)
        {
            if (is_scalar($line))
            {
                $line = trim((string) $line);

                if ($line !== '')
                {
                    $lines[] = $line;
                }
            }
        }

        return $lines;
    }

    private function cpanelBaseUrl(Server $server): string
    {
        return 'https://'.$server->hostname.':'.self::CPANEL_PORT;
    }
}
