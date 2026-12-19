<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingPollGuest extends Model
{
    protected $fillable = [
        'meeting_poll_id',
        'contact_id',
        'available_slot_ids',
        'responded_at',
    ];

    protected $casts = [
        'available_slot_ids' => 'array',
        'responded_at' => 'datetime',
    ];

    public function poll(): BelongsTo
    {
        return $this->belongsTo(MeetingPoll::class, 'meeting_poll_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
