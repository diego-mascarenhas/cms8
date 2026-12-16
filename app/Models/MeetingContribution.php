<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingContribution extends Model
{
    /** @use HasFactory<\Database\Factories\MeetingContributionFactory> */
    use HasFactory;

    protected $fillable = [
        'meeting_report_id', 'team_id', 'user_id', 'channel', 'author', 'text', 'occurred_at', 'topic', 'point',
    ];

    protected $casts = ['occurred_at' => 'datetime'];

    public function meetingReport(): BelongsTo
    {
        return $this->belongsTo(MeetingReport::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
