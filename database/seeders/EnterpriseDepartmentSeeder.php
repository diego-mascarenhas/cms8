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
        foreach (GrowhitDepartmentKey::defaults() as $department)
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
    }
}
