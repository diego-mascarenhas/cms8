<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceDailyTotal extends Model
{
    protected $fillable = [
        'team_id',
        'booked_on',
        'reporting_currency',
        'income',
        'expense',
        'computed_at',
    ];

    protected $casts = [
        'booked_on' => 'date',
        'income' => 'decimal:2',
        'expense' => 'decimal:2',
        'computed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder): void
        {
            if (auth()->check() && auth()->user()->currentTeam)
            {
                $builder->where(
                    $builder->qualifyColumn('team_id'),
                    auth()->user()->currentTeam->id,
                );
            }
        });
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
