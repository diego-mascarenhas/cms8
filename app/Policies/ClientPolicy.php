<?php

namespace App\Policies;

use App\Models\Enterprise;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ClientPolicy
{
    use HandlesAuthorization;

    /**
     * Perform pre-authorization checks.
     * Admins and root have full access (aligned with ContactPolicy).
     */
    public function before(User $user, string $ability): ?bool
    {
        if ($user->hasRole('admin') || $user->hasRole('root'))
        {
            return true;
        }

        return null; // Continue to specific policy methods
    }

    /**
     * Determine whether the user can create enterprises (clients).
     */
    public function create(User $user): bool
    {
        if ($user->hasRole('collaborator'))
        {
            return true;
        }

        return $user->can('client.create');
    }

    /**
     * Determine whether the user can view any enterprises.
     */
    public function viewAny(User $user): bool
    {
        if ($user->hasRole(['admin', 'collaborator', 'client']))
        {
            return true;
        }

        return false;
    }

    public function view(User $user, Enterprise $client)
    {
        if ($user->hasRole('admin'))
        {
            return $client->team_id === $user->currentTeam->id;
        }

        if ($user->hasRole('collaborator'))
        {
            return $client->team_id === $user->currentTeam->id;
        }

        // Client can see enterprises they belong to
        if ($user->hasRole('client'))
        {
            $contact = $user->contact;
            if (! $contact)
            {
                return false;
            }

            $enterpriseIds = $contact->enterprises()->pluck('enterprises.id')->toArray();

            return in_array($client->id, $enterpriseIds) && $client->team_id === $user->currentTeam->id;
        }

        return false;
    }

    public function manage(User $user, Enterprise $client)
    {
        return $user->hasRole('collaborator') && $client->assigned_to == $user->id;
    }

    /**
     * Determine whether the user can open the edit form (same rules as update).
     */
    public function edit(User $user, Enterprise $client): bool
    {
        return $this->update($user, $client);
    }

    /**
     * Determine whether the user can update this enterprise from the client module (any type_id).
     */
    public function update(User $user, Enterprise $client): bool
    {
        if ($user->hasRole('admin'))
        {
            return $client->team_id === $user->currentTeam->id;
        }

        if ($user->hasRole('collaborator'))
        {
            return $client->team_id === $user->currentTeam->id;
        }

        return false;
    }

    public function delete(User $user, Enterprise $client): bool
    {
        return $this->update($user, $client);
    }

    /**
     * Get query filter for role-based access
     */
    public static function getQueryFilter(User $user)
    {
        return function ($query) use ($user)
        {
            // Admin can see all enterprises in their team
            if ($user->hasRole('admin'))
            {
                return $query->where('team_id', $user->currentTeam->id);
            }

            // Collaborator: all enterprises in the current team (same scope as view/update)
            if ($user->hasRole('collaborator'))
            {
                return $query->where('team_id', $user->currentTeam->id);
            }

            // Client can see enterprises they belong to
            if ($user->hasRole('client'))
            {
                $contact = $user->contact;
                if (! $contact)
                {
                    return $query->whereRaw('1 = 0'); // No results
                }

                $enterpriseIds = $contact->enterprises()->pluck('enterprises.id')->toArray();

                return $query->where('team_id', $user->currentTeam->id)
                    ->whereIn('id', $enterpriseIds);
            }

            // No access
            return $query->whereRaw('1 = 0');
        };
    }
}
