<?php

namespace App\Http\Middleware;

use App\Models\Conversation;
use App\Models\Enterprise;
use App\Models\EnterpriseDepartment;
use App\Models\Project;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Services\InboxQuickReplyService;
use App\Services\InboxReplyTargetService;
use App\Services\UserResolverService;
use App\Support\AssignableTeamUsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class EnsureGrowhitWorkspace
{
    /**
     * Any assignable staff member (collaborator, employee, …) may enter the office.
     * Client portal memberships are excluded by AssignableTeamUsers.
     */
    public static function playableTeam(User $user): Team
    {
        $team = AssignableTeamUsers::playableTeamFor($user);
        abort_unless($team instanceof Team, 403);

        return $team;
    }

    /**
     * Managers/admins only — restricted operations, assignments, simulations, department edits.
     */
    public static function activeTeam(User $user): Team
    {
        $team = self::playableTeam($user);
        abort_unless($user->canManageTeam($team) && $user->hasAnyRole(['admin', 'root']), 403);
        foreach ([EnterpriseDepartment::class, Enterprise::class, Project::class] as $model)
        {
            Gate::forUser($user)->authorize('viewAny', $model);
        }

        return $team;
    }

    public function handle(Request $request, Closure $next, string $access = 'manager'): Response
    {
        $user = $request->user();
        $leadWrite = $access === 'staff' && (
            ($request->isMethod('POST') && $request->routeIs('api.growhit-game.operations.leads.store'))
            || ($request->isMethod('PUT') && $request->routeIs('api.growhit-game.operations.leads.update'))
        );
        if ($access === 'staff' && ($request->isMethod('GET') || $leadWrite))
        {
            $team = $user->currentTeam;
            abort_unless($team instanceof Team && AssignableTeamUsers::includes($user, $team), 403);
        } else
        {
            $team = self::activeTeam($user);
        }
        abort_unless($request->integer('gameTeam') === (int) $team->id && $request->integer('gameUser') === (int) $user->id, 409);

        $request->attributes->set('preserve_module_visibility', true);
        $section = $request->route('key') ?? $request->segment(4);
        if (in_array($section, ['hosting', 'servers'], true))
        {
            abort_unless($user->canAccessInfrastructure(), 403);
        }
        if (in_array($section, ['payments', 'invoices'], true))
        {
            abort_unless($user->canAccessBilling(), 403);
        }
        if ($section === 'whatsapp')
        {
            $this->checkWhatsApp($request, $team);
        }
        if ($request->isMethod('POST') || ($request->isMethod('PUT') && $request->is('api/growhit-game/operations/*')))
        {
            abort_unless($request->boolean('confirmed'), 422);
            if ($section === 'tickets')
            {
                abort_if($request->hasAny(['is_internal_note', 'attachments']), 422);
                $ticket = Ticket::query()->where('team_id', $team->id)->findOrFail($request->route('id'));
                Gate::forUser($user)->authorize('update', $ticket);
                abort_if($ticket->status === 'closed', 409);
            }
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function checkWhatsApp(Request $request, Team $team): void
    {
        $number = preg_replace('/\D/', '', (string) $team->getWhatsAppFrom());
        abort_if($number === '', 424);
        if (! $request->routeIs('api.growhit-game.whatsapp.send', 'api.growhit-game.whatsapp.suggest'))
        {
            return;
        }

        $to = $request->input('to');
        $message = $request->input('message');
        abort_unless(is_string($to) && preg_match('/^\d{6,20}$/D', $to) && $to !== $number, 422);
        if ($request->routeIs('api.growhit-game.whatsapp.send'))
        {
            abort_unless(is_string($message) && trim($message) !== '' && mb_strlen($message) <= 1000, 422);
            abort_if($request->hasAny(['audio', 'attachments', 'contact_id', 'use_ai', 'accept_closed_window'])
                || app(InboxQuickReplyService::class)->parse($message) !== null, 422);
        }

        $thread = Conversation::query()->where('channel', 'whatsapp')
            ->whereIn('from', [$number, $to])->whereIn('to', [$number, $to])
            ->whereColumn('from', '!=', 'to')->exists();
        abort_unless($thread, 403);
        $contact = app(UserResolverService::class)->findContactInTeamByPhone($team->id, $to);
        $target = app(InboxReplyTargetService::class)->forWhatsAppThread($team, $to, $contact);
        abort_unless($target['channel'] === InboxReplyTargetService::CHANNEL_WHATSAPP, 409);
    }
}
