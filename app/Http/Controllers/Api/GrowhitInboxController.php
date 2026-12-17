<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactSource;
use App\Models\Conversation;
use App\Models\Email;
use App\Models\Team;
use App\Models\Ticket;
use App\Services\Mail\MailInboxService;
use App\Services\TeamInboundAssistantPolicy;
use App\Services\WhatsApp\WhatsAppChatArchiveService;
use App\Services\WhatsApp\WhatsAppInboxContactStarter;
use App\Support\MailComposeReplyForward;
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
                'id' => $email->id, 'from' => (string) $email->from_address,
                'preview' => Str::limit($email->subject ?: '(Sin asunto)', 140),
                'at' => ($email->message_date ?? $email->created_at)?->toISOString(), 'unread' => ! $email->seen,
            ])->all() : [];

        $tickets = $user->can('viewAny', Ticket::class) ? Ticket::query()
            ->forApiViewer($team, $user)->where('status', 'open')
            ->with('user:id,name,email')->latest('created_at')->latest('id')->limit(5)
            ->get(['id', 'user_id', 'subject', 'created_at'])
            ->filter(fn (Ticket $ticket): bool => $user->can('view', $ticket))
            ->values()->map(fn (Ticket $ticket): array => [
                'user_id' => $ticket->user_id, 'email' => $ticket->user?->email,
                'id' => $ticket->id, 'from' => Str::limit($ticket->user?->name ?: 'Solicitante', 100),
                'preview' => Str::limit($ticket->subject, 140), 'at' => $ticket->created_at?->toISOString(),
            ])->all() : null;

        return response()->json([
            'emails' => $hasMail ? $this->withContactNames($team, $emails, 'email') : null,
            'whatsapp' => $number !== '' ? $this->withContactNames($team, $this->recentWhatsApp($team, $number, $archives, $policy), 'phone') : null,
            'tickets' => $tickets === null ? null : $this->withContactNames($team, $tickets, 'user_id'),
        ]);
    }

    private function withContactNames(Team $team, array $items, string $field): array
    {
        if (! $items)
        {
            return [];
        }

        $tickets = $field === 'user_id';
        $field = $tickets ? 'email' : $field;
        $userIds = $tickets ? array_column($items, 'user_id') : [];
        $candidates = [];
        foreach ($items as $index => $item)
        {
            if ($tickets)
            {
                $candidates[$index] = [strtolower(trim((string) $item['email']))];
                unset($items[$index]['email'], $items[$index]['user_id']);

                continue;
            }
            if ($field === 'email')
            {
                $address = MailComposeReplyForward::extractEmailAddress($item['from']);
                $candidates[$index] = [$address];
                if (mb_strlen($item['from']) > 100)
                {
                    $items[$index]['from'] = $address;
                }

                continue;
            }

            $digits = ltrim($item['from'], '+');
            $candidates[$index] = (new Contact(['phone' => $digits]))->whatsAppDigitCandidates();
            if (strlen($digits) === 11 && str_starts_with($digits, '34'))
            {
                $candidates[$index][] = substr($digits, 2);
            } elseif (strlen($digits) === 9)
            {
                $candidates[$index][] = '34'.$digits;
            }
        }

        $values = array_unique(array_filter(array_merge(...$candidates)));
        $contacts = Contact::query()->where('team_id', $team->id);
        $sources = ContactSource::query()->whereIn('source_id', $field === 'email' ? [1] : [2, 3])
            ->whereIn('contact_id', (clone $contacts)->select('id'));
        $expression = $field === 'email' ? 'LOWER(email)' : 'phone';
        $sourceExpression = $field === 'email' ? 'LOWER(value)' : 'value';
        $sources = $sources->whereIn($sources->raw($sourceExpression), $values)->orderBy('contact_id')->get();
        $matches = $contacts->where(function (Builder $query) use ($expression, $values, $sources, $userIds): void
        {
            $query->whereIn($query->raw($expression), $values)->orWhereIn('id', $sources->pluck('contact_id'))->orWhereIn('user_id', $userIds);
        })->orderBy('id')->get(['id', 'name', 'surname', 'user_id', $field])->keyBy('id');

        $names = [];
        foreach ($matches as $contact)
        {
            $name = trim($contact->name.' '.$contact->surname);
            if ($tickets && $name !== '' && $contact->user_id)
            {
                $names['user:'.$contact->user_id] ??= $name;
            }
            if ($name !== '' && filled($contact->{$field}))
            {
                $names[strtolower($contact->{$field})] ??= $name;
            }
        }
        foreach ($sources as $source)
        {
            $contact = $matches->get($source->contact_id);
            $name = trim($contact?->name.' '.$contact?->surname);
            if ($name !== '')
            {
                $names[strtolower($source->value)] ??= $name;
            }
        }
        foreach ($candidates as $index => $keys)
        {
            if ($tickets)
            {
                array_unshift($keys, 'user:'.$userIds[$index]);
            }
            foreach ($keys as $key)
            {
                if (isset($names[$key]))
                {
                    $items[$index]['contactName'] = Str::limit($names[$key], 100);
                    break;
                }
            }
        }

        return $items;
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
