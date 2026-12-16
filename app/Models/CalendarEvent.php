<?php

namespace App\Models;

use App\Models\Scopes\HideFromActingTeamClients;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property list<string>|null $meeting_objectives
 * @property string|null $meeting_room
 */
class CalendarEvent extends Model
{
    use HasFactory, SoftDeletes;

    public const OBJECTIVE_RULES = ['bail', 'required', 'string', 'max:240', 'not_regex:/\x00|\R/u'];

    protected $hidden = ['meeting_room', 'meeting_objectives'];

    protected $fillable = [
        'team_id',
        'title',
        'start',
        'end',
        'all_day',
        'notes',
        'url',
        'meeting_room',
        'meeting_objectives',
        'label',
        'location',
        'google_event_id',
    ];

    protected $casts = [
        'start' => 'datetime',
        'end' => 'datetime',
        'all_day' => 'boolean',
        'meeting_objectives' => 'array',
        'deleted_at' => 'datetime',
    ];

    public static function supportsManagedMeetings(Team $team): bool
    {
        return filled(config('calendar.meet_url')) && $team->hasModule('meetings');
    }

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            if (auth()->check() && auth()->user()->currentTeam)
            {
                $builder->where('team_id', auth()->user()->currentTeam->id);
            }
        });

        static::addGlobalScope(new HideFromActingTeamClients);
    }

    public function meetingReports(): HasMany
    {
        return $this->hasMany(MeetingReport::class);
    }

    public function guests(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'calendar_event_contact')
            ->withTimestamps();
    }
}
