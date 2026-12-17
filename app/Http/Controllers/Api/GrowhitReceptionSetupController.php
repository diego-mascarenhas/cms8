<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\StoreGrowhitMailboxRequest;
use App\Models\Mailbox;
use App\Models\Team;
use App\Services\TeamWhatsAppChatPresentation;
use App\Support\WhatsAppDriver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class GrowhitReceptionSetupController extends Controller
{
    public function line(Request $request): JsonResponse
    {
        return response()->json($this->linePayload(EnsureGrowhitWorkspace::activeTeam($request->user())));
    }

    public function connect(Request $request): JsonResponse
    {
        $team = EnsureGrowhitWorkspace::activeTeam($request->user());
        $this->authorize('update', $team);
        $action = $request->string('action')->toString();
        abort_unless(in_array($action, ['warmup', 'refresh'], true), 422);
        abort_unless(WhatsAppDriver::isLocal($team), 422, 'Esta línea no se vincula con un código QR.');

        $base = $team->getWhatsAppServiceBaseUrl();
        abort_if($base === '', 422, 'El servicio de WhatsApp no está configurado para este equipo.');

        $url = $base.'/'.$action.'?team_id='.$team->id;

        try
        {
            $response = Http::timeout($action === 'warmup' ? 15 : 10)->connectTimeout(3)->get($url);
        } catch (\Throwable)
        {
            abort(503, 'No se pudo contactar el servicio de WhatsApp.');
        }

        abort_unless($response->successful(), 502, 'El servicio de WhatsApp no respondió.');

        return response()->json($this->linePayload($team));
    }

    public function mailbox(StoreGrowhitMailboxRequest $request): JsonResponse
    {
        $team = EnsureGrowhitWorkspace::activeTeam($request->user());
        $this->authorize('create', [Mailbox::class, $team]);
        $mailbox = $team->mailboxes()->create([
            ...$request->safe()->only(['name', 'host', 'port', 'encryption', 'username', 'password', 'protocol', 'folder', 'signature']),
            'user_id' => null,
        ]);

        return response()->json([
            'id' => $mailbox->id,
            'name' => $mailbox->name,
            'username' => $mailbox->username,
        ], 201);
    }

    /**
     * @return array{driver: string, connected: bool, status: string, number: string|null, qr: string|null}
     */
    private function linePayload(Team $team): array
    {
        $presentation = TeamWhatsAppChatPresentation::resolveForTeam($team);
        $status = $presentation['whatsappStatus'] ?? null;
        $connected = (bool) $presentation['teamWhatsAppIsConnected'];
        $state = is_array($status) ? (string) ($status['status'] ?? 'disconnected') : 'disconnected';

        return [
            'driver' => $presentation['whatsappDriver'],
            'connected' => $connected,
            'status' => $state,
            'number' => $presentation['teamWhatsAppNumberFormatted'],
            'qr' => WhatsAppDriver::isLocal($team) && ! $connected && $state !== 'unreachable' ? $this->qr($team) : null,
        ];
    }

    private function qr(Team $team): ?string
    {
        $base = $team->getWhatsAppServiceBaseUrl();
        if ($base === '')
        {
            return null;
        }

        $url = $base.'/qr.png?team_id='.$team->id.'&link_token='.urlencode($team->generateWhatsAppLinkToken());

        try
        {
            $response = Http::timeout(8)->connectTimeout(3)->get($url);
        } catch (\Throwable)
        {
            return null;
        }

        $body = $response->body();
        if (! $response->successful() || strlen($body) < 100)
        {
            return null;
        }

        return base64_encode($body);
    }
}
