<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\Team;
use App\Models\User;
use App\Models\UserProductPresence;
use App\Support\FrontendAppResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class UserProductPresenceService
{
    public const ONLINE_MINUTES = 5;

    public function __construct(
        private FrontendAppResolver $apps,
    ) {}

    public function touch(User $user, Request $request): void
    {
        $product = $this->apps->fromRequest($request);
        $throttleKey = sprintf('presence.touch.%d.%s', $user->id, $product);

        if (! Cache::add($throttleKey, true, 20))
        {
            return;
        }

        $team = $user->currentTeam;
        $role = $team instanceof Team ? ($user->roleOnTeam($team) ?? 'member') : null;

        UserProductPresence::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'product' => $product,
            ],
            [
                'team_id' => $team?->id,
                'role' => $role,
                'last_seen_at' => now(),
            ],
        );
    }

    /**
     * @return array{
     *     window_minutes: int,
     *     scope: string,
     *     totals: array{users: int, admins: int, clients: int},
     *     products: list<array{key: string, label: string, users: int}>,
     *     people: list<array{
     *         id: int,
     *         name: string,
     *         team_id: int|null,
     *         team: string,
     *         role: string,
     *         role_label: string,
     *         product: string,
     *         product_label: string,
     *         last_seen_at: string,
     *         contact_id: int|null,
     *         avatar_url: string|null,
     *         last_interaction_at: string
     *     }>
     * }
     */
    public function forViewer(User $viewer, Team $team): array
    {
        $platform = $viewer->canSeeCrossTeamUsageBilling($team);
        $since = now()->subMinutes(self::ONLINE_MINUTES);
        $people = [];

        if (Schema::hasTable('user_product_presences'))
        {
            $rows = UserProductPresence::query()
                ->with(['user:id,name,profile_photo_path', 'team:id,name'])
                ->where('last_seen_at', '>=', $since)
                ->when(! $platform, fn ($query) => $query->where('team_id', $team->id))
                ->orderByDesc('last_seen_at')
                ->limit(80)
                ->get();

            foreach ($rows as $row)
            {
                $person = $this->personFromPresence($row);
                if ($person !== null)
                {
                    $people[$person['id'].':'.$person['product']] = $person;
                }
            }
        }

        $this->mergeRecentTokens($people, $platform, $team, $since);

        $list = array_values($people);
        usort($list, fn (array $left, array $right): int => strcmp($right['last_seen_at'], $left['last_seen_at']));

        $uniqueUsers = [];
        $admins = [];
        $clients = [];
        $productCounts = [];

        foreach ($list as $person)
        {
            $uniqueUsers[$person['id']] = true;
            if ($person['role'] === 'client')
            {
                $clients[$person['id']] = true;
            }
            if (in_array($person['role'], ['admin', 'root'], true))
            {
                $admins[$person['id']] = true;
            }

            $productCounts[$person['product']] = ($productCounts[$person['product']] ?? 0) + 1;
        }

        arsort($productCounts);
        $products = [];
        foreach ($productCounts as $key => $count)
        {
            $products[] = [
                'key' => (string) $key,
                'label' => $this->apps->label((string) $key),
                'users' => (int) $count,
            ];
        }

        return [
            'window_minutes' => self::ONLINE_MINUTES,
            'scope' => $platform ? 'platform' : 'team',
            'totals' => [
                'users' => count($uniqueUsers),
                'admins' => count($admins),
                'clients' => count($clients),
            ],
            'products' => $products,
            'people' => $this->enrichPeople(array_slice($list, 0, 40)),
        ];
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     team_id: int|null,
     *     team: string,
     *     role: string,
     *     role_label: string,
     *     product: string,
     *     product_label: string,
     *     last_seen_at: string,
     *     contact_id: int|null,
     *     avatar_url: string|null,
     *     last_interaction_at: string
     * }|null
     */
    private function personFromPresence(UserProductPresence $row): ?array
    {
        $user = $row->user;
        if ($user === null)
        {
            return null;
        }

        $role = (string) ($row->role ?: 'member');

        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'team_id' => $row->team_id !== null ? (int) $row->team_id : null,
            'team' => (string) ($row->team?->name ?? 'Sin equipo'),
            'role' => $role,
            'role_label' => $this->roleLabel($role),
            'product' => (string) $row->product,
            'product_label' => $this->apps->label((string) $row->product),
            'last_seen_at' => optional($row->last_seen_at)?->toIso8601String() ?? now()->toIso8601String(),
            'contact_id' => null,
            'avatar_url' => $this->userPhotoUrl($user),
            'last_interaction_at' => optional($row->last_seen_at)?->toIso8601String() ?? now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $people
     */
    private function mergeRecentTokens(array &$people, bool $platform, Team $team, Carbon $since): void
    {
        if (! Schema::hasTable('personal_access_tokens'))
        {
            return;
        }

        $tokens = \Laravel\Sanctum\PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('last_used_at', '>=', $since)
            ->orderByDesc('last_used_at')
            ->limit(120)
            ->get(['tokenable_id', 'name', 'last_used_at']);

        $userIds = $tokens->pluck('tokenable_id')->unique()->all();
        $users = User::query()
            ->with('currentTeam:id,name')
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');

        foreach ($tokens as $token)
        {
            $user = $users->get((int) $token->tokenable_id);
            if (! $user instanceof User)
            {
                continue;
            }

            $currentTeam = $user->currentTeam;
            if (! $platform && (int) ($currentTeam?->id ?? 0) !== (int) $team->id)
            {
                continue;
            }

            $product = match ((string) $token->name)
            {
                'Revision Alpha Portal' => 'revisionalpha',
                'idoneo-mobile' => 'mobile',
                default => 'api',
            };

            $key = $user->id.':'.$product;
            if (isset($people[$key]) || $this->userHasKnownProduct($people, (int) $user->id))
            {
                continue;
            }

            $role = $currentTeam instanceof Team ? ($user->roleOnTeam($currentTeam) ?? 'member') : 'member';
            $people[$key] = [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'team_id' => $currentTeam?->id !== null ? (int) $currentTeam->id : null,
                'team' => (string) ($currentTeam?->name ?? 'Sin equipo'),
                'role' => $role,
                'role_label' => $this->roleLabel($role),
                'product' => $product,
                'product_label' => $this->apps->label($product),
                'last_seen_at' => Carbon::parse($token->last_used_at)->toIso8601String(),
                'contact_id' => null,
                'avatar_url' => $this->userPhotoUrl($user),
                'last_interaction_at' => Carbon::parse($token->last_used_at)->toIso8601String(),
            ];
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $people
     */
    private function userHasKnownProduct(array $people, int $userId): bool
    {
        foreach ($people as $person)
        {
            if ((int) $person['id'] === $userId && ! in_array($person['product'], ['api', 'legacy'], true))
            {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function enrichPeople(array $people): array
    {
        $userIds = collect($people)->pluck('id')->unique()->filter()->values()->all();
        if ($userIds === [])
        {
            return $people;
        }

        $users = User::query()
            ->whereIn('id', $userIds)
            ->get(['id', 'name', 'profile_photo_path'])
            ->keyBy('id');

        $contacts = collect();
        if (Schema::hasTable('contacts'))
        {
            $contacts = Contact::withoutGlobalScopes()
                ->whereIn('user_id', $userIds)
                ->get();
        }

        $latestInteractions = collect();
        if ($contacts->isNotEmpty() && Schema::hasTable('contact_interactions'))
        {
            $latestInteractions = ContactInteraction::query()
                ->whereIn('contact_id', $contacts->pluck('id'))
                ->selectRaw('contact_id, MAX(occurred_at) as occurred_at')
                ->groupBy('contact_id')
                ->pluck('occurred_at', 'contact_id');
        }

        return array_map(function (array $person) use ($users, $contacts, $latestInteractions): array
        {
            $user = $users->get((int) $person['id']);
            $contact = $contacts->first(function (Contact $contact) use ($person): bool
            {
                if ((int) $contact->user_id !== (int) $person['id'])
                {
                    return false;
                }

                if ($person['team_id'] === null)
                {
                    return true;
                }

                return (int) $contact->team_id === (int) $person['team_id'];
            });

            $avatar = $user instanceof User ? $this->userPhotoUrl($user) : ($person['avatar_url'] ?? null);
            $interactionAt = (string) ($person['last_interaction_at'] ?? $person['last_seen_at'] ?? now()->toIso8601String());

            if ($contact instanceof Contact)
            {
                $avatar = $contact->avatarUrl(56);
                $interactionAt = $this->latestInteractionAt($contact, $latestInteractions->get($contact->id), $interactionAt);
            }

            $person['contact_id'] = $contact instanceof Contact ? (int) $contact->id : null;
            $person['avatar_url'] = is_string($avatar) && $avatar !== '' ? $avatar : null;
            $person['last_interaction_at'] = $interactionAt;

            return $person;
        }, $people);
    }

    private function latestInteractionAt(Contact $contact, mixed $occurredAt, string $fallback): string
    {
        $candidates = [];

        if (is_string($occurredAt) && $occurredAt !== '')
        {
            $candidates[] = Carbon::parse($occurredAt);
        } elseif ($occurredAt instanceof \DateTimeInterface)
        {
            $candidates[] = Carbon::parse($occurredAt);
        }

        $messageAt = $contact->lastOutboundMessage()['at'] ?? null;
        if (is_string($messageAt) && $messageAt !== '')
        {
            $candidates[] = Carbon::parse($messageAt);
        }

        if ($candidates === [])
        {
            return $fallback;
        }

        usort($candidates, fn (Carbon $left, Carbon $right): int => $right <=> $left);

        return $candidates[0]->toIso8601String();
    }

    private function userPhotoUrl(User $user): ?string
    {
        $photo = $user->profile_photo_url;

        return is_string($photo) && $photo !== '' ? $photo : null;
    }

    private function roleLabel(string $role): string
    {
        return match ($role)
        {
            'client' => 'Cliente',
            'admin', 'root' => 'Administrador',
            default => 'Colaborador',
        };
    }
}
