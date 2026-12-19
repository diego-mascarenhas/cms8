<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeetingPoll extends Model
{
    protected $fillable = [
        'team_id',
        'user_id',
        'title',
        'template',
        'status',
        'calendar_event_id',
    ];

    public function slots(): HasMany
    {
        return $this->hasMany(MeetingPollSlot::class)->orderBy('starts_at');
    }

    public function guests(): HasMany
    {
        return $this->hasMany(MeetingPollGuest::class);
    }

    public function calendarEvent(): BelongsTo
    {
        return $this->belongsTo(CalendarEvent::class);
    }
}
