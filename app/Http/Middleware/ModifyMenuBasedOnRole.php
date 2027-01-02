<?php

namespace App\Http\Middleware;

use App\Helpers\MenuHelper;
use App\Services\ReviewBoard;
use App\Support\DemoTeam;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;

class ModifyMenuBasedOnRole
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user();

        if ($user)
        {
            // Eager load user relationships to avoid N+1 queries
            $relationsToLoad = [];

            if (! $user->relationLoaded('currentTeam'))
            {
                $relationsToLoad[] = 'currentTeam.modules';
                $relationsToLoad[] = 'currentTeam.settings';
            }

            if (! $user->relationLoaded('roles'))
            {
                $relationsToLoad[] = 'roles';
            }

            if (! $user->relationLoaded('teams'))
            {
                $relationsToLoad[] = 'teams';
            }

            if (! empty($relationsToLoad))
            {
                $user->load($relationsToLoad);
            }

            // Resolve team safely; if user has no current team, switch to first available.
            // Important: forceFill alone leaves a cached null currentTeam relation and causes
            // 500s on the same request (e.g. autologin → dashboard.collaborator).
            $team = $user->currentTeam;
            if (! $team)
            {
                $team = $user->teams->first() ?? $user->ownedTeams()->first();
                if ($team)
                {
                    $user->switchTeam($team);
                }
            }

            if (! $team)
            {
                $team = DemoTeam::joinUserWithoutTeam($user);
            }

            if (! $team && ! $this->allowsRequestsWithoutTeam($request))
            {
                // The redirect is a guard for browser navigation. A JSON client cannot follow it,
                // so it would swallow the controller's own status code (401/403/422) behind a 302.
                if (! $request->expectsJson())
                {
                    return redirect()->route('error-without-team');
                }
            }

            // Skip menu processing for AJAX/Livewire requests (performance optimization)
            if ($request->ajax() || $request->header('X-Livewire'))
            {
                return $next($request);
            }

            // Eager load modules to avoid N+1 queries when checking hasModule()
            if ($team && ! $team->relationLoaded('modules'))
            {
                $team->load('modules');
            }

            // Cache menu for 1 hour per user/team combination.
            // Include menu file mtimes and enabled team modules so module toggles bust the cache.
            $teamKey = $team?->id ?? 'none';
            $menuVersion = (int) max(
                @filemtime(base_path('resources/menu/verticalMenu.json')) ?: 0,
                @filemtime(base_path('resources/menu/horizontalMenu.json')) ?: 0,
            );
            $enabledModuleKeys = $team
                ? $team->modules
                    ->where('pivot.status', 1)
                    ->pluck('key')
                    ->filter()
                    ->sort()
                    ->values()
                    ->implode(',')
                : '';
            $modulesFingerprint = md5($enabledModuleKeys);
            $rolesFingerprint = md5($user->roles->pluck('name')->sort()->values()->implode(','));
            $membershipRole = $team
                ? ($user->ownsTeam($team) ? 'owner' : ($user->teamRole($team)?->key ?? 'none'))
                : 'none';
            $canViewDev = (int) $user->can('dev.list');
            $cacheKey = "menu_user_{$user->id}_team_{$teamKey}_roles_{$rolesFingerprint}_member_{$membershipRole}_mods_{$modulesFingerprint}_v{$menuVersion}_restricted_v8_dev{$canViewDev}";
            $menuData = Cache::remember($cacheKey, 3600, function () use ($user, $team)
            {
                $menuConfig = MenuHelper::filterMenuForUser(MenuHelper::getMenuConfig(), $user, $team);
                $horizontalMenuJson = file_get_contents(base_path('resources/menu/horizontalMenu.json'));
                $horizontalMenuData = json_decode($horizontalMenuJson);

                return [json_decode(json_encode($menuConfig)), $horizontalMenuData];
            });

            View::share('menuData', $menuData);
            if ($request->isMethod('GET') && ! $request->expectsJson() && $user->can('use-reviews') && Schema::hasTable('review_items'))
            {
                View::share('reviewInbox', app(ReviewBoard::class)->inbox($user));
            } else
            {
                View::share('reviewInbox', null);
            }
        }

        return $next($request);
    }

    /**
     * Routes that must remain reachable while the user has no resolvable team.
     */
    private function allowsRequestsWithoutTeam(Request $request): bool
    {
        if (str_starts_with($request->path(), 'livewire'))
        {
            return true;
        }

        return $request->routeIs([
            'error-without-team',
            'logout',
            'profile.voice-sample',
            'teams.create',
            'teams.invitations.confirm',
        ]);
    }
}
