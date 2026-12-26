<?php

namespace App\Services;

use App\Enums\ServerStatus;
use App\Models\Server;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class ForgeInventory
{
    public function __construct(
        private ReverseDns $reverseDns,
        private PhpReleaseCatalog $phpReleases,
        private ForgeRebootCheck $rebootCheck,
    ) {}

    private function client(): PendingRequest
    {
        $organization = config('services.forge.organization');
        $token = config('services.forge.token');
        if (blank($organization) || blank($token))
        {
            throw new DomainException('Configurá FORGE_API_TOKEN y FORGE_ORGANIZATION.');
        }

        return Http::baseUrl('https://forge.laravel.com/api/orgs/'.rawurlencode($organization))
            ->withToken($token)->accept('application/vnd.api+json')->withoutRedirecting()->timeout(15);
    }

    public function sync(): int
    {
        $rows = [];
        $types = [];
        $ports = [];
        $seen = [];
        $cursor = null;
        $previousUrls = Server::withoutGlobalScope('team')->where('provider', 'forge')->pluck('server_url', 'external_id');
        $takenUrls = Server::withoutGlobalScope('team')->whereNotNull('server_url')
            ->get(['provider', 'external_id', 'server_url'])
            ->mapWithKeys(fn (Server $server): array => [$server->server_url => $server->provider.'|'.$server->external_id]);
        do
        {
            try
            {
                $response = $this->client()->get('servers', $cursor === null ? [] : ['page[cursor]' => $cursor]);
            } catch (ConnectionException)
            {
                throw new DomainException('No se pudo conectar con Forge.');
            }

            $items = $response->json('data');
            if (! $response->ok() || ! is_array($items) || ! array_is_list($items))
            {
                throw new DomainException('No se pudo leer el inventario de Forge.');
            }

            foreach ($items as $item)
            {
                $id = $item['id'] ?? null;
                $name = $item['attributes']['name'] ?? null;
                $ip = $item['attributes']['ip_address'] ?? null;
                if ((! is_string($id) && ! is_int($id)) || ! preg_match('/^[1-9]\d*$/D', (string) $id) || ! is_string($name) || blank($name)
                    || ($ip !== null && ! filter_var($ip, FILTER_VALIDATE_IP)))
                {
                    throw new DomainException('Forge devolvió un servidor inválido.');
                }

                $status = $this->status($item['attributes']);
                $types[$id] = is_string($item['attributes']['type'] ?? null) && filled($item['attributes']['type'])
                    ? $item['attributes']['type']
                    : null;
                $ports[$id] = is_numeric($item['attributes']['ssh_port'] ?? null) ? (int) $item['attributes']['ssh_port'] : 22;
                $rows[$id] = [
                    'provider' => 'forge', 'external_id' => (string) $id, 'name' => $name, 'ip' => $ip,
                    'server_url' => $this->reverseUrl(is_string($ip) ? $ip : null, (string) $id, $previousUrls, $takenUrls),
                    'success' => $status === ServerStatus::Active,
                    'status_id' => $status->value,
                ];
            }

            $cursor = $response->json('meta.next_cursor');
            if ($cursor !== null && (! is_string($cursor) || blank($cursor) || isset($seen[$cursor])))
            {
                throw new DomainException('Paginación inválida en Forge.');
            }
            if ($cursor !== null)
            {
                $seen[$cursor] = true;
            }
        } while ($cursor !== null);

        foreach ($rows as $id => $row)
        {
            $inspection = $this->rebootCheck->inspect(is_string($row['ip'] ?? null) ? $row['ip'] : null, $ports[$id] ?? 22);
            $phpVersions = $this->phpVersions((string) $id, $inspection['php_packages']);
            $rows[$id]['data'] = json_encode([
                'monitors' => $this->monitors((string) $id),
                'type' => $types[$id] ?? null,
                'ssh_port' => $ports[$id] ?? 22,
                'reboot_required' => $inspection['reboot_required'],
                'php_updates' => $this->phpUpdates($phpVersions),
            ]);
        }

        Server::withoutGlobalScope('team')->upsert(array_values($rows), ['provider', 'external_id'], ['name', 'ip', 'server_url', 'status_id', 'success', 'data']);

        return count($rows);
    }

    /**
     * @param  Collection<string, string|null>  $previousUrls
     * @param  Collection<string, string>  $takenUrls
     */
    private function reverseUrl(?string $ip, string $externalId, Collection $previousUrls, Collection $takenUrls): ?string
    {
        $hostname = $this->reverseDns->lookup($ip);
        if ($hostname === null)
        {
            $hostname = $previousUrls->get($externalId);
        }

        if (! is_string($hostname) || $hostname === '')
        {
            return null;
        }

        $owner = $takenUrls->get($hostname);
        if ($owner !== null && $owner !== 'forge|'.$externalId)
        {
            return null;
        }

        $takenUrls->put($hostname, 'forge|'.$externalId);

        return $hostname;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function status(array $attributes): ServerStatus
    {
        if (($attributes['revoked'] ?? false) === true)
        {
            return ServerStatus::Inactive;
        }

        if (($attributes['is_ready'] ?? false) !== true)
        {
            return ServerStatus::Maintenance;
        }

        return match ($attributes['connection_status'] ?? null)
        {
            'successful' => ServerStatus::Active,
            'failed' => ServerStatus::Error,
            default => ServerStatus::Unknown,
        };
    }

    /**
     * @return array{attributes: array<string, mixed>, sites: list<array<string, mixed>>, monitors: list<array<string, mixed>>, queues: list<array<string, mixed>>, schedulers: list<array<string, mixed>>, backups: list<array<string, mixed>>, php_versions: list<array<string, mixed>>, php_updates: list<array<string, mixed>>, reboot_required: bool|null}
     */
    public function details(Server $server): array
    {
        if ($server->provider !== 'forge' || ! ctype_digit((string) $server->external_id))
        {
            throw new DomainException('El servidor no tiene un identificador válido de Forge.');
        }

        try
        {
            $response = $this->client()->get('servers/'.$server->external_id);
        } catch (ConnectionException)
        {
            throw new DomainException('No se pudo conectar con Forge.');
        }

        $attributes = $response->json('data.attributes');
        if (! $response->ok() || ! is_array($attributes) || (string) $response->json('data.id') !== (string) $server->external_id)
        {
            throw new DomainException('No se pudo leer el detalle del servidor en Forge.');
        }

        $serverId = (string) $server->external_id;
        $port = is_numeric($attributes['ssh_port'] ?? null) ? (int) $attributes['ssh_port'] : (int) ($server->data['ssh_port'] ?? 22);
        $ip = is_string($attributes['ip_address'] ?? null) ? $attributes['ip_address'] : $server->ip;
        $inspection = $this->rebootCheck->inspect(is_string($ip) ? $ip : null, $port > 0 ? $port : 22);
        $phpVersions = $this->phpVersions($serverId, $inspection['php_packages']);

        return [
            'attributes' => $attributes,
            'sites' => $this->sites($serverId),
            'monitors' => $this->monitors($serverId),
            'queues' => $this->queues($serverId),
            'schedulers' => $this->schedulers($serverId),
            'backups' => $this->backups($serverId),
            'php_versions' => $phpVersions,
            'php_updates' => $this->phpUpdates($phpVersions),
            'reboot_required' => $inspection['reboot_required'],
        ];
    }

    /**
     * @param  list<array{version: string, installed: string|null, candidate: string|null}>  $packages
     * @return list<array{id: string, version: string, patch_version: string|null, package_version: string|null, status: string|null, update_available: bool, latest: string|null}>
     */
    public function phpVersions(string $serverId, array $packages = []): array
    {
        $packagesByVersion = [];
        foreach ($packages as $package)
        {
            $packagesByVersion[$package['version']] = $package;
        }

        $versions = [];
        $seen = [];
        $cursor = null;
        do
        {
            try
            {
                $response = $this->client()->get('servers/'.$serverId.'/php/versions', $cursor === null ? [] : ['page[cursor]' => $cursor]);
            } catch (ConnectionException)
            {
                throw new DomainException('No se pudo conectar con Forge.');
            }

            $items = $response->json('data');
            if (! $response->ok() || ! is_array($items) || ! array_is_list($items))
            {
                throw new DomainException('No se pudieron leer las versiones de PHP del servidor.');
            }

            foreach ($items as $item)
            {
                $id = $item['id'] ?? null;
                $attributes = $item['attributes'] ?? null;
                if ((! is_string($id) && ! is_int($id)) || ! preg_match('/^[1-9]\d*$/D', (string) $id)
                    || ! is_array($attributes) || ! is_string($attributes['version'] ?? null))
                {
                    throw new DomainException('Forge devolvió una versión de PHP inválida.');
                }

                $version = [
                    'id' => (string) $id,
                    'version' => $attributes['version'],
                    'patch_version' => is_string($attributes['patch_version'] ?? null) ? $attributes['patch_version'] : null,
                    'package_version' => is_string($attributes['package_version'] ?? null) ? $attributes['package_version'] : null,
                    'status' => is_string($attributes['status'] ?? null) ? $attributes['status'] : null,
                ];
                $package = $packagesByVersion[$version['version']] ?? null;
                $sshUpdate = is_array($package) && $this->phpReleases->packageUpdateAvailable($package['installed'], $package['candidate']);
                $version['update_available'] = ($version['status'] ?? 'installed') === 'installed'
                    && ($sshUpdate || $this->phpReleases->updateAvailable($version));
                $version['latest'] = $sshUpdate
                    ? $this->phpReleases->normalizePackage($package['candidate'] ?? null)
                    : ($this->phpReleases->latestPatch($version['version']) ?? $version['patch_version']);
                $versions[] = $version;
            }

            $cursor = $response->json('meta.next_cursor');
            if ($cursor !== null && (! is_string($cursor) || blank($cursor) || isset($seen[$cursor])))
            {
                throw new DomainException('Paginación inválida en Forge.');
            }
            if ($cursor !== null)
            {
                $seen[$cursor] = true;
            }
        } while ($cursor !== null);

        return $versions;
    }

    /**
     * @param  list<array<string, mixed>>  $versions
     * @return list<array<string, mixed>>
     */
    public function phpUpdates(array $versions): array
    {
        return array_values(array_filter($versions, fn (array $version): bool => ($version['update_available'] ?? false) === true));
    }

    /**
     * @return list<array{type: string, operator: string|null, threshold: int|float|null, minutes: int|null, status: string|null, state: string|null, state_changed_at: string|null}>
     */
    public function monitors(string $serverId): array
    {
        $monitors = [];
        $seen = [];
        $cursor = null;
        do
        {
            try
            {
                $response = $this->client()->get('servers/'.$serverId.'/monitors', $cursor === null ? [] : ['page[cursor]' => $cursor]);
            } catch (ConnectionException)
            {
                throw new DomainException('No se pudo conectar con Forge.');
            }

            $items = $response->json('data');
            if (! $response->ok() || ! is_array($items) || ! array_is_list($items))
            {
                throw new DomainException('No se pudieron leer las alertas del servidor.');
            }

            foreach ($items as $item)
            {
                $attributes = $item['attributes'] ?? null;
                if (! is_array($attributes) || ! is_string($attributes['type'] ?? null) || ! is_string($attributes['state'] ?? null))
                {
                    throw new DomainException('Forge devolvió una alerta inválida.');
                }

                $monitors[] = [
                    'type' => $attributes['type'],
                    'operator' => is_string($attributes['operator'] ?? null) ? $attributes['operator'] : null,
                    'threshold' => is_numeric($attributes['threshold'] ?? null) ? $attributes['threshold'] + 0 : null,
                    'minutes' => is_numeric($attributes['minutes'] ?? null) ? (int) $attributes['minutes'] : null,
                    'status' => is_string($attributes['status'] ?? null) ? $attributes['status'] : null,
                    'state' => $attributes['state'],
                    'state_changed_at' => is_string($attributes['state_changed_at'] ?? null) ? $attributes['state_changed_at'] : null,
                ];
            }

            $cursor = $response->json('meta.next_cursor');
            if ($cursor !== null && (! is_string($cursor) || blank($cursor) || isset($seen[$cursor])))
            {
                throw new DomainException('Paginación inválida en Forge.');
            }
            if ($cursor !== null)
            {
                $seen[$cursor] = true;
            }
        } while ($cursor !== null);

        return $monitors;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sites(string $serverId): array
    {
        $sites = [];
        $seen = [];
        $cursor = null;
        do
        {
            try
            {
                $response = $this->client()->get('servers/'.$serverId.'/sites', $cursor === null ? [] : ['page[cursor]' => $cursor]);
            } catch (ConnectionException)
            {
                throw new DomainException('No se pudo conectar con Forge.');
            }

            $items = $response->json('data');
            if (! $response->ok() || ! is_array($items) || ! array_is_list($items))
            {
                throw new DomainException('No se pudieron leer los sitios del servidor.');
            }

            foreach ($items as $item)
            {
                $attributes = $item['attributes'] ?? null;
                if (! is_array($attributes) || ! is_string($attributes['name'] ?? null))
                {
                    throw new DomainException('Forge devolvió un sitio inválido.');
                }

                $sites[] = [
                    'name' => $attributes['name'],
                    'status' => is_string($attributes['status'] ?? null) ? $attributes['status'] : null,
                    'url' => is_string($attributes['url'] ?? null) ? $attributes['url'] : null,
                    'php_version' => is_string($attributes['php_version'] ?? null) ? $attributes['php_version'] : null,
                    'https' => ($attributes['https'] ?? false) === true,
                    'repository' => is_array($attributes['repository'] ?? null) ? ($attributes['repository']['url'] ?? null) : null,
                    'branch' => is_array($attributes['repository'] ?? null) ? ($attributes['repository']['branch'] ?? null) : null,
                ];
            }

            $cursor = $response->json('meta.next_cursor');
            if ($cursor !== null && (! is_string($cursor) || blank($cursor) || isset($seen[$cursor])))
            {
                throw new DomainException('Paginación inválida en Forge.');
            }
            if ($cursor !== null)
            {
                $seen[$cursor] = true;
            }
        } while ($cursor !== null);

        return $sites;
    }

    /**
     * @return list<array{command: string, user: string|null, directory: string|null, processes: int|null, status: string|null}>
     */
    private function queues(string $serverId): array
    {
        return $this->collection('servers/'.$serverId.'/background-processes', 'No se pudieron leer las colas del servidor.', 'Forge devolvió una cola inválida.', function (array $attributes): array
        {
            if (! is_string($attributes['command'] ?? null) || blank($attributes['command']))
            {
                throw new DomainException('Forge devolvió una cola inválida.');
            }

            return [
                'command' => $attributes['command'],
                'user' => is_string($attributes['user'] ?? null) ? $attributes['user'] : null,
                'directory' => is_string($attributes['directory'] ?? null) ? $attributes['directory'] : null,
                'processes' => is_numeric($attributes['processes'] ?? null) ? (int) $attributes['processes'] : null,
                'status' => is_string($attributes['status'] ?? null) ? $attributes['status'] : null,
            ];
        });
    }

    /**
     * @return list<array{name: string, command: string|null, user: string|null, frequency: string|null, cron: string|null, status: string|null, next_run_time: string|null}>
     */
    private function schedulers(string $serverId): array
    {
        return $this->collection('servers/'.$serverId.'/scheduled-jobs', 'No se pudieron leer los schedulers del servidor.', 'Forge devolvió un scheduler inválido.', function (array $attributes): array
        {
            if (! is_string($attributes['name'] ?? null) || blank($attributes['name']))
            {
                throw new DomainException('Forge devolvió un scheduler inválido.');
            }

            return [
                'name' => $attributes['name'],
                'command' => is_string($attributes['command'] ?? null) ? $attributes['command'] : null,
                'user' => is_string($attributes['user'] ?? null) ? $attributes['user'] : null,
                'frequency' => is_string($attributes['frequency'] ?? null) ? $attributes['frequency'] : null,
                'cron' => is_string($attributes['cron'] ?? null) ? $attributes['cron'] : null,
                'status' => is_string($attributes['status'] ?? null) ? $attributes['status'] : null,
                'next_run_time' => is_string($attributes['next_run_time'] ?? null) ? $attributes['next_run_time'] : null,
            ];
        });
    }

    /**
     * @return list<array{name: string, provider: string|null, bucket: string|null, directory: string|null, schedule: string|null, status: string|null, retention: int|null, next_run_time: string|null}>
     */
    private function backups(string $serverId): array
    {
        return $this->collection('servers/'.$serverId.'/database/backups', 'No se pudieron leer los backups del servidor.', 'Forge devolvió un backup inválido.', function (array $attributes): array
        {
            if (! is_string($attributes['name'] ?? null) || blank($attributes['name']))
            {
                throw new DomainException('Forge devolvió un backup inválido.');
            }

            return [
                'name' => $attributes['name'],
                'provider' => is_string($attributes['provider'] ?? null) ? $attributes['provider'] : null,
                'bucket' => is_string($attributes['bucket'] ?? null) ? $attributes['bucket'] : null,
                'directory' => is_string($attributes['directory'] ?? null) ? $attributes['directory'] : null,
                'schedule' => is_string($attributes['displayable_schedule'] ?? null) ? $attributes['displayable_schedule'] : (is_string($attributes['schedule'] ?? null) ? $attributes['schedule'] : null),
                'status' => is_string($attributes['status'] ?? null) ? $attributes['status'] : null,
                'retention' => is_numeric($attributes['retention'] ?? null) ? (int) $attributes['retention'] : null,
                'next_run_time' => is_string($attributes['next_run_time'] ?? null) ? $attributes['next_run_time'] : null,
            ];
        });
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $map
     * @return list<array<string, mixed>>
     */
    private function collection(string $path, string $failure, string $invalid, callable $map): array
    {
        $rows = [];
        $seen = [];
        $cursor = null;
        do
        {
            try
            {
                $response = $this->client()->get($path, $cursor === null ? [] : ['page[cursor]' => $cursor]);
            } catch (ConnectionException)
            {
                throw new DomainException('No se pudo conectar con Forge.');
            }

            $items = $response->json('data');
            if (! $response->ok() || ! is_array($items) || ! array_is_list($items))
            {
                throw new DomainException($failure);
            }

            foreach ($items as $item)
            {
                $attributes = $item['attributes'] ?? null;
                if (! is_array($attributes))
                {
                    throw new DomainException($invalid);
                }

                $rows[] = $map($attributes);
            }

            $cursor = $response->json('meta.next_cursor');
            if ($cursor !== null && (! is_string($cursor) || blank($cursor) || isset($seen[$cursor])))
            {
                throw new DomainException('Paginación inválida en Forge.');
            }
            if ($cursor !== null)
            {
                $seen[$cursor] = true;
            }
        } while ($cursor !== null);

        return $rows;
    }

    public function reboot(Server $server): void
    {
        if ($server->provider !== 'forge' || ! ctype_digit((string) $server->external_id))
        {
            throw new DomainException('El servidor no tiene un identificador válido de Forge.');
        }

        try
        {
            $response = $this->client()->post('servers/'.$server->external_id.'/actions', ['action' => 'reboot']);
        } catch (ConnectionException)
        {
            throw new DomainException('No se confirmó el reinicio. Revisá Forge antes de volver a intentarlo.');
        }

        if ($response->status() !== 202)
        {
            throw new DomainException('Forge no confirmó la solicitud de reinicio.');
        }
    }

    public function updatePhp(Server $server, string $phpVersionId): string
    {
        if ($server->provider !== 'forge' || ! ctype_digit((string) $server->external_id) || ! ctype_digit($phpVersionId))
        {
            throw new DomainException('El servidor no tiene un identificador válido de Forge.');
        }

        try
        {
            $current = $this->client()->get('servers/'.$server->external_id.'/php/versions/'.$phpVersionId);
        } catch (ConnectionException)
        {
            throw new DomainException('No se pudo conectar con Forge.');
        }

        $version = $current->json('data.attributes.version');
        if (! $current->ok() || (string) $current->json('data.id') !== $phpVersionId || ! is_string($version) || blank($version))
        {
            throw new DomainException('No se pudo leer la versión de PHP en Forge.');
        }

        try
        {
            $response = $this->client()->put('servers/'.$server->external_id.'/php/versions/'.$phpVersionId);
        } catch (ConnectionException)
        {
            throw new DomainException('No se confirmó la actualización de PHP. Revisá Forge antes de volver a intentarlo.');
        }

        if ($response->status() !== 202)
        {
            throw new DomainException('Forge no confirmó la actualización de PHP.');
        }

        return $version;
    }
}
