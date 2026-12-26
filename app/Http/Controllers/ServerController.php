<?php

namespace App\Http\Controllers;

use App\DataTables\ServerCpanelDomainDataTable;
use App\DataTables\ServerDataTable;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Services\ControlPanel\ControlPanelManager;
use App\Services\ControlPanel\CpanelConnector;
use App\Services\ForgeInventory;
use App\Services\WHMService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ServerController extends Controller
{
    public function __construct(
        private ControlPanelManager $controlPanelManager,
        private WHMService $whmService,
        private CpanelConnector $cpanelConnector,
    ) {
        $this->middleware('can:access-infrastructure-modules');
    }

    public function index(ServerDataTable $dataTable)
    {
        return $dataTable->render('server.index');
    }

    public function syncForge(ForgeInventory $inventory): RedirectResponse
    {
        abort_unless(auth()->user()->hasRole('root'), 403);

        try
        {
            return to_route('server.index')->with('success', 'Servidores sincronizados: '.$inventory->sync());
        } catch (DomainException $exception)
        {
            return to_route('server.index')->with('error', $exception->getMessage());
        }
    }

    public function reboot(ForgeInventory $inventory, int $id): RedirectResponse
    {
        abort_unless(auth()->user()->hasRole('root'), 403);
        $server = Server::withoutGlobalScope('team')->whereNull('team_id')
            ->where('provider', 'forge')->whereNotNull('external_id')->findOrFail($id);

        try
        {
            $inventory->reboot($server);

            return back()->with('success', 'Forge aceptó el reinicio de '.$server->name.'.');
        } catch (DomainException $exception)
        {
            return back()->with('error', $exception->getMessage());
        }
    }

    public function updatePhp(ForgeInventory $inventory, int $id, int $phpVersion): RedirectResponse
    {
        abort_unless(auth()->user()->hasRole('root'), 403);
        $server = Server::withoutGlobalScope('team')->whereNull('team_id')
            ->where('provider', 'forge')->whereNotNull('external_id')->findOrFail($id);

        try
        {
            $version = $inventory->updatePhp($server, (string) $phpVersion);

            return back()->with('success', 'Forge aceptó la actualización de PHP '.$version.' en '.$server->name.'.');
        } catch (DomainException $exception)
        {
            return back()->with('error', $exception->getMessage());
        }
    }

    public function create(): View
    {
        $data = new Server;

        return view('server.form', compact('data'));
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->filled('server_url'))
        {
            $request->merge(['server_url' => Server::normalizeHostname($request->input('server_url'))]);
        }

        $validated = $request->validate([
            'name' => 'required|string',
            'ip' => 'nullable|string|ip',
            'server_url' => 'required|string|unique:servers,server_url',
            'username' => 'required|string',
            'control_panel' => 'required|in:none,cpanel,plesk',
            'auth_mode' => 'nullable|in:whm,cpanel_user',
            'encrypted_token' => 'nullable|string',
        ]);

        $validated['success'] = false;
        $validated['status_id'] = ServerStatus::Unknown->value;
        $validated['data'] = $this->buildServerData($request, []);
        $validated['team_id'] = auth()->user()?->currentTeam?->id;

        $server = Server::create($validated);

        return redirect()->route('server.show', $server->id)
            ->with('success', 'Server created successfully.');
    }

    public function show(Server $server, ServerCpanelDomainDataTable $domainDataTable, ForgeInventory $inventory): View|JsonResponse
    {
        if ($server->provider === 'forge' && $server->external_id)
        {
            abort_unless(auth()->user()->hasRole('root'), 404);

            try
            {
                $detail = $inventory->details($server);
                $type = $detail['attributes']['type'] ?? null;
                $server->update(['data' => [
                    'monitors' => $detail['monitors'],
                    'type' => is_string($type) && filled($type) ? $type : ($server->data['type'] ?? null),
                    'ssh_port' => is_numeric($detail['attributes']['ssh_port'] ?? null) ? (int) $detail['attributes']['ssh_port'] : ($server->data['ssh_port'] ?? 22),
                    'reboot_required' => $detail['reboot_required'],
                    'php_updates' => $detail['php_updates'],
                ]]);

                return view('server.forge-show', [
                    'server' => $server,
                    'detail' => $detail,
                    'forgeError' => null,
                ]);
            } catch (DomainException $exception)
            {
                return view('server.forge-show', [
                    'server' => $server,
                    'detail' => ['attributes' => [], 'sites' => [], 'monitors' => [], 'queues' => [], 'schedulers' => [], 'backups' => [], 'php_versions' => [], 'php_updates' => [], 'reboot_required' => null],
                    'forgeError' => $exception->getMessage(),
                ]);
            }
        }

        $activeDomains = $server->domains()->where('suspended', false)->count();
        $suspendedDomains = $server->domains()->where('suspended', true)->count();

        return $domainDataTable
            ->forServer($server)
            ->render('server.show', [
                'server' => $server,
                'activeDomains' => $activeDomains,
                'suspendedDomains' => $suspendedDomains,
            ]);
    }

    public function edit(Server $server): View
    {
        $data = $server;

        return view('server.form', compact('server', 'data'));
    }

    public function update(Request $request, Server $server): RedirectResponse
    {
        if ($request->filled('server_url'))
        {
            $request->merge(['server_url' => Server::normalizeHostname($request->input('server_url'))]);
        }

        $validated = $request->validate([
            'name' => 'required|string',
            'ip' => 'nullable|string|ip',
            'server_url' => [
                'required',
                'string',
                Rule::unique('servers')->ignore($server->id),
            ],
            'username' => 'required|string',
            'control_panel' => 'required|in:none,cpanel,plesk',
            'auth_mode' => 'nullable|in:whm,cpanel_user',
            'encrypted_token' => 'nullable|string',
        ]);

        if (empty($validated['encrypted_token']))
        {
            unset($validated['encrypted_token']);
        }

        $validated['data'] = $this->buildServerData($request, $server->data ?? []);

        $server->update($validated);

        return redirect()->route('server.show', $server->id)
            ->with('success', 'Server updated successfully.');
    }

    public function destroy(Server $server): RedirectResponse
    {
        $domainCount = $server->domains()->count();

        if ($domainCount > 0)
        {
            return redirect()->route('server.show', $server->id)
                ->with('error', "Cannot delete server: {$domainCount} domains are using this server.");
        }

        $server->delete();

        return redirect()->route('server.index')
            ->with('success', 'Server deleted successfully.');
    }

    public function testConnection(Server $server): RedirectResponse
    {
        try
        {
            if (! $this->controlPanelManager->supports($server))
            {
                return redirect()->route('server.show', $server->id)
                    ->with('warning', 'Connection test is only available for cPanel and Plesk servers.');
            }

            if ($server->control_panel === 'plesk')
            {
                $result = $this->controlPanelManager->forServer($server)->testConnection($server);

                return redirect()->route('server.show', $server->id)
                    ->with($result['success'] ? 'success' : 'warning', $result['error'] ?? 'Plesk connection test completed.');
            }

            if (! $server->hasToken())
            {
                return redirect()->route('server.show', $server->id)
                    ->with('error', 'Cannot test connection: credentials are not configured.');
            }

            if ($server->usesCpanelAccountAuth())
            {
                $result = $this->cpanelConnector->testConnection($server);

                $server->update([
                    'success' => $result['success'],
                    'status_id' => $result['success'] ? ServerStatus::Active->value : ServerStatus::Error->value,
                    'data' => array_merge($server->data ?? [], [
                        'last_connection_test' => now()->toIso8601String(),
                        'connection_status' => $result['success'] ? 'Success' : 'Failed',
                        'account_domain' => $result['domain'] ?? null,
                        'account_plan' => $result['plan'] ?? null,
                    ]),
                ]);

                $message = $result['success']
                    ? 'cPanel account connected. Domain: '.($result['domain'] ?? 'unknown')
                    : ($result['error'] ?? 'Connection failed');

                return redirect()->route('server.show', $server->id)
                    ->with($result['success'] ? 'success' : 'error', $message);
            }

            $url = "https://{$server->hostname}:2087";
            $response = Http::withHeaders([
                'Authorization' => $server->getWhmAuthHeader(),
            ])
                ->timeout(30)
                ->get($url.'/json-api/version');

            if ($response->successful())
            {
                $versionData = $response->json();

                $server->update([
                    'success' => true,
                    'status_id' => ServerStatus::Active->value,
                    'data' => array_merge($server->data ?? [], [
                        'last_connection_test' => now()->toIso8601String(),
                        'connection_status' => 'Success',
                        'api_version' => $versionData['version'] ?? null,
                        'build' => $versionData['build'] ?? null,
                        'server_hostname' => $versionData['hostname'] ?? null,
                        'test_response_time' => $response->transferStats ?
                            round($response->transferStats->getTransferTime() * 1000, 2).'ms' : null,
                    ]),
                ]);

                $message = 'Connection successful!';
                if (isset($versionData['version']))
                {
                    $message .= " WHM Version: {$versionData['version']}";
                }

                return redirect()->route('server.show', $server->id)
                    ->with('success', $message);
            }

            $server->update([
                'success' => false,
                'status_id' => ServerStatus::Error->value,
                'data' => array_merge($server->data ?? [], [
                    'last_connection_test' => now()->toIso8601String(),
                    'connection_status' => 'Failed',
                    'error_code' => $response->status(),
                    'error_response' => $response->body(),
                ]),
            ]);

            return redirect()->route('server.show', $server->id)
                ->with('error', 'Connection failed (HTTP '.$response->status().')');
        } catch (\Illuminate\Http\Client\ConnectionException $e)
        {
            $server->update([
                'success' => false,
                'status_id' => ServerStatus::Error->value,
                'data' => array_merge($server->data ?? [], [
                    'last_connection_test' => now()->toIso8601String(),
                    'connection_status' => 'Connection Failed',
                    'connection_error' => $e->getMessage(),
                ]),
            ]);

            return redirect()->route('server.show', $server->id)
                ->with('error', 'Connection failed: Network error');
        } catch (\Exception $e)
        {
            Log::error('Error testing server connection: '.$e->getMessage(), [
                'server_id' => $server->id,
            ]);

            return redirect()->route('server.show', $server->id)
                ->with('error', 'Unexpected error during connection test: '.$e->getMessage());
        }
    }

    public function plans(Server $server): JsonResponse
    {
        if ($server->control_panel !== 'cpanel')
        {
            return response()->json([
                'success' => false,
                'message' => 'Hosting plans are only available for cPanel servers',
                'plans' => [],
            ], 400);
        }

        if (! $server->hasToken())
        {
            return response()->json([
                'success' => false,
                'message' => 'Server credentials are not configured',
                'plans' => [],
            ], 400);
        }

        $result = $this->controlPanelManager->forServer($server)->listPlans($server);

        if (! ($result['success'] ?? false))
        {
            return response()->json([
                'success' => false,
                'message' => $result['error'] ?? 'Failed to load hosting plans',
                'plans' => [],
            ], 500);
        }

        return response()->json([
            'success' => true,
            'plans' => $result['plans'] ?? [],
            'limited_to_account' => (bool) ($result['reseller_limited'] ?? false),
        ]);
    }

    public function syncDomains(Server $server): JsonResponse
    {
        if ($server->control_panel !== 'cpanel')
        {
            return response()->json([
                'success' => false,
                'message' => 'Domain sync is only available for cPanel servers',
            ], 400);
        }

        if (! $server->hasToken())
        {
            return response()->json([
                'success' => false,
                'message' => 'Server token is not configured',
            ], 400);
        }

        try
        {
            $result = $this->whmService->syncDomainsFromServer($server);

            if ($result['success'])
            {
                return response()->json([
                    'success' => true,
                    'message' => "Successfully synced {$result['domains_synced']} domains",
                    'domains_synced' => $result['domains_synced'],
                    'total_domains' => $result['total_domains'],
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => $result['error'] ?? 'Failed to sync domains',
            ], 500);
        } catch (\Exception $e)
        {
            Log::error('Error syncing domains: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Internal server error',
            ], 500);
        }
    }

    /**
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function buildServerData(Request $request, array $existing): array
    {
        $data = $existing;

        if ($request->input('control_panel') === 'cpanel')
        {
            $data['auth_mode'] = $request->input('auth_mode', $existing['auth_mode'] ?? 'whm');
        } else
        {
            unset($data['auth_mode']);
        }

        return $data;
    }
}
