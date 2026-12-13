<?php

namespace App\Services;

use App\Enums\ReviewTarget;
use App\Models\ReviewItem;
use App\Models\ServiceSync;
use App\Models\User;
use App\Support\AssignableTeamUsers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReviewBoard
{
    public function target(User $user, ReviewTarget $type, int $id): Model
    {
        $query = $type->model()::query();
        ReviewTarget::constrainToTeam($query, (int) $user->currentTeam->id);
        $target = $query->findOrFail($id);
        abort_unless(ReviewTarget::canView($user, $target), 403);

        return $target;
    }

    public function find(User $user, int $id, bool $lock = false): ReviewItem
    {
        $query = ReviewItem::query()->forViewer($user)->with('reviewable');
        if ($lock)
        {
            $query->lockForUpdate();
        }
        $review = $query->findOrFail($id);
        abort_unless($review->reviewable && ReviewTarget::canView($user, $review->reviewable), 403);

        return $review;
    }

    /** @return Collection<int, ReviewItem> */
    public function items(User $user, bool $history, bool $alerts): Collection
    {
        $query = ReviewItem::query()->forViewer($user);
        if ($alerts)
        {
            $query->where('alert_at', '<=', now())->where(function (Builder $query) use ($user): void
            {
                $query->where('creator_id', $user->id)->orWhere('responsible_id', $user->id);
            });
        } else
        {
            $query->where('status', $history ? '=' : '!=', 'resolved');
        }

        return $query->with([
            'responsible:id,name',
            'creator:id,name',
            'reviewable' => fn (MorphTo $relation): MorphTo => $relation->morphWith([ServiceSync::class => ['enterprise']]),
        ])->withCount('comments')->latest('updated_at')->orderByDesc('id')->get()
            ->filter(fn (ReviewItem $item): bool => (! $alerts || $item->hasAlertFor($user))
                && $item->reviewable && ReviewTarget::canView($user, $item->reviewable));
    }

    /** @return array{pins: array<string, int>, open: int, alerts: int} */
    public function inbox(User $user): array
    {
        $items = ReviewItem::query()->forViewer($user)
            ->where(fn (Builder $query): Builder => $query->where('responsible_id', $user->id)->orWhere('creator_id', $user->id))
            ->where(fn (Builder $query): Builder => $query->where('status', '!=', 'resolved')->orWhereNotNull('alert_at'))
            ->get(['id', 'reviewable_type', 'reviewable_id', 'status', 'creator_id', 'responsible_id', 'alert_at']);

        $pins = [];
        $open = $alerts = 0;
        foreach ($items as $item)
        {
            if ($item->hasAlertFor($user))
            {
                $alerts++;
            }
            if ($item->status !== 'resolved')
            {
                if ((int) $item->creator_id === $user->id)
                {
                    $pins[$item->reviewable_type.':'.$item->reviewable_id] = $item->id;
                }
                if ((int) $item->responsible_id === $user->id)
                {
                    $open++;
                }
            }
        }

        return compact('pins', 'open', 'alerts');
    }

    /** @return Collection<int, string> */
    public function assignees(User $user, Model $target): Collection
    {
        $team = $user->currentTeam;
        $members = AssignableTeamUsers::forTeam($team);
        $members->loadMissing(['roles', 'teams']);

        return $members->filter(function (User $member) use ($team, $target): bool
        {
            $viewer = clone $member;
            $viewer->setRelation('currentTeam', $team);

            return ReviewTarget::canView($viewer, $target);
        })->pluck('name', 'id');
    }

    public function existing(User $user, Model $target): ?ReviewItem
    {
        return ReviewItem::query()->pinnedBy($user)->whereMorphedTo('reviewable', $target)->first();
    }

    public function pin(User $user, Model $target, array $data): ReviewItem
    {
        return DB::transaction(function () use ($user, $target, $data): ReviewItem
        {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $this->existing($user, $target);
            if ($existing)
            {
                return $existing;
            }

            $item = new ReviewItem;
            $item->team_id = $user->currentTeam->id;
            $item->creator()->associate($user);
            $item->reviewable()->associate($target);

            return $this->save($user, $item, $data);
        });
    }

    public function update(User $user, int $id, array $data): ReviewItem
    {
        return DB::transaction(function () use ($user, $id, $data): ReviewItem
        {
            $item = $this->find($user, $id, true);
            abort_unless($item->editableBy($user) && $item->status !== 'resolved', 403);
            if ((int) $item->creator_id !== $user->id)
            {
                $data = array_intersect_key($data, array_flip(['status', 'comment']));
            }

            return $this->save($user, $item, $data);
        });
    }

    private function save(User $user, ReviewItem $item, array $data): ReviewItem
    {
        if (isset($data['remind_at']))
        {
            $data['remind_at'] = Carbon::parse($data['remind_at'])->setTimezone(config('app.timezone'));
        }
        $item->fill(array_diff_key($data, ['comment' => true]));
        $item->responsible_id ??= $item->creator_id;
        $recipient = (int) $item->responsible_id;
        if (! $item->shared && $recipient !== (int) $item->creator_id)
        {
            throw ValidationException::withMessages(['shared' => 'Para asignar a otra persona, elegí Equipo.']);
        }
        if ($item->isDirty('responsible_id') && $recipient !== $user->id
            && ! $this->assignees($user, $item->reviewable)->has($recipient))
        {
            throw ValidationException::withMessages(['responsible_id' => 'El responsable debe ser del equipo y tener acceso al registro.']);
        }

        if ($item->status === 'resolved')
        {
            $item->resolved_at = now();
            $item->alert_at = (int) $item->creator_id !== $user->id ? now() : null;
        } elseif ($item->isDirty('responsible_id'))
        {
            $item->alert_at = $recipient !== $user->id ? now() : $item->remind_at;
        } elseif ($item->isDirty('remind_at') && ($item->alert_at === null
            || $item->getRawOriginal('alert_at') === $item->getRawOriginal('remind_at')))
        {
            $item->alert_at = $item->remind_at;
        }

        $item->save();
        if (filled($data['comment'] ?? null))
        {
            $item->comments()->create(['user_id' => $user->id, 'body' => $data['comment']]);
        }

        return $item;
    }

    public function read(User $user, ?int $id = null): int
    {
        return DB::transaction(function () use ($user, $id): int
        {
            $items = $id !== null ? [$this->find($user, $id, true)] : ReviewItem::query()
                ->forViewer($user)->where('alert_at', '<=', now())
                ->where(fn (Builder $query): Builder => $query->where('responsible_id', $user->id)->orWhere('creator_id', $user->id))
                ->orderBy('id')->lockForUpdate()->get();
            $count = 0;
            foreach ($items as $item)
            {
                if (! $item->hasAlertFor($user))
                {
                    continue;
                }
                $item->alert_at = $item->status !== 'resolved' && $item->remind_at?->isFuture() ? $item->remind_at : null;
                $item->save();
                $count++;
            }

            return $count;
        });
    }
}
