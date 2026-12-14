<?php

namespace App\Services;

use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\Team;
use App\Models\TeamSnapshot;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GrowhitDepartmentService
{
    /**
     * @return Collection<int, array{id: int, name: string, color: string, icon?: string, key?: string, shared: bool, enabled: bool}>
     */
    public function catalog(Team $team, bool $includeDisabled = false): Collection
    {
        abort_unless((int) auth()->user()?->current_team_id === (int) $team->id, 403);
        $details = TeamSnapshot::query()->forTeam($team->id)->ofType(TeamSnapshot::TYPE_GROWHIT_DEPARTMENT)
            ->pluck('payload', 'key');

        $catalog = EnterpriseDepartment::query()->orderBy('id')->get(['id', 'team_id', 'key', 'name', 'color', 'icon'])->keyBy('id')
            ->map(function (EnterpriseDepartment $department) use ($details): array
            {
                $override = $details->get($department->id);
                $icon = $override['icon'] ?? $department->icon;

                return [
                    'id' => $department->id,
                    'shared' => $department->team_id === null,
                    'enabled' => $override['enabled'] ?? true,
                    'name' => $override['name'] ?? $department->name,
                    'color' => $override['color'] ?? $department->color,
                    ...($department->key === null ? [] : ['key' => $department->key->value]),
                    ...($icon === null ? [] : ['icon' => $icon]),
                ];
            });

        $groups = $catalog->groupBy(fn (array $item): string => Str::lower(Str::squish($item['name'])), preserveKeys: true);
        $assigned = null;
        foreach ($groups as $group)
        {
            if ($group->count() < 2)
            {
                continue;
            }
            $assigned ??= EnterpriseOrganization::query()->where('team_id', $team->id)->pluck('department_id')->flip();
            $existing = $group->filter(fn (array $item): bool => ! $item['shared']
                || $details->has($item['id']) || $assigned->has($item['id']));
            $catalog = $catalog->except($group->diffKeys($existing->isEmpty() ? $group->take(1) : $existing)->keys());
        }

        return $includeDisabled ? $catalog : $catalog->where('enabled', true);
    }

    /** @param  array{name: string, color: string, icon: string}  $details */
    public function save(Team $team, EnterpriseDepartment $department, array $details): void
    {
        abort_if($department->team_id !== null && (int) $department->team_id !== (int) $team->id, 404);
        $name = Str::lower($details['name']);
        foreach ($this->catalog($team, includeDisabled: true) as $item)
        {
            if ($item['id'] !== $department->id && Str::lower(Str::squish($item['name'])) === $name)
            {
                throw ValidationException::withMessages(['name' => 'That department name is already in use.']);
            }
        }

        if ($department->exists && $department->team_id === null)
        {
            $this->saveOverride($team, $department, $details);

            return;
        }

        $department->fill($details);
        $department->team_id = $team->id;
        $department->save();
    }

    public function setEnabled(Team $team, EnterpriseDepartment $department, bool $enabled): void
    {
        abort_unless($this->catalog($team, includeDisabled: true)->has($department->id), 404);
        $this->saveOverride($team, $department, ['enabled' => $enabled]);
    }

    /** @param array{enabled?: bool, name?: string, color?: string, icon?: string} $details */
    private function saveOverride(Team $team, EnterpriseDepartment $department, array $details): void
    {
        $override = TeamSnapshot::query()->firstOrNew([
            'team_id' => $team->id,
            'type' => TeamSnapshot::TYPE_GROWHIT_DEPARTMENT,
            'key' => (string) $department->id,
        ]);
        $override->payload = $details + ($override->payload ?? []);
        $override->captured_at = now();
        $override->save();
    }
}
