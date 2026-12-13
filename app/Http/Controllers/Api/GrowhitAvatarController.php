<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitAvatarRequest;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\User;
use App\Services\TeamSnapshotService;
use App\Support\AssignableTeamUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class GrowhitAvatarController extends Controller
{
    public function __invoke(GrowhitAvatarRequest $request, TeamSnapshotService $snapshots): JsonResponse
    {
        $user = $request->user();
        $team = $user->currentTeam;
        abort_unless($team, 403);
        abort_unless((int) $request->validated('teamId') === (int) $team->id
            && (int) $request->validated('userId') === (int) $user->id, 409);

        if ($request->isMethod('GET'))
        {
            return $this->avatars($team, $this->playerKeys($team, $user));
        }

        return $team->getConnection()->transaction(function () use ($request, $team, $user, $snapshots): JsonResponse
        {
            $lockedTeam = Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $keys = $this->playerKeys($lockedTeam, $user);
            $key = $keys->get($user->id);
            $avatar = $request->validated('avatar');
            if ($avatar === null)
            {
                TeamSnapshot::query()->forTeam($team->id)->ofType(TeamSnapshot::TYPE_GROWHIT_AVATAR)
                    ->withKey($key)->delete();
            } else
            {
                $snapshots->store($team->id, TeamSnapshot::TYPE_GROWHIT_AVATAR, ['avatar' => $avatar], $key);
                $snapshots->prune($team->id, TeamSnapshot::TYPE_GROWHIT_AVATAR, $key, 1);
            }

            return $this->avatars($lockedTeam, $keys);
        });
    }

    /** @return Collection<int, string> */
    private function playerKeys(Team $team, User $user): Collection
    {
        $players = AssignableTeamUsers::forTeam($team)->keyBy('id');
        abort_unless($players->has($user->id), 403);

        return $players->map(fn (User $player): string => 'player:'.$player->id);
    }

    /** @param  Collection<int, string>  $keys */
    private function avatars(Team $team, Collection $keys): JsonResponse
    {
        $latest = TeamSnapshot::query()->forTeam($team->id)->ofType(TeamSnapshot::TYPE_GROWHIT_AVATAR)
            ->whereIn('key', $keys->values())->orderBy('captured_at')->orderBy('id')->pluck('payload', 'key');
        $avatars = $keys->sortKeys()->map(fn (string $key, int $userId): array => [
            'userId' => $userId,
            'avatar' => $latest->get($key)['avatar'] ?? null,
        ])->filter(fn (array $player): bool => is_array($player['avatar']))->values();

        return response()->json(['avatars' => $avatars])->header('Cache-Control', 'private, no-store');
    }
}
