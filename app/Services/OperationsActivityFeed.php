<?php

namespace App\Services;

use App\Models\AutomationFlowSession;
use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\Team;
use Illuminate\Support\Collection;

class OperationsActivityFeed
{
    /**
     * @return Collection<int, array{
     *     id: string,
     *     occurred_at: string,
     *     occurred_label: string,
     *     person: string,
     *     person_url: string|null,
     *     activity_url: string|null,
     *     channel: string,
     *     funnel: string,
     *     detail: string,
     *     actor: string
     * }>
     */
    public function forTeam(Team $team): Collection
    {
        $interactions = ContactInteraction::query()
            ->with(['contact', 'user'])
            ->whereHas('contact', function ($query) use ($team): void
            {
                $query->withoutGlobalScopes()->where('team_id', $team->id);
            })
            ->orderByDesc('occurred_at')
            ->get();

        $sessions = AutomationFlowSession::query()
            ->with(['currentStep', 'automation'])
            ->where('team_id', $team->id)
            ->orderByDesc('last_message_at')
            ->get();

        $contacts = $this->contactsForSessions($team, $sessions);

        return $interactions
            ->map(fn (ContactInteraction $interaction): array => $this->interactionRow($interaction))
            ->concat($sessions->map(fn (AutomationFlowSession $session): array => $this->sessionRow($session, $contacts)))
            ->sortByDesc(fn (array $row): string => $row['occurred_at'])
            ->values();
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
     * @return array{id: string, occurred_at: string, occurred_label: string, person: string, person_url: string|null, activity_url: string|null, channel: string, funnel: string, detail: string, actor: string}
     */
    private function interactionRow(ContactInteraction $interaction): array
    {
        $contact = $interaction->contact;
        $at = $interaction->occurred_at ?? $interaction->created_at ?? now();
        $subject = trim((string) $interaction->subject);
        $body = trim((string) $interaction->body);
        $detail = mb_strlen($body) > mb_strlen($subject) ? $body : $subject;
        $personUrl = $contact ? route('contact.show', $contact->id) : null;

        return [
            'id' => 'interaction-'.$interaction->id,
            'occurred_at' => $at->format('Y-m-d H:i:s'),
            'occurred_label' => $at->copy()->locale('es')->diffForHumans(),
            'person' => $this->personName($contact),
            'person_url' => $personUrl,
            'activity_url' => $personUrl ? $personUrl.'#activity' : null,
            'channel' => $interaction->type->label(),
            'funnel' => '',
            'detail' => $detail !== '' ? $detail : $interaction->type->label(),
            'actor' => (string) ($interaction->user?->name ?? ''),
        ];
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @return array{id: string, occurred_at: string, occurred_label: string, person: string, person_url: string|null, activity_url: string|null, channel: string, funnel: string, detail: string, actor: string}
     */
    private function sessionRow(AutomationFlowSession $session, Collection $contacts): array
    {
        $contact = $contacts->get((int) data_get($session->meta, 'contact_id', 0));
        $at = $session->last_message_at ?? $session->updated_at ?? now();
        $step = $session->currentStep?->label;
        $funnel = (string) ($session->automation?->name ?? '');
        $personUrl = $contact ? route('contact.show', $contact->id) : null;

        return [
            'id' => 'session-'.$session->id,
            'occurred_at' => $at->format('Y-m-d H:i:s'),
            'occurred_label' => $at->copy()->locale('es')->diffForHumans(),
            'person' => $contact ? $this->personName($contact) : __('Sin identificar'),
            'person_url' => $personUrl,
            'activity_url' => $personUrl ? $personUrl.'#activity' : null,
            'channel' => __('Embudo'),
            'funnel' => $funnel,
            'detail' => trim(($funnel !== '' ? $funnel.' · ' : '').($step ?: __('Sin paso'))),
            'actor' => '',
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
