<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\Conversation;
use App\Models\MessageDelivery;
use App\Models\Team;
use App\Services\DailyTeamDigestMetricsCollector;
use App\Services\WhatsApp\WhatsAppCustomerServiceWindow;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ContactLastTouchService
{
    public function __construct(
        private readonly DailyTeamDigestMetricsCollector $digestCollector,
        private readonly WhatsAppCustomerServiceWindow $whatsAppWindow,
    ) {}

    /**
     * @return array{
     *     contact_id: int,
     *     name: string,
     *     last_inbound: ?array{at: string, channel: string, summary: string},
     *     last_outbound: ?array{at: string, channel: string, summary: string},
     *     days_since_inbound: ?int,
     *     days_since_outbound: ?int
     * }
     */
    public function forContact(Team $team, Contact $contact): array
    {
        $inbound = $this->lastInbound($team, $contact);
        $outbound = $this->lastOutbound($team, $contact);

        return [
            'contact_id' => (int) $contact->id,
            'name' => trim($contact->name.' '.($contact->surname ?? '')),
            'last_inbound' => $inbound,
            'last_outbound' => $outbound,
            'days_since_inbound' => $this->daysSince($inbound['at'] ?? null),
            'days_since_outbound' => $this->daysSince($outbound['at'] ?? null),
        ];
    }

    /**
     * @return list<array{
     *     id: int,
     *     name: string,
     *     email: string,
     *     phone: string,
     *     last_at: ?string,
     *     channel: ?string,
     *     days_since: ?int,
     *     url: string
     * }>
     */
    public function listByTouch(
        Team $team,
        string $direction,
        int $days,
        string $mode = 'stale',
        int $limit = 20,
    ): array {
        $direction = $direction === 'inbound' ? 'inbound' : 'outbound';
        $mode = $mode === 'recent' ? 'recent' : 'stale';
        $days = max(1, min(365, $days));
        $limit = max(1, min(40, $limit));
        $cutoff = now()->subDays($days);

        $contacts = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'surname', 'email', 'phone', 'data']);

        if ($contacts->isEmpty())
        {
            return [];
        }

        $lastByContactId = $direction === 'inbound'
            ? $this->bulkLastInbound($team, $contacts)
            : $this->bulkLastOutbound($team, $contacts);

        $matched = [];
        foreach ($contacts as $contact)
        {
            if (! $contact instanceof Contact)
            {
                continue;
            }

            $touch = $lastByContactId[(int) $contact->id] ?? null;
            $at = isset($touch['at']) ? $this->parseAt((string) $touch['at']) : null;

            $include = $mode === 'stale'
                ? ($at === null || $at->lt($cutoff))
                : ($at !== null && $at->gte($cutoff));

            if (! $include)
            {
                continue;
            }

            $matched[] = [
                'id' => (int) $contact->id,
                'name' => trim($contact->name.' '.($contact->surname ?? '')),
                'email' => (string) ($contact->email ?: ''),
                'phone' => $contact->phone ? (string) $contact->phone : '',
                'last_at' => $at?->toDateTimeString(),
                'channel' => isset($touch['channel']) ? (string) $touch['channel'] : null,
                'days_since' => $at !== null ? $this->daysSince($at->toIso8601String()) : null,
                'url' => '/contact/'.$contact->id,
            ];

            if (count($matched) >= $limit)
            {
                break;
            }
        }

        return $matched;
    }

    /**
     * @return ?array{at: string, channel: string, summary: string}
     */
    private function lastInbound(Team $team, Contact $contact): ?array
    {
        $candidates = [];

        $phone = $this->digits((string) ($contact->phone ?? ''));
        if ($phone !== '')
        {
            $at = $this->whatsAppWindow->lastInboundAt($phone);
            if ($at !== null)
            {
                $candidates[] = [
                    'at' => $at->toIso8601String(),
                    'channel' => 'whatsapp',
                    'summary' => 'Último WhatsApp entrante',
                ];
            }
        }

        return $this->newest($candidates);
    }

    /**
     * @return ?array{at: string, channel: string, summary: string}
     */
    private function lastOutbound(Team $team, Contact $contact): ?array
    {
        $candidates = [];

        $cached = $contact->lastOutboundMessage();
        if (is_array($cached))
        {
            $candidates[] = [
                'at' => (string) $cached['at'],
                'channel' => (string) $cached['channel'],
                'summary' => (string) ($cached['summary'] ?: 'Último mensaje saliente'),
            ];
        }

        $interactionAt = ContactInteraction::query()
            ->where('contact_id', $contact->id)
            ->orderByDesc('occurred_at')
            ->value('occurred_at');
        if ($interactionAt !== null)
        {
            $candidates[] = [
                'at' => Carbon::parse($interactionAt)->toIso8601String(),
                'channel' => 'interaction',
                'summary' => 'Última interacción registrada',
            ];
        }

        $deliveryAt = MessageDelivery::query()
            ->where('team_id', $team->id)
            ->where('contact_id', $contact->id)
            ->whereNotNull('sent_at')
            ->orderByDesc('sent_at')
            ->value('sent_at');
        if ($deliveryAt !== null)
        {
            $candidates[] = [
                'at' => Carbon::parse($deliveryAt)->toIso8601String(),
                'channel' => 'email',
                'summary' => 'Último correo enviado',
            ];
        }

        $phone = $this->digits((string) ($contact->phone ?? ''));
        if ($phone !== '')
        {
            $waAt = $this->digestCollector
                ->whatsappConversationQueryForTeam($team)
                ->where('direction', 'outbound')
                ->where(function ($query) use ($phone): void
                {
                    $query->where('to', $phone)
                        ->orWhere('to', 'like', $phone.':%');
                })
                ->orderByDesc('created_at')
                ->value('created_at');
            if ($waAt !== null)
            {
                $candidates[] = [
                    'at' => Carbon::parse($waAt)->toIso8601String(),
                    'channel' => 'whatsapp',
                    'summary' => 'Último WhatsApp saliente',
                ];
            }
        }

        return $this->newest($candidates);
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @return array<int, array{at: string, channel: string, summary: string}>
     */
    private function bulkLastOutbound(Team $team, Collection $contacts): array
    {
        $ids = $contacts->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $result = [];

        foreach ($contacts as $contact)
        {
            if (! $contact instanceof Contact)
            {
                continue;
            }
            $cached = $contact->lastOutboundMessage();
            if (is_array($cached))
            {
                $result[(int) $contact->id] = [
                    'at' => (string) $cached['at'],
                    'channel' => (string) $cached['channel'],
                    'summary' => (string) ($cached['summary'] ?: 'Último mensaje saliente'),
                ];
            }
        }

        $interactions = ContactInteraction::query()
            ->selectRaw('contact_id, MAX(occurred_at) as last_at')
            ->whereIn('contact_id', $ids)
            ->groupBy('contact_id')
            ->pluck('last_at', 'contact_id');

        foreach ($interactions as $contactId => $lastAt)
        {
            $this->preferNewer($result, (int) $contactId, [
                'at' => Carbon::parse($lastAt)->toIso8601String(),
                'channel' => 'interaction',
                'summary' => 'Última interacción registrada',
            ]);
        }

        $deliveries = MessageDelivery::query()
            ->selectRaw('contact_id, MAX(sent_at) as last_at')
            ->where('team_id', $team->id)
            ->whereIn('contact_id', $ids)
            ->whereNotNull('sent_at')
            ->groupBy('contact_id')
            ->pluck('last_at', 'contact_id');

        foreach ($deliveries as $contactId => $lastAt)
        {
            $this->preferNewer($result, (int) $contactId, [
                'at' => Carbon::parse($lastAt)->toIso8601String(),
                'channel' => 'email',
                'summary' => 'Último correo enviado',
            ]);
        }

        $phoneToContactId = [];
        foreach ($contacts as $contact)
        {
            if (! $contact instanceof Contact)
            {
                continue;
            }
            $phone = $this->digits((string) ($contact->phone ?? ''));
            if ($phone !== '')
            {
                $phoneToContactId[$phone] = (int) $contact->id;
            }
        }

        if ($phoneToContactId !== [])
        {
            $outbound = $this->digestCollector
                ->whatsappConversationQueryForTeam($team)
                ->where('direction', 'outbound')
                ->orderByDesc('created_at')
                ->limit(3000)
                ->get(['to', 'created_at']);

            foreach ($outbound as $message)
            {
                if (! $message instanceof Conversation)
                {
                    continue;
                }
                $phone = $this->digits((string) $message->to);
                $contactId = $phoneToContactId[$phone] ?? null;
                if ($contactId === null || $message->created_at === null)
                {
                    continue;
                }
                $this->preferNewer($result, $contactId, [
                    'at' => $message->created_at->toIso8601String(),
                    'channel' => 'whatsapp',
                    'summary' => 'Último WhatsApp saliente',
                ]);
            }
        }

        return $result;
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @return array<int, array{at: string, channel: string, summary: string}>
     */
    private function bulkLastInbound(Team $team, Collection $contacts): array
    {
        $result = [];
        $phoneToContactId = [];
        foreach ($contacts as $contact)
        {
            if (! $contact instanceof Contact)
            {
                continue;
            }
            $phone = $this->digits((string) ($contact->phone ?? ''));
            if ($phone !== '')
            {
                $phoneToContactId[$phone] = (int) $contact->id;
            }
        }

        if ($phoneToContactId === [])
        {
            return [];
        }

        $inbound = $this->digestCollector
            ->whatsappConversationQueryForTeam($team)
            ->where('direction', 'inbound')
            ->orderByDesc('created_at')
            ->limit(3000)
            ->get(['from', 'created_at']);

        foreach ($inbound as $message)
        {
            if (! $message instanceof Conversation)
            {
                continue;
            }
            $phone = $this->digits((string) $message->from);
            $contactId = $phoneToContactId[$phone] ?? null;
            if ($contactId === null || $message->created_at === null)
            {
                continue;
            }
            $this->preferNewer($result, $contactId, [
                'at' => $message->created_at->toIso8601String(),
                'channel' => 'whatsapp',
                'summary' => 'Último WhatsApp entrante',
            ]);
        }

        return $result;
    }

    /**
     * @param  array<int, array{at: string, channel: string, summary: string}>  $bag
     * @param  array{at: string, channel: string, summary: string}  $candidate
     */
    private function preferNewer(array &$bag, int $contactId, array $candidate): void
    {
        $current = $bag[$contactId] ?? null;
        $newest = $this->newest(array_values(array_filter([$current, $candidate])));
        if ($newest !== null)
        {
            $bag[$contactId] = $newest;
        }
    }

    /**
     * @param  list<?array{at: string, channel: string, summary: string}>  $candidates
     * @return ?array{at: string, channel: string, summary: string}
     */
    private function newest(array $candidates): ?array
    {
        $best = null;
        $bestAt = null;
        foreach ($candidates as $candidate)
        {
            if (! is_array($candidate))
            {
                continue;
            }
            $at = $this->parseAt((string) ($candidate['at'] ?? ''));
            if ($at === null)
            {
                continue;
            }
            if ($bestAt === null || $at->gt($bestAt))
            {
                $bestAt = $at;
                $best = [
                    'at' => $at->toDateTimeString(),
                    'channel' => (string) ($candidate['channel'] ?? ''),
                    'summary' => (string) ($candidate['summary'] ?? ''),
                ];
            }
        }

        return $best;
    }

    private function parseAt(?string $raw): ?Carbon
    {
        $raw = trim((string) $raw);
        if ($raw === '')
        {
            return null;
        }

        try
        {
            return Carbon::parse($raw);
        } catch (\Throwable)
        {
            return null;
        }
    }

    private function daysSince(?string $at): ?int
    {
        $parsed = $this->parseAt($at);
        if ($parsed === null)
        {
            return null;
        }

        return (int) $parsed->diffInDays(now());
    }

    private function digits(string $value): string
    {
        $value = explode(':', $value, 2)[0];

        return preg_replace('/[^0-9]/', '', $value) ?? '';
    }
}
