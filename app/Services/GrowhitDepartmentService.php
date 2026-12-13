<?php

namespace App\Services;

use App\Models\EnterpriseDepartment;
use App\Models\Team;
use App\Models\TeamSnapshot;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GrowhitDepartmentService
{
    /**
     * @param  list<int>|null  $ids
     * @return Collection<int, array{id: int, name: string, color: string, icon?: string}>
     */
    public function catalog(Team $team, ?array $ids = null): Collection
    {
        abort_unless((int) auth()->user()?->current_team_id === (int) $team->id, 403);
        if ($ids === [])
        {
            return collect();
        }

        $departments = EnterpriseDepartment::query();
        $overrides = TeamSnapshot::query()->forTeam($team->id)->ofType(TeamSnapshot::TYPE_GROWHIT_DEPARTMENT);
        if ($ids !== null)
        {
            $departments->whereKey($ids);
            $overrides->whereIn('key', array_map('strval', $ids));
        }
        $details = $overrides->pluck('payload', 'key');

        return $departments->get(['id', 'team_id', 'name', 'color', 'icon'])->keyBy('id')
            ->map(function (EnterpriseDepartment $department) use ($details): array
            {
                $override = $department->team_id === null ? $details->get($department->id) : null;
                $icon = $override['icon'] ?? $department->icon;

                return [
                    'id' => $department->id,
                    'name' => $override['name'] ?? $department->name,
                    'color' => $override['color'] ?? $department->color,
                    ...($icon === null ? [] : ['icon' => $icon]),
                ];
            });
    }

    /** @param  array{name: string, color: string, icon: string}  $details */
    public function save(Team $team, EnterpriseDepartment $department, array $details): void
    {
        abort_if($department->team_id !== null && (int) $department->team_id !== (int) $team->id, 404);
        $name = Str::lower($details['name']);
        foreach ($this->catalog($team) as $item)
        {
            if ($item['id'] !== $department->id && Str::lower(Str::squish($item['name'])) === $name)
            {
                throw ValidationException::withMessages(['name' => 'That department name is already in use.']);
            }
        }

        if ($department->exists && $department->team_id === null)
        {
            TeamSnapshot::query()->updateOrCreate([
                'team_id' => $team->id,
                'type' => TeamSnapshot::TYPE_GROWHIT_DEPARTMENT,
                'key' => (string) $department->id,
            ], ['payload' => $details, 'captured_at' => now()]);

            return;
        }

        $department->fill($details);
        $department->team_id = $team->id;
        $department->save();
    }
}
