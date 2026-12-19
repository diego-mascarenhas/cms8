<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactWeeklyAvailabilitySlot extends Model
{
    protected $fillable = [
        'team_id',
        'contact_weekly_availability_id',
        'weekday',
        'start_time',
        'end_time',
        'position',
    ];

    public function weeklyAvailability(): BelongsTo
    {
        return $this->belongsTo(ContactWeeklyAvailability::class, 'contact_weekly_availability_id');
    }

    public function clockStart(): string
    {
        return ContactWeeklyAvailability::clock($this->start_time, ContactWeeklyAvailability::DEFAULT_START);
    }

    public function clockEnd(): string
    {
        return ContactWeeklyAvailability::clock($this->end_time, ContactWeeklyAvailability::DEFAULT_END);
    }

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            if (auth()->check())
            {
                $builder->where('team_id', auth()->user()->currentTeam->id);
            }
        });
    }
}
