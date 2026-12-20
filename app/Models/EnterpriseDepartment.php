<?php

namespace App\Models;

use App\Enums\GrowhitDepartmentKey;
use App\Support\DemoTeam;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class EnterpriseDepartment extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'team_id',
        'key',
        'name',
        'color',
        'icon',
    ];

    protected $casts = [
        'key' => GrowhitDepartmentKey::class,
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('team', self::restrictToCurrentTeam(...));
    }

    public static function visibleIdRule(): Exists
    {
        return Rule::exists(self::class, 'id')->where(self::restrictToCurrentTeam(...));
    }

    private static function restrictToCurrentTeam(Builder|QueryBuilder $query): void
    {
        $query->where(function (Builder|QueryBuilder $departments): void
        {
            $user = auth()->user();
            $team = $user?->currentTeam;

            if (DemoTeam::isDemoTeam($team))
            {
                $departments->where('enterprise_departments.team_id', $team->id);

                return;
            }

            $departments->whereNull('enterprise_departments.team_id');
            if ($teamId = $user?->current_team_id)
            {
                $departments->orWhere('enterprise_departments.team_id', $teamId);
            }
        });
    }

    public function organizations()
    {
        return $this->hasMany(EnterpriseOrganization::class);
    }
}
