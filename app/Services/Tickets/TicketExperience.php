<?php

namespace App\Services\Tickets;

use App\Models\Ticket;
use App\Models\TicketRating;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\GameExperienceService;

final class TicketExperience
{
    public static function replied(Ticket $ticket, TicketResponse $reply, User $actor): void
    {
        if (! $reply->wasRecentlyCreated || $reply->is_internal_note || $actor->id === $ticket->user_id
            || ! $actor->isStaffOnTeam($ticket->team) || $ticket->user?->isStaffOnTeam($ticket->team))
        {
            return;
        }

        $previous = $ticket->responses()
            ->where('id', '<', $reply->id)
            ->where('is_internal_note', false)
            ->reorder('id', 'desc')
            ->first();

        if ($previous && $previous->user_id !== $ticket->user_id)
        {
            return;
        }

        $inbound = $previous?->id ?? 'initial';
        app(GameExperienceService::class)->award(
            $ticket->team_id,
            $actor->id,
            'ticket_reply',
            "ticket:{$ticket->id}:inbound:{$inbound}",
            $previous?->created_at ?? $ticket->created_at,
        );
    }

    public static function resolved(Ticket $ticket, User $actor): void
    {
        if ($ticket->wasChanged('status') && $ticket->isClosed() && $actor->isStaffOnTeam($ticket->team))
        {
            app(GameExperienceService::class)->award($ticket->team_id, $actor->id, 'ticket_resolved', "ticket:{$ticket->id}");
        }
    }

    public static function assigned(Ticket $ticket, User $actor): void
    {
        if ($ticket->wasChanged('assigned_to') && $ticket->assigned_to && $actor->isStaffOnTeam($ticket->team)
            && $ticket->assignedTo()->first()?->isStaffOnTeam($ticket->team))
        {
            app(GameExperienceService::class)->award($ticket->team_id, $actor->id, 'assignment', "ticket:{$ticket->id}");
        }
    }

    public static function rated(Ticket $ticket, TicketRating $rating, User $actor): void
    {
        if (! $rating->wasRecentlyCreated || $rating->promedio < 4 || $actor->id !== $ticket->user_id
            || ! $actor->actsAsClientOnTeam($ticket->team))
        {
            return;
        }

        $responsible = $ticket->assignedTo ?? $ticket->responses()
            ->where('is_internal_note', false)
            ->where('user_id', '!=', $actor->id)
            ->reorder('id', 'desc')
            ->first()?->user;

        if ($responsible?->isStaffOnTeam($ticket->team))
        {
            app(GameExperienceService::class)->award($ticket->team_id, $responsible->id, 'positive_rating', "ticket:{$ticket->id}");
        }
    }
}
