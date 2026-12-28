<?php

namespace App\Http\Controllers;

use App\Exceptions\WhatsAppSessionWindowClosedException;
use App\Http\Requests\SharedWhatsAppReplyRequest;
use App\Http\Requests\UpdateWhatsAppContactAssistantRequest;
use App\Http\Requests\UpdateWhatsAppShareAlwaysRequest;
use App\Models\Conversation;
use App\Models\Team;
use App\Models\User;
use App\Services\UserResolverService;
use App\Services\WhatsApp\LocalWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppCustomerServiceWindow;
use App\Services\WhatsApp\WhatsAppInboxTextSender;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class SharedWhatsAppController extends Controller
{
    private function authorizeSource(Team $team): void
    {
        $user = auth()->user();
        abort_unless($user->currentTeam?->is($team) && $user->ownsTeam($team), 403);
        $this->authorize('update', $team);
    }

    public function share(Team $team, int $target, string $number): RedirectResponse
    {
        $this->authorizeSource($team);
        abort_unless($team->eligibleWhatsAppTargets()->whereKey($target)->exists(), 403);
        abort_unless($team->shareableWhatsAppNumber() === $number, 409);
        $team->whatsappTargets()->syncWithoutDetaching([$target => [
            'shared_by' => auth()->id(),
            'line_number' => $number,
        ]]);

        return to_route('team-settings.edit', [$team, 'chat']);
    }

    public function revoke(Team $team, int $target): RedirectResponse
    {
        $this->authorizeSource($team);
        $team->whatsappTargets()->detach($target);

        return to_route('team-settings.edit', [$team, 'chat']);
    }

    public function updateAlways(UpdateWhatsAppShareAlwaysRequest $request, Team $team): RedirectResponse
    {
        $this->authorizeSource($team);
        $team->setSetting('whatsapp_share_always', $request->boolean('always') ? '1' : '0', [
            'group' => 'chat',
            'type' => 'checkbox',
        ]);

        return to_route('team-settings.edit', [$team, 'chat']);
    }

    private function line(Team $team, int $source, string $number, ?string $phone = null): Team
    {
        $line = $team->sharedWhatsAppLines()->firstWhere('id', $source);
        abort_unless($line && $line->pivot->line_number === $number, 404);
        abort_if($phone !== null && ! $line->sharedWhatsAppPeers()->containsStrict($phone), 404);

        return $line;
    }

    private function workspace(int $workspace): Team
    {
        $user = auth()->user();
        $team = $user->currentTeam;
        abort_unless($team && $team->id === $workspace && $team->canReadSharedWhatsApp($user), 403);

        return $team;
    }

    private function messages(string $number, ?string $phone = null): Builder
    {
        return Conversation::query()->where('channel', 'whatsapp')->whereNull('deleted_at')
            ->where(function (Builder $query) use ($number, $phone): void
            {
                foreach (['inbound' => ['to', 'from'], 'outbound' => ['from', 'to']] as $direction => [$local, $peer])
                {
                    $query->orWhere(function (Builder $row) use ($direction, $local, $peer, $number, $phone): void
                    {
                        $row->where('direction', $direction)->where($local, $number);
                        if ($phone !== null)
                        {
                            $row->where($peer, $phone);
                        }
                    });
                }
            });
    }

    public function show(int $workspace, int $source, string $number, ?string $phone = null): View|JsonResponse|RedirectResponse
    {
        $team = $this->workspace($workspace);
        $line = $this->line($team, $source, $number, $phone);
        if ($phone === null)
        {
            return to_route('chat.index');
        }

        $messages = $this->messages($number, $phone)->oldest()->oldest('id')->get();
        abort_if($messages->isEmpty(), 404);
        $unread = $messages->where('direction', 'inbound')->where('status', 'received');
        if ($unread->isNotEmpty())
        {
            Conversation::query()->whereKey($unread->modelKeys())->where('status', 'received')->update(['status' => 'read']);
            \Illuminate\Support\Facades\Cache::forget('inbound_received_count_team_'.$source);
        }
        $session = ['open' => app(WhatsAppCustomerServiceWindow::class)->isOpen($phone, $number), 'allow_override' => false];
        $assistant = null;
        if ((! request()->expectsJson() || request()->routeIs('api.chat.shared.show')) && auth()->user()->canManageTeam($line))
        {
            $line->load('settings');
            $assistant = app(ChatController::class)->whatsAppThreadAssistantMetaForDigits($line, $phone);
        }

        if (request()->expectsJson() || request()->routeIs('api.chat.shared.show'))
        {
            $messageUsers = User::withTrashed()->whereIn('id', $messages->pluck('user_id')->filter()->unique())->get()->keyBy('id');
            $chat = app(ChatController::class);

            return response()->json([
                'thread_assistant' => $assistant,
                'messages' => $messages->map(fn (Conversation $message): array => [
                    ...$message->only(['id', 'from', 'to', 'direction', 'created_at', 'status', 'user_id', 'channel']),
                    'body' => $message->inboxPreview(),
                    'client_message_id' => $message->metadata['client_message_id'] ?? null,
                    'media' => $message->isDeleted() ? [] : ($message->media ?? []),
                    ...$chat->whatsAppThreadSenderPresentation($message, $messageUsers),
                ]),
                'whatsapp_session' => $session,
                'shared_team_name' => $line->name,
            ])->header('Cache-Control', 'no-store');
        }

        $teamName = $line->name;

        return app(ChatController::class)->index(compact('workspace', 'source', 'number', 'phone', 'messages', 'session', 'assistant', 'teamName'));
    }

    private function gateway(Team $line): LocalWhatsAppGateway
    {
        return new LocalWhatsAppGateway($line->getWhatsAppServiceBaseUrl(), config('whatsapp.local.webhook_secret'), $line->id);
    }

    private function connected(LocalWhatsAppGateway $gateway, string $number): ?bool
    {
        $status = $gateway->getConnectionStatus();
        if (($status['status'] ?? 'unreachable') === 'unreachable')
        {
            return null;
        }

        return in_array($status['status'], ['connected', 'open'], true)
            && preg_replace('/\D/', '', (string) ($status['number'] ?? '')) === $number;
    }

    public function status(int $workspace, int $source, string $number): JsonResponse
    {
        $line = $this->line($this->workspace($workspace), $source, $number);

        return response()->json(['connected' => $this->connected($this->gateway($line), $number)])
            ->header('Cache-Control', 'no-store');
    }

    public function updateAssistant(UpdateWhatsAppContactAssistantRequest $request, int $workspace, int $source, string $number, string $phone): JsonResponse
    {
        $line = $this->line($this->workspace($workspace), $source, $number, $phone);
        abort_unless($request->user()->canManageTeam($line), 403);
        abort_unless($request->validated('phone') === $phone, 422);
        abort_unless($this->messages($number, $phone)->exists(), 404);
        $contact = app(UserResolverService::class)->findContactInTeamByPhone($source, $phone);
        abort_unless($contact, 404);
        $line->load('settings');

        return app(ChatController::class)->saveWhatsAppAssistantPreference($request, $line, $phone, $contact);
    }

    private function replyError(string $message): RedirectResponse|JsonResponse
    {
        if (request()->routeIs('api.chat.shared.reply'))
        {
            return response()->json(['message' => $message], 422);
        }

        return back()->withInput()->withErrors(['message' => $message]);
    }

    public function reply(SharedWhatsAppReplyRequest $request, int $workspace, int $source, string $number, string $phone): RedirectResponse|JsonResponse
    {
        $team = $this->workspace($workspace);
        $line = $this->line($team, $source, $number, $phone);
        $thread = $this->messages($number, $phone);
        abort_unless($thread->exists(), 404);

        $gateway = $this->gateway($line);
        if (! $this->connected($gateway, $number))
        {
            return $this->replyError(__('La línea original no está conectada.'));
        }

        try
        {
            $window = app(WhatsAppCustomerServiceWindow::class);
            if (! $window->isOpen($phone, $number))
            {
                throw new WhatsAppSessionWindowClosedException;
            }
            $sender = app(WhatsAppInboxTextSender::class);
            $result = $sender->send(
                $gateway,
                $source,
                auth()->id(),
                $phone,
                $request->validated('message'),
                $request->validated('client_message_id'),
                ['shared_workspace_id' => $workspace],
            );
            if (! $sender->accepted($result))
            {
                return $this->replyError(__('La línea omitió el envío.'));
            }
        } catch (WhatsAppSessionWindowClosedException)
        {
            return $this->replyError(__('La ventana de respuesta de esta línea está cerrada.'));
        } catch (\Throwable $exception)
        {
            report($exception);

            return $this->replyError(__('No se pudo confirmar el envío. Revisá el chat antes de reintentar.'));
        }

        if ($request->routeIs('api.chat.shared.reply'))
        {
            return response()->json(['success' => true]);
        }

        return to_route('chat.shared.show', [$workspace, $source, $number, $phone]);
    }
}
