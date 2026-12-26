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
    public function __construct(private ReverseDns $reverseDns) {}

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
            $rows[$id]['data'] = json_encode(['monitors' => $this->monitors((string) $id)]);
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
     * @return array{attributes: array<string, mixed>, sites: list<array<string, mixed>>, monitors: list<array<string, mixed>>}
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

        return [
            'attributes' => $attributes,
            'sites' => $this->sites($server->external_id),
            'monitors' => $this->monitors((string) $server->external_id),
        ];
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
}
