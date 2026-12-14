<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Email;
use App\Models\Team;
use App\Models\Ticket;
use App\Services\Mail\MailInboxService;
use App\Services\TeamInboundAssistantPolicy;
use App\Services\WhatsApp\WhatsAppChatArchiveService;
use App\Services\WhatsApp\WhatsAppInboxContactStarter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class GrowhitInboxController extends Controller
{
    public function __invoke(Request $request, MailInboxService $mail, WhatsAppChatArchiveService $archives, TeamInboundAssistantPolicy $policy): JsonResponse
    {
        $user = $request->user();
        $team = $user->currentTeam;
        $number = preg_replace('/\D/', '', (string) $team->getWhatsAppFrom());
        $hasMail = $team->mailboxes()->visibleTo($user)->exists();
        $emails = $hasMail ? $mail->applyFolderFilter($mail->baseQuery($team, $user), 'inbox')
            ->limit(5)->get(['id', 'from_address', 'subject', 'message_date', 'created_at', 'seen'])
            ->map(fn (Email $email): array => [
                'id' => $email->id, 'from' => Str::limit((string) $email->from_address, 100),
                'preview' => Str::limit($email->subject ?: '(Sin asunto)', 140),
                'at' => ($email->message_date ?? $email->created_at)?->toISOString(), 'unread' => ! $email->seen,
            ]) : [];

        $tickets = $user->can('viewAny', Ticket::class) ? Ticket::query()
            ->forApiViewer($team, $user)->where('status', 'open')
            ->with('user:id,name')->latest('created_at')->latest('id')->limit(5)
            ->get(['id', 'user_id', 'subject', 'created_at'])
            ->filter(fn (Ticket $ticket): bool => $user->can('view', $ticket))
            ->values()->map(fn (Ticket $ticket): array => [
                'id' => $ticket->id, 'from' => Str::limit($ticket->user?->name ?: 'Solicitante', 100),
                'preview' => Str::limit($ticket->subject, 140), 'at' => $ticket->created_at?->toISOString(),
            ]) : null;

        return response()->json([
            'emails' => $hasMail ? $emails : null,
            'whatsapp' => $number !== '' ? $this->recentWhatsApp($team, $number, $archives, $policy) : null,
            'tickets' => $tickets,
        ]);
    }

    /** @return list<array{id: int, from: string, preview: string, at: ?string, unread: bool}> */
    private function recentWhatsApp(Team $team, string $number, WhatsAppChatArchiveService $archives, TeamInboundAssistantPolicy $policy): array
    {
        $archived = $archives->archivedPhoneSet($team->id);
        $messages = Conversation::query()->where('channel', 'whatsapp')->where('direction', 'inbound')
            ->whereNull('deleted_at')->where('status', '!=', 'deleted')
            ->where(function (Builder $query) use ($number): void
            {
                $query->where('to', $number)->orWhere('to', 'like', $number.':%');
            })
            ->orderByDesc('id')->limit(50)->get(['id', 'from', 'body', 'created_at', 'status']);
        $items = [];
        foreach ($messages as $message)
        {
            $phone = WhatsAppInboxContactStarter::normalizeInboxPhone($message->from);
            if ($phone === '' || $phone === $number || isset($archived[$phone]) || $policy->isBlacklistedWhatsAppPhone($team, $phone))
            {
                continue;
            }
            $items[] = [
                'id' => $message->id, 'from' => '+'.$phone,
                'preview' => Str::limit($message->inboxPreview() ?: 'Adjunto', 140),
                'at' => $message->created_at?->toISOString(), 'unread' => $message->status === 'received',
            ];
            if (count($items) === 5)
            {
                break;
            }
        }

        return $items;
    }
}
