<?php

namespace App\Helpers;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Route;

class MenuHelper
{
    /**
     * Modules that stay in the menu even when the team toggle is off.
     *
     * @var list<string>
     */
    private const ALWAYS_VISIBLE_MODULES = ['dashboard', 'settings'];

    /**
     * Modules a client membership may see on someone else's team.
     * CRM, staff billing, marketing and tasks stay with the staff of that team.
     * Invoices are limited to documents issued to the client's own enterprises.
     *
     * @var list<string>
     */
    private const CLIENT_MEMBER_MODULES = [
        'services',
        'projects',
        'invoices',
    ];

    /**
     * Sidebar entries without a module key that a client membership may still see.
     *
     * @var list<string>
     */
    private const CLIENT_MEMBER_UNSCOPED_SLUGS = [
        'dashboard',
    ];

    /**
     * @return list<string>
     */
    public static function clientMemberModuleKeys(): array
    {
        return self::CLIENT_MEMBER_MODULES;
    }

    /**
     * @return list<string>
     */
    public static function enabledModuleKeys(User $user, ?Team $team): array
    {
        if (! $team)
        {
            return [];
        }

        $keys = $team->modules()
            ->where('module_team.status', 1)
            ->pluck('key')
            ->values()
            ->all();

        if ($user->actsAsClientOnTeam($team))
        {
            return self::CLIENT_MEMBER_MODULES;
        }

        return $keys;
    }

    public static function menuLabel(?string $key): string
    {
        if ($key === null || $key === '')
        {
            return '';
        }

        $translated = __($key);

        return is_string($translated) ? $translated : $key;
    }

    public static function getMenuConfig()
    {
        $menuType = env('APP_MENU_TYPE', 'vertical');
        $menuFile = resource_path("menu/{$menuType}Menu.json");

        if (! file_exists($menuFile))
        {
            $menuFile = resource_path('menu/verticalMenu.json');
        }

        return json_decode(file_get_contents($menuFile), true);
    }

    /**
     * Filter the sidebar menu by role permissions and enabled team modules.
     *
     * Collaborators keep Projects even when the team module is disabled: they
     * already have ProjectPolicy::viewAny and work against assigned projects.
     *
     * @param  array{menu: list<array<string, mixed>>}  $menuConfig
     * @return array{menu: list<array<string, mixed>>}
     */
    public static function filterMenuForUser(array $menuConfig, User $user, ?Team $team): array
    {
        $filteredMenu = [];
        $currentSection = null;
        $sectionItems = [];

        foreach ($menuConfig['menu'] as $menuItem)
        {
            if (isset($menuItem['menuHeader']))
            {
                if ($currentSection && count($sectionItems) > 0)
                {
                    $filteredMenu[] = $currentSection;
                    $filteredMenu = array_merge($filteredMenu, $sectionItems);
                }

                $currentSection = $menuItem;
                $sectionItems = [];

                continue;
            }

            $moduleKey = $menuItem['module_key'] ?? null;

            if ($user->actsAsClientOnTeam($team) && ! self::clientMaySeeMenuItem($menuItem))
            {
                continue;
            }

            if (($menuItem['slug'] ?? '') === 'assistant-capability-request.index'
                && ! $user->hasAnyRole(['admin', 'root']))
            {
                continue;
            }

            if (! $user->actsAsClientOnTeam($team)
                && (($menuItem['strict_permission'] ?? false) || ! $user->hasRole('admin')))
            {
                if (isset($menuItem['permission']) && ! $user->can($menuItem['permission']))
                {
                    continue;
                }
            }

            if ($moduleKey && ! in_array($moduleKey, self::ALWAYS_VISIBLE_MODULES, true))
            {
                if (! self::userCanSeeModuleMenuItem($user, $team, $moduleKey))
                {
                    continue;
                }
            }

            $sectionItems[] = $menuItem;
        }

        if ($currentSection && count($sectionItems) > 0)
        {
            $filteredMenu[] = $currentSection;
            $filteredMenu = array_merge($filteredMenu, $sectionItems);
        }

        $menuConfig['menu'] = array_values($filteredMenu);

        return $menuConfig;
    }

    /**
     * @param  array<string, mixed>  $menuItem
     */
    private static function clientMaySeeMenuItem(array $menuItem): bool
    {
        $moduleKey = $menuItem['module_key'] ?? null;

        if (is_string($moduleKey) && $moduleKey !== '')
        {
            return in_array($moduleKey, self::CLIENT_MEMBER_MODULES, true);
        }

        return in_array($menuItem['slug'] ?? '', self::CLIENT_MEMBER_UNSCOPED_SLUGS, true);
    }

    public static function userCanSeeModuleMenuItem(User $user, ?Team $team, string $moduleKey): bool
    {
        if ($user->actsAsClientOnTeam($team))
        {
            return $team && in_array($moduleKey, self::CLIENT_MEMBER_MODULES, true);
        }

        if ($team && $team->hasModule($moduleKey))
        {
            return true;
        }

        if ($moduleKey === 'projects' && $user->hasRole('collaborator') && $user->can('viewAny', Project::class))
        {
            return true;
        }

        return false;
    }

    /**
     * Resolve CSS active class for a vertical/horizontal menu item.
     *
     * Matches the Vuexy convention: exact slug or route-name prefix
     * (e.g. slug "task" → task.show). Also supports active_query for
     * items that share a route and differ by query string.
     */
    public static function menuActiveClass(object $menu, ?string $currentRouteName = null, bool $withSubmenuOpen = false): ?string
    {
        $currentRouteName ??= Route::currentRouteName();
        $active = $withSubmenuOpen && isset($menu->submenu) ? 'active open' : 'active';

        if (! self::routeMatchesSlugs($currentRouteName, $menu->slug ?? null))
        {
            return null;
        }

        if (isset($menu->active_query))
        {
            foreach ((array) $menu->active_query as $queryKey => $queryValue)
            {
                if ((string) request()->query($queryKey) !== (string) $queryValue)
                {
                    return null;
                }
            }
        }

        return $active;
    }

    /**
     * @param  string|array<int, string>|null  $slug
     */
    public static function routeMatchesSlugs(?string $currentRouteName, string|array|null $slug): bool
    {
        if ($currentRouteName === null || $currentRouteName === '')
        {
            return false;
        }

        $slugs = is_array($slug) ? $slug : [$slug];

        foreach ($slugs as $item)
        {
            if (! is_string($item) || $item === '')
            {
                continue;
            }

            if ($currentRouteName === $item)
            {
                return true;
            }

            // Prefix match: "task" → task.show ; "funnel" → funnel.create / funnel-list
            if (str_starts_with($currentRouteName, $item) && (
                strlen($currentRouteName) === strlen($item)
                || in_array($currentRouteName[strlen($item)] ?? '', ['.', '-'], true)
            ))
            {
                return true;
            }
        }

        return false;
    }
}
