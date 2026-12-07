<?php

namespace App\Services;

use App\Models\AutomationFlowSession;
use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\Team;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class OperationsActivityFeed
{
    /**
     * @return list<array{
     *     at: Carbon,
     *     person: string,
     *     person_url: string|null,
     *     channel: string,
     *     detail: string,
     *     actor: string|null
     * }>
     */
    public function forTeam(Team $team, int $limit = 50): array
    {
        $interactions = ContactInteraction::query()
            ->with(['contact', 'user'])
            ->whereHas('contact', function ($query) use ($team): void
            {
                $query->withoutGlobalScopes()->where('team_id', $team->id);
            })
            ->orderByDesc('occurred_at')
            ->limit($limit)
            ->get();

        $sessions = AutomationFlowSession::query()
            ->with(['currentStep', 'automation'])
            ->where('team_id', $team->id)
            ->orderByDesc('last_message_at')
            ->limit($limit)
            ->get();

        $contacts = $this->contactsForSessions($team, $sessions);

        $rows = $interactions
            ->map(fn (ContactInteraction $interaction): array => $this->interactionRow($interaction))
            ->concat($sessions->map(fn (AutomationFlowSession $session): array => $this->sessionRow($session, $contacts)))
            ->sortByDesc(fn (array $row): int => $row['at']->getTimestamp())
            ->take($limit)
            ->values();

        return $rows->all();
    }

    /**
     * @param  Collection<int, AutomationFlowSession>  $sessions
     * @return Collection<int, Contact>
     */
    private function contactsForSessions(Team $team, Collection $sessions): Collection
    {
        $ids = $sessions
            ->map(fn (AutomationFlowSession $session): int => (int) data_get($session->meta, 'contact_id', 0))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty())
        {
            return collect();
        }

        return Contact::query()
            ->withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereIn('id', $ids->all())
            ->get()
            ->keyBy('id');
    }

    /**
     * @return array{at: Carbon, person: string, person_url: string|null, channel: string, detail: string, actor: string|null}
     */
    private function interactionRow(ContactInteraction $interaction): array
    {
        $contact = $interaction->contact;
        $detail = trim((string) ($interaction->subject ?: $interaction->body));

        return [
            'at' => $interaction->occurred_at ?? $interaction->created_at ?? now(),
            'person' => $this->personName($contact),
            'person_url' => $contact ? route('contact.show', $contact->id) : null,
            'channel' => $interaction->type->label(),
            'detail' => $detail !== '' ? $detail : $interaction->type->label(),
            'actor' => $interaction->user?->name,
        ];
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @return array{at: Carbon, person: string, person_url: string|null, channel: string, detail: string, actor: string|null}
     */
    private function sessionRow(AutomationFlowSession $session, Collection $contacts): array
    {
        $contact = $contacts->get((int) data_get($session->meta, 'contact_id', 0));
        $step = $session->currentStep?->label;
        $funnel = $session->automation?->name;

        return [
            'at' => $session->last_message_at ?? $session->updated_at ?? now(),
            'person' => $contact ? $this->personName($contact) : __('Sin identificar'),
            'person_url' => $contact ? route('contact.show', $contact->id) : null,
            'channel' => __('Embudo'),
            'detail' => trim(($funnel ? $funnel.' · ' : '').($step ?: __('Sin paso'))),
            'actor' => null,
        ];
    }

    private function personName(?Contact $contact): string
    {
        if ($contact === null)
        {
            return __('Sin identificar');
        }

        $name = trim($contact->name.' '.$contact->surname);

        return $name !== '' ? $name : ($contact->email ?: __('Sin identificar'));
    }
}
