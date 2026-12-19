<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingPollSlot extends Model
{
    protected $fillable = [
        'meeting_poll_id',
        'starts_at',
        'ends_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function poll(): BelongsTo
    {
        return $this->belongsTo(MeetingPoll::class, 'meeting_poll_id');
    }
}
