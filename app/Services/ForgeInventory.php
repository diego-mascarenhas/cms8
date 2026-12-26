<?php

namespace App\Services;

use App\Enums\ServerStatus;
use App\Models\Server;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class ForgeInventory
{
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

                $rows[$id] = [
                    'provider' => 'forge', 'external_id' => (string) $id, 'name' => $name, 'ip' => $ip,
                    'success' => false, 'status_id' => ServerStatus::Unknown->value,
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

        Server::withoutGlobalScope('team')->upsert(array_values($rows), ['provider', 'external_id'], ['name', 'ip']);

        return count($rows);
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
