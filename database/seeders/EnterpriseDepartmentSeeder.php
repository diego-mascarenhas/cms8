<?php

namespace Database\Seeders;

use App\Enums\GrowhitDepartmentKey;
use App\Models\EnterpriseDepartment;
use Illuminate\Database\Seeder;

class EnterpriseDepartmentSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (GrowhitDepartmentKey::standards() as $department)
        {
            $row = EnterpriseDepartment::query()->whereNull('team_id')->where('key', $department['key'])->first();
            if ($row)
            {
                if ($row->icon === null)
                {
                    $row->icon = $department['icon'];
                    $row->save();
                }

                continue;
            }

            $row = EnterpriseDepartment::query()->whereNull('team_id')->whereNull('key')->where('name', $department['name'])->first();
            if ($row)
            {
                $row->fill($department)->save();

                continue;
            }

            $linked = false;
            foreach ($department['key']->aliases() as $alias)
            {
                $legacy = EnterpriseDepartment::query()->whereNull('team_id')->whereNull('key')->where('name', $alias)->first();
                if (! $legacy)
                {
                    continue;
                }

                $legacy->key = $department['key'];
                if ($legacy->icon === null)
                {
                    $legacy->icon = $department['icon'];
                }
                $legacy->save();
                $linked = true;
                break;
            }

            if ($linked)
            {
                continue;
            }

            EnterpriseDepartment::query()->create(['team_id' => null] + $department);
        }

        foreach ([
            ['name' => 'Técnica', 'color' => '#ffc988'],
            ['name' => 'Desarrollo', 'color' => '#88e1ff'],
            ['name' => 'Publicidad', 'color' => '#ffb3c6'],
            ['name' => 'Medio', 'color' => '#d4b3ff'],
            ['name' => 'Producto', 'color' => '#b3f0e0'],
        ] as $department)
        {
            $standard = GrowhitDepartmentKey::tryFromName($department['name']);
            if ($standard && EnterpriseDepartment::query()->whereNull('team_id')->where('key', $standard)->exists())
            {
                continue;
            }

            EnterpriseDepartment::query()->firstOrCreate(
                ['team_id' => null, 'name' => $department['name']],
                $department,
            );
        }
    }
}
